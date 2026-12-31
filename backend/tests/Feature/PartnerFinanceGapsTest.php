<?php

namespace Tests\Feature;

use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\PartnerFinance\Models\CommissionGstClaim;
use App\Domains\PartnerFinance\Models\TdsCertificate;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * TripJack comparison, release gaps-1 (Dec 31 2026): GST on commission ("Claim GST"),
 * credit bills with ageing, the fuller deposit form, low balance alerts, account
 * manager on the partner dashboard, and the TDS centre.
 */
class PartnerFinanceGapsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $agentTenant;

    protected User $owner;

    protected User $staff;

    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->master->forceFill(['business_registration_no' => '33AATCA4633R1Z0'])->save();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'ops@example.com']);
        // A Karnataka agent: GST on its commission is IGST.
        $this->agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['business_registration_no' => '29ABCDE1234F1Z5', 'pan' => 'ABCDE1234F']);
        $this->agent = $this->createUserForTenant($this->agentTenant, User::ROLE_AGENT, ['email' => 'agent@example.com']);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function booking(array $attrs = []): Booking
    {
        return Booking::create(array_merge([
            'tenant_id' => $this->agentTenant->id, 'created_by_user_id' => $this->agent->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '10000.00', 'supplier_net_amount' => '9000.00',
            'status' => Booking::STATUS_TICKETED, 'travel_date_start' => now()->addDays(10)->toDateString(),
        ], $attrs));
    }

    protected function commission(Booking $b, string $gross, string $tds, string $when): CommissionCredit
    {
        $c = CommissionCredit::query()->create(['booking_id' => $b->id, 'amount' => bcsub($gross, $tds, 2), 'gross_amount' => $gross,
            'tds_amount' => $tds, 'tds_rate' => $tds === '0' ? 0 : 2, 'pan' => 'ABCDE1234F', 'financial_year' => '2026-27']);
        // Money rows can't be changed through the model; back-date it in the table directly.
        \Illuminate\Support\Facades\DB::table($c->getTable())->where('id', $c->id)->update(['created_at' => Carbon::parse($when), 'updated_at' => Carbon::parse($when)]);

        return $c->fresh();
    }

    protected function switchOn(): void
    {
        $this->as($this->owner)->putJson('/api/admin/finance-settings', ['commission_gst_claim' => ['enabled' => true, 'rate' => 18]])->assertOk();
    }

    public function test_gst_claim_is_off_until_a_super_admin_switches_it_on(): void
    {
        $this->as($this->owner)->postJson('/api/gst-claims/build', ['period' => '2026-11'])->assertStatus(422);
        $this->as($this->staff)->putJson('/api/admin/finance-settings', ['commission_gst_claim' => ['enabled' => true]])->assertForbidden();
        $this->artisan('commission-gst:statements', ['--period' => '2026-11'])->assertSuccessful();
        $this->assertSame(0, CommissionGstClaim::query()->count());
    }

    public function test_monthly_statement_lists_gross_commission_with_igst_and_takes_back_reversals(): void
    {
        $this->switchOn();
        $this->commission($this->booking(), '1000.00', '20.00', '2026-11-05 10:00');
        $this->commission($this->booking(), '500.00', '0', '2026-11-20 10:00');
        $this->commission($this->booking(), '300.00', '0', '2026-12-02 10:00'); // next month: not in November
        // A booking from October whose commission came back in November.
        $old = $this->commission($this->booking(), '200.00', '0', '2026-10-15 10:00');
        $old->forceFill(['reversed_at' => Carbon::parse('2026-11-10'), 'reversed_amount' => '200.00'])->save();

        $this->artisan('commission-gst:statements', ['--period' => '2026-11'])->assertSuccessful();
        $c = CommissionGstClaim::query()->sole();
        $this->assertSame('1500.00', (string) $c->commission_amount);
        $this->assertSame('200.00', (string) $c->adjustment_amount);
        $this->assertSame('1300.00', (string) $c->taxable_value);
        $this->assertSame('234.00', (string) $c->gst_amount);
        $this->assertSame('234.00', (string) $c->igst_amount); // Karnataka partner, Tamil Nadu company
        $this->assertSame('0.00', (string) $c->cgst_amount);
        $this->assertSame('29ABCDE1234F1Z5', $c->partner_gstin);

        $res = $this->as($this->agent)->getJson("/api/gst-claims/{$c->id}")->assertOk();
        $this->assertCount(3, $res->json('data.lines'));
    }

    public function test_same_state_partner_gets_cgst_and_sgst_and_unregistered_partner_gets_nothing(): void
    {
        $this->switchOn();
        $this->agentTenant->forceFill(['business_registration_no' => '33ABCDE1234F1Z5'])->save();
        $other = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'No GST agent']);
        $this->commission($this->booking(), '1000.00', '0', '2026-11-05');
        $this->commission($this->booking(['tenant_id' => $other->id]), '1000.00', '0', '2026-11-05');

        $this->as($this->owner)->postJson('/api/gst-claims/build', ['period' => '2026-11'])->assertOk();
        $c = CommissionGstClaim::query()->sole();
        $this->assertSame('90.00', (string) $c->cgst_amount);
        $this->assertSame('90.00', (string) $c->sgst_amount);
        $this->assertSame('0.00', (string) $c->igst_amount);
    }

    public function test_partner_uploads_invoice_and_approval_pays_gst_into_its_wallet_through_money_approvals(): void
    {
        $this->switchOn();
        $this->commission($this->booking(), '1000.00', '0', '2026-11-05');
        $this->artisan('commission-gst:statements', ['--period' => '2026-11']);
        $c = CommissionGstClaim::query()->sole();

        // The GST on the invoice must match the statement.
        $this->as($this->agent)->post("/api/gst-claims/{$c->id}/invoice", ['invoice_number' => 'AG/26/011', 'invoice_date' => '2026-12-01',
            'gst_amount' => '170', 'invoice' => $this->fakePdf('inv.pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->as($this->agent)->post("/api/gst-claims/{$c->id}/invoice", ['invoice_number' => 'AG/26/011', 'invoice_date' => '2026-12-01',
            'gst_amount' => '180', 'invoice' => $this->fakePdf('inv.pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('submitted', $c->fresh()->status);

        // Another partner cannot see it.
        $stranger = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($stranger)->getJson("/api/gst-claims/{$c->id}")->assertNotFound();
        $this->as($stranger)->getJson('/api/gst-claims')->assertOk()->assertJsonCount(0, 'data');

        // Staff: waits for approval; the super admin approves and the wallet gets the GST.
        $this->as($this->staff)->postJson("/api/gst-claims/{$c->id}/approve")->assertStatus(202);
        $a = MoneyApproval::query()->where('kind', 'gst_claim')->sole();
        $this->as($this->owner)->postJson("/api/money-approvals/{$a->id}/approve")->assertOk();
        $w = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->where('owner_id', $this->agentTenant->id)->sole();
        $this->assertEquals(180, (float) $w->balance);
        $this->assertSame(WalletLedgerEntry::REF_GST_CLAIM, WalletLedgerEntry::query()->where('wallet_id', $w->id)->sole()->reference_type);
        $this->assertSame('approved', $c->fresh()->status);

        // An approved statement is never rebuilt.
        $this->commission($this->booking(), '1000.00', '0', '2026-11-25');
        $this->artisan('commission-gst:statements', ['--period' => '2026-11']);
        $this->assertSame('1000.00', (string) $c->fresh()->taxable_value);
    }

    public function test_rejected_invoice_can_be_uploaded_again(): void
    {
        $this->switchOn();
        $this->commission($this->booking(), '1000.00', '0', '2026-11-05');
        $this->artisan('commission-gst:statements', ['--period' => '2026-11']);
        $c = CommissionGstClaim::query()->sole();
        $send = fn () => $this->as($this->agent)->post("/api/gst-claims/{$c->id}/invoice", ['invoice_number' => 'AG-1', 'invoice_date' => '2026-12-01',
            'gst_amount' => '180', 'invoice' => $this->fakePdf()], ['Accept' => 'application/json']);
        $send()->assertOk();
        $send()->assertStatus(422); // already with finance
        $this->as($this->owner)->postJson("/api/gst-claims/{$c->id}/reject", ['reason' => 'Our GSTIN is missing on the invoice'])->assertOk();
        $this->as($this->agent)->getJson('/api/gst-claims')->assertOk()->assertJsonPath('data.0.rejection_reason', 'Our GSTIN is missing on the invoice');
        $send()->assertOk();
    }

    public function test_credit_bills_age_first_in_first_out(): void
    {
        Carbon::setTestNow('2027-01-31 12:00');
        $w = $this->walletFor($this->agent);
        $w->forceFill(['credit_limit' => '50000', 'credit_terms' => Wallet::CREDIT_TERMS_WEEKLY])->save();
        $ws = app(WalletService::class);
        $ws->credit($w->fresh(), '1000.00', WalletLedgerEntry::REF_TOPUP, null, 'own money');
        $e1 = $ws->debit($w->fresh(), '6000.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, null, 'Booking A');
        \Illuminate\Support\Facades\DB::table($e1->getTable())->where('id', $e1->id)->update(['created_at' => '2026-12-01 10:00']);
        $e2 = $ws->debit($w->fresh(), '4000.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, null, 'Booking B');
        \Illuminate\Support\Facades\DB::table($e2->getTable())->where('id', $e2->id)->update(['created_at' => '2027-01-25 10:00']);
        $dep = $ws->credit($w->fresh(), '3000.00', WalletLedgerEntry::REF_OFFLINE_PAYMENT, null, 'deposit');
        \Illuminate\Support\Facades\DB::table($dep->getTable())->where('id', $dep->id)->update(['created_at' => '2027-01-26 10:00']);

        $res = $this->as($this->agent)->getJson('/api/credit-bills')->assertOk();
        // Bill A: 5,000 on credit (1,000 own money), 3,000 paid -> 2,000 left, 61 days old, overdue.
        $this->assertSame('2000.00', $res->json('data.0.outstanding'));
        $this->assertSame('60+', $res->json('data.0.bucket'));
        $this->assertTrue($res->json('data.0.overdue'));
        $this->assertSame('4000.00', $res->json('data.1.outstanding'));
        $this->assertSame('0-15', $res->json('data.1.bucket'));
        $this->assertSame('2000.00', $res->json('ageing.60+'));
        $this->assertSame('6000.00', $res->json('summary.credit_used'));
        $this->assertSame('2000.00', $res->json('summary.overdue'));

        // Another agent's login is off limits; finance sees everyone.
        $stranger = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($stranger)->getJson('/api/credit-bills?user_id='.$this->agent->id)->assertForbidden();
        $this->as($this->owner)->getJson('/api/credit-bills?user_id='.$this->agent->id)->assertOk()->assertJsonPath('summary.overdue', '2000.00');
        $this->as($this->owner)->getJson('/api/credit-bills/overview')->assertOk()->assertJsonPath('data.0.overdue', '2000.00');
        $this->as($this->agent)->getJson('/api/credit-bills/overview')->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_deposit_form_keeps_cheque_and_card_details(): void
    {
        $this->as($this->owner)->putJson('/api/admin/finance-settings', ['our_bank_accounts' => ['HDFC current 1234']])->assertOk();
        $this->as($this->agent)->getJson('/api/offline-payments/form-options')->assertOk()
            ->assertJsonPath('data.our_bank_accounts.0', 'HDFC current 1234')->assertJsonFragment(['cheque']);

        $base = ['amount' => 5000, 'transaction_date' => now()->toDateString(), 'transaction_ref_number' => 'CHQ445566'];
        $this->as($this->agent)->postJson('/api/offline-payments', $base + ['payment_mode' => 'cheque'])->assertStatus(422)->assertJsonValidationErrors(['cheque_number', 'cheque_date']);
        $this->as($this->agent)->postJson('/api/offline-payments', $base + ['payment_mode' => 'cheque', 'cheque_number' => '445566',
            'cheque_date' => now()->toDateString(), 'bank_name' => 'SBI', 'branch' => 'Anna Nagar', 'our_bank_account' => 'HDFC current 1234',
            'booking_reference' => 'fmtfl2612310001'])->assertCreated()
            ->assertJsonPath('data.cheque_number', '445566')->assertJsonPath('data.booking_reference', 'FMTFL2612310001');
        $this->as($this->agent)->postJson('/api/offline-payments', ['payment_mode' => 'card', 'transaction_ref_number' => 'POS1'] + $base)
            ->assertStatus(422)->assertJsonValidationErrors(['card_last4']);
    }

    public function test_low_balance_alert_banner_and_one_email_a_day(): void
    {
        Mail::fake();
        $w = $this->walletFor($this->agent);
        app(WalletService::class)->credit($w, '2000.00', WalletLedgerEntry::REF_TOPUP, null, 'topup');
        $this->as($this->agent)->putJson('/api/wallet/low-balance-alert', ['below' => 5000])->assertOk()->assertJsonPath('data.low', true);
        $this->as($this->agent)->getJson('/api/partner-dashboard/extras')->assertOk()->assertJsonPath('data.low_balance.low', true);

        $this->artisan('wallet:low-balance-alerts')->expectsOutputToContain('sent: 1')->assertSuccessful();
        $this->artisan('wallet:low-balance-alerts')->expectsOutputToContain('sent: 0')->assertSuccessful();
        $this->assertNotNull($w->fresh()->low_balance_alerted_at);

        app(WalletService::class)->credit($w->fresh(), '10000.00', WalletLedgerEntry::REF_TOPUP, null, 'topup');
        $this->artisan('wallet:low-balance-alerts')->assertSuccessful();
        $this->assertNull($w->fresh()->low_balance_alerted_at); // back above: the next drop alerts again
        $this->as($this->owner)->putJson('/api/wallet/low-balance-alert', ['below' => 10])->assertForbidden();
    }

    public function test_account_manager_is_shown_to_the_partner_and_its_agents(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $sub = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $subUser = $this->createUserForTenant($sub, User::ROLE_AGENT);
        $this->staff->forceFill(['name' => 'Priya Ops', 'phone' => '9876543210'])->save();

        $this->as($this->agent)->putJson("/api/tenants/{$wl->id}/account-manager", ['user_id' => $this->staff->id])->assertForbidden();
        $this->as($this->owner)->putJson("/api/tenants/{$wl->id}/account-manager", ['user_id' => $this->agent->id])->assertStatus(422);
        $this->as($this->owner)->putJson("/api/tenants/{$wl->id}/account-manager", ['user_id' => $this->staff->id])->assertOk();
        $this->as($subUser)->getJson('/api/partner-dashboard/extras')->assertOk()->assertJsonPath('data.account_manager.name', 'Priya Ops');
        $this->as($this->owner)->getJson('/api/account-managers')->assertOk()->assertJsonFragment(['id' => $wl->id, 'account_manager_user_id' => $this->staff->id]);
    }

    public function test_tds_centre_shows_quarters_and_certificates_only_to_their_partner(): void
    {
        $this->commission($this->booking(), '1000.00', '20.00', '2026-11-05');
        $this->commission($this->booking(), '2000.00', '40.00', '2026-12-05');

        $res = $this->as($this->agent)->getJson('/api/tds-centre?financial_year=2026-27')->assertOk();
        $q3 = collect($res->json('data'))->firstWhere('quarter', 'Q3');
        $this->assertSame(60.0, (float) $q3['tds']);
        $this->assertSame(3000.0, (float) $q3['commission']);
        $this->assertSame('2027-02-15', $q3['certificate_due']);
        $this->assertNull($q3['certificate']);

        $this->as($this->owner)->getJson('/api/tds-centre/partners?financial_year=2026-27&quarter=Q3')->assertOk()->assertJsonPath('data.0.tds', 60.0);
        $this->as($this->agent)->post('/api/tds-centre/certificates', [], ['Accept' => 'application/json'])->assertForbidden();
        $this->as($this->owner)->post('/api/tds-centre/certificates', ['tenant_id' => $this->agentTenant->id, 'financial_year' => '2026-27',
            'quarter' => 'Q3', 'form' => '131', 'certificate_number' => 'ABCD123', 'file' => $this->fakePdf('cert.pdf')], ['Accept' => 'application/json'])->assertOk();
        $cert = TdsCertificate::query()->sole();

        $this->as($this->agent)->get("/api/tds-centre/certificates/{$cert->id}")->assertOk();
        $this->assertNotNull($cert->fresh()->downloaded_at);
        $stranger = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($stranger)->getJson("/api/tds-centre/certificates/{$cert->id}")->assertNotFound();
        $this->as($this->agent)->get('/api/tds-centre?financial_year=2026-27&quarter=Q3&format=csv')->assertOk();
    }
}
