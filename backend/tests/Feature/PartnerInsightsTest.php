<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** gaps-5 (Dec 31 2026): partner earnings, GSTR-2B match, suggested credit limits. */
class PartnerInsightsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $agency;

    protected User $owner;

    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->master->forceFill(['business_registration_no' => '33AATCA4633R1Z0'])->save();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['business_registration_no' => '29ABCDE1234F1Z5', 'pan' => 'ABCDE1234F']);
        $this->agent = $this->createUserForTenant($this->agency, User::ROLE_AGENT);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function booking(array $attrs = []): Booking
    {
        return Booking::create(array_merge(['tenant_id' => $this->agency->id, 'created_by_user_id' => $this->agent->id, 'channel' => Booking::CHANNEL_AGENT,
            'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => '10000.00', 'total_amount' => '10000.00', 'supplier_net_amount' => '9500.00',
            'status' => Booking::STATUS_TICKETED, 'travel_date_start' => now()->addDays(10)->toDateString()], $attrs));
    }

    public function test_earnings_show_markup_commission_after_tds_and_net_per_booking(): void
    {
        $b = $this->booking(['metadata' => ['customer_markup' => ['amount' => '500.00']]]);
        CommissionCredit::query()->create(['booking_id' => $b->id, 'amount' => '294.00', 'gross_amount' => '300.00', 'tds_amount' => '6.00', 'tds_rate' => 2, 'pan' => 'ABCDE1234F', 'financial_year' => '2026-27']);
        $this->booking(['status' => Booking::STATUS_CANCELLED]);

        $r = $this->as($this->agent)->getJson('/api/my-earnings')->assertOk();
        $row = collect($r->json('data'))->firstWhere('id', $b->id);
        $this->assertEquals(10500, $row['customer_paid']);
        $this->assertEquals(10000, $row['your_cost']);
        $this->assertEquals(500, $row['markup']);
        $this->assertEquals(294, $row['commission_net']);
        $this->assertEquals(6, $row['tds']);
        $this->assertEquals(794, $row['net_earning']);
        $this->assertEquals(794, $r->json('totals.net_earning'));
        $this->assertSame(2, $r->json('totals.bookings'));
        $this->assertStringContainsString('Net earning', $this->as($this->agent)->get('/api/my-earnings?format=csv')->assertOk()->getContent());
        // Staff look at an account by id; another agent sees only its own.
        $this->assertEquals(794, $this->as($this->owner)->getJson('/api/my-earnings?tenant_id='.$this->agency->id)->assertOk()->json('totals.net_earning'));
        $other = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($other)->getJson('/api/my-earnings?tenant_id='.$this->agency->id)->assertOk()->assertJsonPath('totals.bookings', 0);
    }

    public function test_gst_match_against_the_partners_gstr_2b(): void
    {
        $month = now()->subMonth();
        foreach ([['FMT/26-27/0001', '36.00'], ['FMT/26-27/0002', '18.00']] as $i => [$no, $tax]) {
            $b = $this->booking();
            InvoiceDocument::query()->create(['booking_id' => $b->id, 'type' => InvoiceDocument::TYPE_INVOICE, 'financial_year' => '2026-27', 'sequence' => $i + 1,
                'number' => $no, 'amount' => '10000.00', 'tax_amount' => $tax, 'details' => ['gst_rate' => 18], 'issued_at' => $month->copy()->startOfMonth()->addDays(3 + $i)]);
        }
        $r = $this->as($this->agent)->getJson('/api/gst-match?month='.$month->format('Y-m'))->assertOk();
        $this->assertCount(2, $r->json('data'));
        $this->assertEquals(36, $r->json('data.0.igst')); // Karnataka partner, Tamil Nadu us: IGST
        $this->assertEquals(200, $r->json('data.0.taxable_value'));

        $twoB = json_encode(['data' => ['docdata' => ['b2b' => [
            ['ctin' => '33AATCA4633R1Z0', 'inv' => [['inum' => 'FMT/26-27/0001', 'dt' => '04-12-2026', 'items' => [['txval' => 200, 'igst' => 36, 'cgst' => 0, 'sgst' => 0]]]]],
            ['ctin' => '27ZZZZZ9999Z1Z5', 'inv' => [['inum' => 'FMT/26-27/0002', 'igst' => 18]]], // another supplier's invoice with the same number
        ]]]]);
        $file = UploadedFile::fake()->createWithContent('gstr2b.json', $twoB);
        $m = $this->as($this->agent)->post('/api/gst-match', ['month' => $month->format('Y-m'), 'file' => $file], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('matched', $m->json('data.0.match'));
        $this->assertSame('missing_in_2b', $m->json('data.1.match'));
        $this->assertSame(1, $m->json('summary.matched'));
        $this->assertEquals(18, $m->json('summary.tax_missing'));

        $csv = UploadedFile::fake()->createWithContent('gstr2b.csv', "Goods and Services Tax - GSTR-2B\nGSTIN of supplier,Trade name,Invoice number,Integrated Tax(₹),Central Tax(₹),State/UT Tax(₹)\n33AATCA4633R1Z0,Afynd,FMT/26-27/0002,\"15.00\",0,0\n");
        $c = $this->as($this->agent)->post('/api/gst-match', ['month' => $month->format('Y-m'), 'file' => $csv], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('amount_differs', $c->json('data.1.match'));
        $this->assertSame('missing_in_2b', $c->json('data.0.match'));
    }

    public function test_credit_suggestion_from_spend_and_on_time_payment_is_for_finance_only(): void
    {
        Carbon::setTestNow('2027-01-31 12:00');
        $this->agency->forceFill(['created_at' => '2026-06-01'])->save();
        $w = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $this->agency->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $this->agent->id]);
        $w->forceFill(['credit_limit' => '100000', 'credit_terms' => Wallet::CREDIT_TERMS_MONTHLY])->save();
        $ws = app(WalletService::class);
        foreach (['2026-11-10', '2026-12-05', '2027-01-05'] as $d) {
            $e = $ws->debit($w->fresh(), '60000.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, null, 'booking');
            DB::table($e->getTable())->where('id', $e->id)->update(['created_at' => $d.' 10:00']);
            $p = $ws->credit($w->fresh(), '60000.00', WalletLedgerEntry::REF_OFFLINE_PAYMENT, null, 'paid');
            DB::table($p->getTable())->where('id', $p->id)->update(['created_at' => $d.' 18:00']);
        }
        $this->as($this->agent)->getJson('/api/credit-suggestions')->assertForbidden();
        $r = $this->as($this->owner)->getJson('/api/credit-suggestions')->assertOk();
        $row = collect($r->json('data'))->firstWhere('user_id', $this->agent->id);
        $this->assertSame(100, $row['paid_on_time_percent']);
        $this->assertEquals(60000, $row['average_month']);
        $this->assertEquals(65000, $row['suggested_limit']); // 60,000 x 1.1 = 66,000, rounded to 65,000
        $this->assertStringContainsString('on time', $row['reason']);
    }
}
