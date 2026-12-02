<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Commission\Services\CommissionService;
use App\Domains\Pricing\Models\OwnMarkupRule;
use App\Domains\Pricing\Services\OwnMarkupService;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Partner pricing and finance: airline / operator / hotel rules, per-account
 * commission, partner's own markup, customer + partner invoices, one-step
 * onboarding with an API key, booking queue, balances and reconciliation.
 */
class PartnerPricingFinanceTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    /* ---------------- margin rules by airline ---------------- */

    public function test_an_airline_margin_beats_the_service_margin_and_only_for_that_airline(): void
    {
        $this->markup(['module' => 'flight', 'value' => '5']);
        $this->markup(['module' => 'flight', 'value' => '2', 'product_codes' => '6E, IndiGo']);
        $svc = app(MarkupService::class);

        $indigo = $svc->applyMarkup($this->master, 'flight', 'b2c', '1000.00', ['user' => null, 'carrier' => 'IndiGo', 'flight_number' => '6E-201']);
        $byCode = $svc->applyMarkup($this->master, 'flight', 'b2c', '1000.00', ['user' => null, 'carrier' => 'Something', 'flight_number' => '6E 512']);
        $airIndia = $svc->applyMarkup($this->master, 'flight', 'b2c', '1000.00', ['user' => null, 'carrier' => 'Air India', 'flight_number' => 'AI-101']);

        $this->assertSame('20.00', $indigo['markup_amount']);
        $this->assertSame('20.00', $byCode['markup_amount']);
        $this->assertSame('50.00', $airIndia['markup_amount']);
    }

    public function test_a_user_rule_still_beats_an_airline_rule(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $this->markup(['module' => 'flight', 'value' => '2', 'product_codes' => '6E', 'applies_to_role' => 'all']);
        $this->markup(['module' => 'all', 'value' => '1', 'user_id' => $agent->id, 'applies_to_role' => 'all']);

        $r = app(MarkupService::class)->applyMarkup($agency, 'flight', 'agent', '1000.00', ['user' => $agent, 'flight_number' => '6E 1']);
        $this->assertSame('10.00', $r['markup_amount']);
    }

    public function test_margin_rule_api_saves_airlines_and_keeps_history(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $id = $this->postJson('/api/markup-rules', ['module' => 'flight', 'rule_type' => 'percentage', 'percentage' => 3, 'applies_to_role' => 'b2c', 'product_codes' => ' 6e ,AI,, '])
            ->assertCreated()->json('data.id');
        $this->assertSame('6e, AI', MarkupRule::withoutTenantScope()->find($id)->product_codes);
        $this->putJson("/api/markup-rules/{$id}", ['module' => 'flight', 'rule_type' => 'percentage', 'percentage' => 4, 'applies_to_role' => 'b2c', 'product_codes' => '6E'])->assertOk();

        $history = $this->getJson("/api/markup-rules/{$id}/history")->assertOk()->json('data');
        $this->assertCount(2, $history);
        $this->assertSame('updated', $history[0]['action']);
    }

    /* ---------------- commission ---------------- */

    public function test_commission_for_one_account_and_airline_wins_over_the_general_rule(): void
    {
        $agencyA = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agencyB = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->commission(['value' => '1']);
        $this->commission(['value' => '2', 'target_tenant_id' => $agencyA->id, 'product_codes' => 'IndiGo']);

        $a = $this->booking($agencyA, $this->createUserForTenant($agencyA, User::ROLE_AGENT), Booking::CHANNEL_AGENT, carrier: 'IndiGo');
        $b = $this->booking($agencyB, $this->createUserForTenant($agencyB, User::ROLE_AGENT), Booking::CHANNEL_AGENT, carrier: 'IndiGo');
        $other = $this->booking($agencyA, $this->createUserForTenant($agencyA, User::ROLE_AGENT), Booking::CHANNEL_AGENT, carrier: 'Air India');

        $svc = app(CommissionService::class);
        $this->assertSame('23.00', $svc->computeAmount($svc->bestRuleFor($a, $agencyA), $a));
        $this->assertSame('11.50', $svc->computeAmount($svc->bestRuleFor($b, $agencyB), $b));
        $this->assertSame('11.50', $svc->computeAmount($svc->bestRuleFor($other, $agencyA), $other));
    }

    public function test_partners_cannot_set_commission_rules_which_fyndmytrip_pays(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $other = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $wlAdmin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($wlAdmin, ['*']);

        // Commission is paid out of FyndMyTrip's margin, so only FyndMyTrip
        // staff set it (2026-12 go-live audit); before, a partner could
        // only be stopped from targeting accounts outside its branch.
        $this->postJson('/api/commission-rules', ['rule_type' => 'percentage', 'percentage' => 2, 'applies_to_type' => 'agent', 'target_tenant_id' => $other->id])
            ->assertForbidden();
    }

    /* ---------------- partner's own markup ---------------- */

    public function test_agent_own_markup_per_login_airline_and_per_booking_override(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $owner = $this->createUserForTenant($agency, User::ROLE_AGENT);
        Sanctum::actingAs($owner, ['*']);

        $this->postJson('/api/own-markup-rules', ['rule_type' => 'fixed_per_booking', 'value' => 300])->assertCreated();
        $this->postJson('/api/own-markup-rules', ['rule_type' => 'percentage', 'value' => 10, 'module' => 'flight', 'product_codes' => '6E'])->assertCreated();
        $this->postJson('/api/own-markup-rules', ['rule_type' => 'percentage', 'value' => 101])->assertStatus(422);

        $indigo = $this->booking($agency, $owner, Booking::CHANNEL_AGENT, carrier: 'IndiGo', flight: '6E-22');
        $other = $this->booking($agency, $owner, Booking::CHANNEL_AGENT, carrier: 'Air India', flight: 'AI-1');

        $this->getJson("/api/bookings/{$indigo->id}/customer-price")->assertOk()
            ->assertJsonPath('data.own_markup', '115.00')->assertJsonPath('data.customer_price', '1265.00');
        $this->getJson("/api/bookings/{$other->id}/customer-price")->assertOk()->assertJsonPath('data.own_markup', '300.00');

        $this->putJson("/api/bookings/{$other->id}/customer-markup", ['amount' => 450])->assertOk()
            ->assertJsonPath('data.own_markup', '450.00')->assertJsonPath('data.own_markup_source', 'booking');
        $this->putJson("/api/bookings/{$other->id}/customer-markup", ['amount' => null])->assertOk()->assertJsonPath('data.own_markup', '300.00');
    }

    public function test_direct_bookings_and_other_accounts_never_get_a_partner_markup(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $stranger = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        OwnMarkupRule::withoutTenantScope()->create(['tenant_id' => $agency->id, 'rule_type' => 'fixed_per_booking', 'value' => 99]);
        $customer = $this->createUserForTenant($agency, User::ROLE_CUSTOMER);
        $direct = $this->booking($agency, $customer, Booking::CHANNEL_DIRECT);

        $this->assertSame('0.00', app(OwnMarkupService::class)->forBooking($direct)['amount']);

        Sanctum::actingAs($stranger, ['*']);
        $this->getJson("/api/bookings/{$direct->id}/customer-price")->assertForbidden();
    }

    /* ---------------- two invoices ---------------- */

    public function test_partner_gets_a_customer_invoice_and_a_partner_invoice_with_commission_and_tds(): void
    {
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['tds' => ['enabled' => true, 'rate' => 2, 'threshold' => 0]]);
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['pan' => 'ABCDE1234F']);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $this->commission(['value' => '10']);
        $booking = $this->booking($agency, $agent, Booking::CHANNEL_AGENT, carrier: 'IndiGo');
        $booking->passengers()->create(['name' => 'Ravi Kumar', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'passenger_type' => 'adult']);
        app(CommissionService::class)->applyCommission($booking);
        OwnMarkupRule::withoutTenantScope()->create(['tenant_id' => $agency->id, 'rule_type' => 'fixed_per_booking', 'value' => 200]);
        Sanctum::actingAs($agent, ['*']);

        [$customer, $html] = $this->capture(fn () => $this->get("/api/bookings/{$booking->id}/invoice.pdf?copy=customer")->assertOk());
        $this->assertSame('Invoice', $customer['documentTitle']);
        $this->assertSame('Customer', $customer['billToLabel']);
        $this->assertSame('Ravi Kumar', $customer['billTo']['name']);
        $this->assertEqualsWithDelta(1350.0, $customer['total'], 0.001);
        $this->assertEqualsWithDelta(1350.0, collect($customer['lineItems'])->sum('amount'), 0.001);
        $this->assertStringNotContainsString('Convenience', $html);
        $this->assertStringNotContainsString('Commission', $html);

        [$partner, $html] = $this->capture(fn () => $this->get("/api/bookings/{$booking->id}/invoice.pdf?copy=partner")->assertOk());
        $this->assertSame('Partner Invoice', $partner['documentTitle']);
        $this->assertEqualsWithDelta(1150.0, $partner['total'], 0.001);
        $summary = collect($partner['summaryRows'])->pluck('amount', 'label');
        $this->assertSame(115.0, $summary['Commission earned']);
        $this->assertSame(-2.3, $summary['Less TDS u/s 194H @ 2% (PAN ABCDE1234F)']);
        $this->assertSame(112.7, $summary['Net commission credited to your wallet']);
        $this->assertSame(1037.3, $summary['Your net cost for this booking']);
        $this->assertSame(200.0, $summary['Your markup to the customer']);
        $this->assertSame(312.7, $summary['Your earning on this booking (markup + net commission)']);
        $this->assertStringContainsString('Convenience fee', $html);
    }

    public function test_partner_invoice_is_issued_under_our_gstin_not_the_partners(): void
    {
        // We are in Tamil Nadu (33); the agent is in Delhi (07): IGST, and our GSTIN as seller.
        $this->master->update(['business_registration_no' => '33AAACF1234A1Z5']);
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['business_registration_no' => '07AAACD5678B1Z5']);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $booking = $this->booking($agency, $agent, Booking::CHANNEL_AGENT);
        Sanctum::actingAs($agent, ['*']);

        foreach (['/invoice.pdf?copy=partner', '/invoice.pdf'] as $path) {
            [$data, $html] = $this->capture(fn () => $this->get("/api/bookings/{$booking->id}{$path}")->assertOk());
            $this->assertSame('33AAACF1234A1Z5', $data['gst']['seller_gstin'], $path);
            $this->assertSame('07AAACD5678B1Z5', $data['gst']['buyer_gstin'], $path);
            $this->assertTrue($data['gst']['inter_state'], $path);
            $labels = collect($data['lineItems'])->pluck('label')->implode('|');
            $this->assertStringContainsString('IGST', $labels, $path);
            $this->assertStringNotContainsString('CGST', $labels, $path);
        }
    }

    public function test_a_direct_customer_cannot_ask_for_the_partner_copy(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $customer = $this->createUserForTenant($agency, User::ROLE_CUSTOMER);
        $booking = $this->booking($agency, $agent, Booking::CHANNEL_AGENT);
        $booking->update(['created_by_user_id' => $customer->id]);
        Sanctum::actingAs($customer, ['*']);

        $this->get("/api/bookings/{$booking->id}/invoice.pdf?copy=partner")->assertForbidden();
    }

    /* ---------------- onboarding ---------------- */

    public function test_admin_creates_a_white_label_with_login_wallet_and_api_key_in_one_step(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $r = $this->postJson('/api/admin/partners/onboard', [
            'type' => 'white_label', 'name' => 'Sun Travels', 'subdomain' => 'suntravels', 'custom_domain' => 'book.suntravels.in',
            'admin_name' => 'Sun Admin', 'admin_email' => 'admin@suntravels.in', 'credit_limit' => 50000,
            'services' => ['flight', 'hotel'], 'create_api_key' => true, 'api_domain' => 'suntravels.in', 'pan' => 'abcde1234f',
        ])->assertCreated();

        $tenant = Tenant::query()->findOrFail($r->json('data.tenant.id'));
        $this->assertSame(Tenant::TYPE_WHITE_LABEL, $tenant->type);
        $this->assertSame($this->master->id, $tenant->parent_tenant_id);
        $this->assertSame(['flight', 'hotel'], $tenant->enabled_modules);
        $this->assertSame('ABCDE1234F', $tenant->pan);
        $this->assertSame(User::ROLE_PARTNER_ADMIN, $r->json('data.admin.role'));
        $this->assertSame('50000.00', $r->json('data.wallet.credit_limit'));
        $this->assertSame(40, strlen($r->json('client_secret')));
        $this->assertNotEmpty($r->json('temporary_password'));
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($r->json('temporary_password'), User::query()->where('email', 'admin@suntravels.in')->value('password_hash')));
    }

    public function test_a_white_label_can_onboard_its_agent_but_cannot_give_credit(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        Sanctum::actingAs($this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN), ['*']);
        $body = ['type' => 'agent', 'name' => 'Agent One', 'admin_name' => 'A', 'admin_email' => 'a1@example.test'];

        $this->postJson('/api/admin/partners/onboard', $body + ['credit_limit' => 1000])->assertForbidden();
        $this->postJson('/api/admin/partners/onboard', $body)->assertCreated()->assertJsonPath('data.admin.role', User::ROLE_AGENT);
    }

    public function test_an_agent_login_cannot_onboard_accounts(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_SUB_AGENT);
        Sanctum::actingAs($this->createUserForTenant($agency, User::ROLE_SUB_AGENT), ['*']);
        $this->postJson('/api/admin/partners/onboard', ['type' => 'agent', 'name' => 'X', 'admin_name' => 'X', 'admin_email' => 'x@example.test'])->assertForbidden();
    }

    /* ---------------- queue, balances, reconciliation ---------------- */

    public function test_booking_queue_lists_pending_and_refunds_and_is_scoped(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $held = $this->booking($agency, $agent, Booking::CHANNEL_AGENT, status: Booking::STATUS_HELD);
        $refund = $this->booking($agency, $agent, Booking::CHANNEL_AGENT, status: Booking::STATUS_REFUND_PROCESSING);
        $otherAgency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->booking($otherAgency, $this->createUserForTenant($otherAgency, User::ROLE_AGENT), Booking::CHANNEL_AGENT, status: Booking::STATUS_HELD);

        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson('/api/admin/booking-queue')->assertOk()->assertJsonPath('counts.pending_payment', 2)->assertJsonPath('counts.refund_pending', 1);

        Sanctum::actingAs($agent, ['*']);
        $rows = collect($this->getJson('/api/admin/booking-queue')->assertOk()->json('data'));
        $this->assertEqualsCanonicalizing([$held->id, $refund->id], $rows->pluck('id')->all());
    }

    public function test_supplier_balance_is_read_from_the_supplier_api(): void
    {
        $supplier = Supplier::create(['code' => 'MOCKAIR', 'name' => 'Mock Air', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/admin/supplier-balances')->assertOk()
            ->assertJsonPath('data.0.supplier_code', 'MOCKAIR')
            ->assertJsonPath('data.0.balance', '500000.00')
            ->assertJsonPath('data.0.status', 'ok');

        $this->putJson('/api/admin/finance-settings', ['low_supplier_balance' => 600000])->assertOk();
        $this->getJson('/api/admin/supplier-balances')->assertJsonPath('data.0.status', 'low');
    }

    public function test_wallet_balances_and_reconciliation_catch_a_mismatch(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $wallet = Wallet::query()->create(['tenant_id' => $agency->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $agency->id, 'credit_limit' => 1000]);
        $walletService = app(WalletService::class);
        $walletService->credit($wallet, '10000.00', WalletLedgerEntry::REF_TOPUP, null, 'Top-up', null);
        $booking = $this->booking($agency, $agent, Booking::CHANNEL_AGENT);
        $walletService->debit($wallet->fresh(), '1150.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, $booking->id, 'Booking', null);
        Sanctum::actingAs($this->admin, ['*']);

        $this->getJson('/api/admin/wallet-balances')->assertOk()
            ->assertJsonPath('data.0.balance', '8850.00')->assertJsonPath('data.0.available', '9850.00');

        $rec = $this->getJson('/api/admin/reconciliation')->assertOk()->json('data.0');
        $this->assertSame(10000.0, (float) $rec['top_ups']);
        $this->assertSame(-1150.0, (float) $rec['bookings']);
        $this->assertSame(8850.0, (float) $rec['closing']);
        $this->assertSame(0.0, (float) $rec['difference']);

        // Someone edits the balance by hand: the report shows it.
        Wallet::withoutTenantScope()->whereKey($wallet->id)->update(['balance' => '9000.00']);
        $this->assertSame(150.0, (float) $this->getJson('/api/admin/reconciliation')->json('data.0.difference'));
        $this->get('/api/admin/reconciliation?format=csv')->assertOk()->assertHeader('content-type', 'text/csv; charset=utf-8');

        // Partners only see their own wallets.
        Sanctum::actingAs($this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT), ['*']);
        $this->assertCount(0, $this->getJson('/api/admin/wallet-balances')->json('data'));
        $this->getJson('/api/admin/wallet-balances?tenant_id='.$agency->id)->assertForbidden();
    }

    /* ---------------- helpers ---------------- */

    private function markup(array $attrs): MarkupRule
    {
        $value = $attrs['value'];
        unset($attrs['value']);

        return MarkupRule::withoutTenantScope()->create(array_merge([
            'tenant_id' => $this->master->id, 'rule_type' => 'percentage', 'config' => ['percentage' => $value], 'applies_to_role' => 'b2c',
        ], $attrs));
    }

    private function commission(array $attrs): CommissionRule
    {
        $value = $attrs['value'];
        unset($attrs['value']);

        return CommissionRule::withoutTenantScope()->create(array_merge([
            'tenant_id' => $this->master->id, 'applies_to_type' => Tenant::TYPE_AGENT, 'rule_type' => 'percentage',
            'config' => ['percentage' => $value], 'is_active' => true,
        ], $attrs));
    }

    private function booking(Tenant $tenant, User $user, string $channel, string $status = Booking::STATUS_TICKETED, ?string $carrier = 'IndiGo', ?string $flight = null): Booking
    {
        $booking = Booking::withoutTenantScope()->create([
            'tenant_id' => $tenant->id, 'channel' => $channel, 'created_by_user_id' => $user->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-'.uniqid(), 'status' => $status,
            'supplier_net_amount' => '1000.00', 'markup_amount' => '150.00', 'gross_amount' => '1150.00', 'total_amount' => '1150.00',
            'passenger_count' => 1, 'currency' => 'INR',
            'travel_date_start' => now()->addDays(10)->toDateString(), 'contact_email' => 'traveller@example.test', 'contact_phone' => '9000000000',
        ]);
        $booking->segments()->create(['sequence' => 1, 'origin' => 'MAA', 'destination' => 'DEL', 'carrier_or_provider' => $carrier, 'raw_supplier_payload' => ['flight_number' => $flight]]);
        if ($status === Booking::STATUS_TICKETED) {
            $booking->statusHistory()->create(['from_status' => Booking::STATUS_CONFIRMED, 'to_status' => Booking::STATUS_TICKETED]);
        }

        return $booking->fresh();
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private function capture(callable $request): array
    {
        $data = null;
        $html = null;
        View::composer('pdf.invoice', function ($v) use (&$data, &$html) {
            if ($data === null) {
                $data = $v->getData();
                $html = view('pdf.invoice', $data)->render();
            }
        });
        $request();
        app('events')->forget('composing: pdf.invoice');
        $this->assertNotNull($data);

        return [$data, (string) $html];
    }
}
