<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\RefundService;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Middleware\RestrictCustomerSessions;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Go-live security audit (docs/security/GO_LIVE_AUDIT_2026-12.md). Each
 * test pins one fix so a later change cannot quietly bring the hole back.
 */
class GoLiveSecurityAuditTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    protected function booking(Tenant $tenant, User $by, array $attributes = []): Booking
    {
        return Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $tenant->id,
            'created_by_user_id' => $by->id,
            'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR',
            'gross_amount' => '1000.00',
            'total_amount' => '1000.00',
            'supplier_net_amount' => '900.00',
            'status' => Booking::STATUS_TICKETED,
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ], $attributes));
    }

    /** Records that $amount of $booking was paid from its booker's wallet. */
    protected function paidFromWallet(Booking $booking, string $amount): void
    {
        $wallet = $this->walletFor(User::query()->findOrFail($booking->created_by_user_id));
        $svc = app(WalletService::class);
        $svc->credit($wallet, $amount, WalletLedgerEntry::REF_TOPUP);
        $svc->debit($wallet, $amount, WalletLedgerEntry::REF_BOOKING_PAYMENT, $booking->id, 'test payment');
    }

    // ---- 1. Travellers cannot use back-office pages --------------------

    public function test_a_traveller_cannot_open_the_sites_back_office(): void
    {
        $me = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['name' => 'Someone Else']);
        $this->booking($this->master, $other);
        $this->as($me);

        // Every booking, payment and ledger of the site, analytics and search.
        foreach (['/api/reports/bookings', '/api/reports/payments', '/api/reports/ledger', '/api/reports/summary', '/api/analytics/overview', '/api/admin/search?q=Some', '/api/business-reports/sales', '/api/tenants', "/api/tenants/{$this->master->id}", "/api/tenants/{$this->master->id}/api-credentials", '/api/group-desk'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        // Changing the site's domain/branding, API keys, cashback, commissions, content.
        $this->putJson("/api/tenants/{$this->master->id}/whitelabel", ['support_email' => 'attacker@example.test'])->assertForbidden();
        $this->postJson("/api/tenants/{$this->master->id}/api-credentials", ['name' => 'x'])->assertForbidden();
        $this->postJson('/api/cashback-rules', ['name' => 'x', 'calc_type' => 'percentage', 'value' => 100])->assertForbidden();
        $this->postJson('/api/commission-rules', ['rule_type' => 'percentage', 'percentage' => 50, 'applies_to_type' => 'agent'])->assertForbidden();
        $this->postJson('/api/admin/content', [])->assertForbidden();
        $this->postJson('/api/offline-bookings', [])->assertForbidden();

        // Their own pages still work.
        $this->getJson('/api/my-bookings')->assertOk();
        $this->getJson('/api/wallet')->assertSuccessful();
        $this->getJson('/api/auth/me')->assertOk();
        $this->getJson('/api/support-tickets')->assertOk();
        $this->getJson('/api/loyalty')->assertOk();
    }

    /**
     * Deny by default: any signed-in page not on the traveller list answers
     * 403 for a traveller, so a new admin page is closed to them from day one.
     */
    public function test_every_signed_in_page_off_the_traveller_list_is_closed_to_travellers(): void
    {
        $me = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        config(['security.rate_limits.enabled' => false]);
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || str_starts_with($uri, 'api/partner/') || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)) {
                continue;
            }
            $path = preg_replace('/\{[^}]+\}/', '1', $uri);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                if (RestrictCustomerSessions::allows($method, $path)) {
                    continue;
                }
                try { // "1" does not fit every route (e.g. {action} limited to a list): nothing to call then.
                    if (Route::getRoutes()->match(\Illuminate\Http\Request::create('/'.$path, $method)) !== $route) {
                        continue;
                    }
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                    continue;
                }
                $this->as($me);
                $status = $this->json($method, '/'.$path)->status();
                if ($status !== 403) {
                    $open[] = "{$method} /{$path} -> {$status}";
                }
            }
        }

        $this->assertSame([], $open, "Signed-in pages open to travellers:\n".implode("\n", $open));
    }

    public function test_a_traveller_only_sees_and_raises_tickets_on_their_own_bookings(): void
    {
        $me = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $mine = $this->booking($this->master, $me);
        $theirs = $this->booking($this->master, $other);
        $ticket = SupportTicket::query()->create(['tenant_id' => $this->master->id, 'booking_id' => $theirs->id, 'category' => SupportTicket::CATEGORIES[0], 'subject' => 'Their passport', 'description' => 'private', 'status' => SupportTicket::STATUS_OPEN, 'raised_by_user_id' => $other->id]);

        $this->as($me);
        $this->getJson('/api/support-tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/support-tickets/{$ticket->id}")->assertForbidden();
        $this->postJson("/api/support-tickets/{$ticket->id}/replies", ['message' => 'hi'])->assertForbidden();
        $this->postJson('/api/support-tickets', ['booking_id' => $theirs->id, 'category' => SupportTicket::CATEGORIES[0], 'subject' => 'x', 'description' => 'y'])->assertForbidden();
        $this->postJson('/api/support-tickets', ['booking_id' => $mine->id, 'category' => SupportTicket::CATEGORIES[0], 'subject' => 'x', 'description' => 'y'])->assertCreated();
        $this->getJson('/api/support-tickets')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_partner_logins_other_than_the_admin_cannot_change_the_site_or_create_api_keys(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $desk = $this->createUserForTenant($wl, User::ROLE_STAFF_USER);
        $admin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);

        $this->as($desk)->putJson("/api/tenants/{$wl->id}/whitelabel", ['support_email' => 'x@example.test'])->assertForbidden();
        $this->as($desk)->postJson("/api/tenants/{$wl->id}/api-credentials", ['name' => 'x'])->assertForbidden();
        $this->as($admin)->putJson("/api/tenants/{$wl->id}/whitelabel", ['support_email' => 'help@example.test'])->assertOk();
    }

    public function test_accounts_only_see_their_own_branch_of_the_account_tree(): void
    {
        $wlA = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'A']);
        $wlB = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'B']);
        $agentA = $this->createChildTenant($wlA, Tenant::TYPE_AGENT);
        $admin = $this->createUserForTenant($wlA, User::ROLE_PARTNER_ADMIN);

        $this->as($admin)->getJson("/api/tenants?parent_id={$this->master->id}")->assertForbidden();
        $this->as($admin)->getJson("/api/tenants/{$wlB->id}")->assertForbidden();
        $this->as($admin)->getJson('/api/tenants')->assertOk()->assertJsonPath('data.0.id', $agentA->id);
        $this->as($admin)->getJson("/api/tenants/{$agentA->id}")->assertOk();
    }

    public function test_a_suspended_login_stops_working_at_once(): void
    {
        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $token = $agent->issueApiToken();
        $agent->update(['status' => User::STATUS_SUSPENDED]);

        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    // ---- 2. Payments: the gateway payment must cover today's price -------

    protected function heldHolidayWithRazorpay(User $customer): int
    {
        $this->seed(HolidaySamplePackageSeeder::class);
        PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay', 'credentials_encrypted' => ['key_id' => 'rzp_test_abc', 'key_secret' => 'secret', 'webhook_secret' => 'whsec'], 'is_active' => true, 'priority' => 1]);
        $this->as($customer);

        return (int) $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => now()->addDays(40)->toDateString(),
            'travelers' => [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing']],
        ])->assertCreated()->json('data.id');
    }

    public function test_a_small_card_payment_cannot_pay_for_the_booking_after_switching_the_wallet_part_off(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $id = $this->heldHolidayWithRazorpay($customer);
        $total = (float) Booking::withoutTenantScope()->find($id)->recalculateTotal();
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, number_format($total, 2, '.', ''), WalletLedgerEntry::REF_TOPUP);

        // Wallet pays all but 100; the card page opens for 100 and is paid.
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => $total - 100])->assertOk();
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_small'], 200),
            'api.razorpay.com/v1/payments/pay_small' => Http::response(['id' => 'pay_small', 'order_id' => 'order_small', 'amount' => 10000, 'status' => 'captured', 'currency' => 'INR'], 200),
        ]);
        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->assertJsonPath('data.order_id', 'order_small');

        // Then the wallet part is switched off and the old 100 payment is replayed.
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();
        $sig = hash_hmac('sha256', 'order_small|pay_small', 'secret');
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_small', 'razorpay_signature' => $sig])->assertStatus(402);

        $this->assertSame(Booking::STATUS_HELD, Booking::withoutTenantScope()->find($id)->status);
        $this->assertEquals($total, (float) $wallet->fresh()->balance);
        // The old payment is kept (failed) so a late payment on it is still traceable.
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::withoutTenantScope()->where('gateway_order_id', 'order_small')->value('status'));
    }

    public function test_a_payment_opened_before_the_price_went_up_cannot_confirm_the_booking(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $id = $this->heldHolidayWithRazorpay($customer);
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();
        $old = (int) round((float) Booking::withoutTenantScope()->find($id)->recalculateTotal() * 100);
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_1'], 200),
            'api.razorpay.com/v1/payments/pay_1' => Http::response(['id' => 'pay_1', 'order_id' => 'order_1', 'amount' => $old, 'status' => 'captured', 'currency' => 'INR'], 200),
        ]);
        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk();

        // Something is added to the booking after the payment page opened.
        $b = Booking::withoutTenantScope()->find($id);
        $b->extras_amount = \Brick\Math\BigDecimal::of((string) ($b->extras_amount ?? '0'))->plus('5000')->toScale(2)->__toString();
        $b->total_amount = $b->recalculateTotal();
        $b->save();

        $sig = hash_hmac('sha256', 'order_1|pay_1', 'secret');
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $sig])
            ->assertStatus(402)->assertJsonPath('payment_not_verified', true);
        $this->assertSame(Booking::STATUS_HELD, Booking::withoutTenantScope()->find($id)->status);
    }

    // ---- 3. Offline deposits are approved by FyndMyTrip only ------------

    protected function offlineRequest(User $by, string $amount = '500000'): OfflinePaymentRequest
    {
        $wallet = $this->walletFor($by);

        return OfflinePaymentRequest::withoutTenantScope()->create([
            'tenant_id' => $wallet->tenant_id, 'wallet_id' => $wallet->id, 'requested_by_user_id' => $by->id,
            'payment_mode' => OfflinePaymentRequest::MODE_NEFT, 'amount' => $amount, 'transaction_date' => now()->toDateString(),
            'transaction_ref_number' => 'UTR'.uniqid(), 'status' => OfflinePaymentRequest::STATUS_PENDING,
        ]);
    }

    public function test_agents_and_partners_cannot_approve_offline_deposits_for_themselves_or_their_agents(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $agentTenant = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);

        // These checks are about who may approve at all; the money approval
        // queue (on by default) has its own tests in TwoStepMoneyApprovalTest.
        app(\App\Domains\Settings\Services\SettingsService::class)->put('security', ['two_step_money_approval' => false]);
        $own = $this->offlineRequest($agent);
        $this->as($agent)->postJson("/api/offline-payments/{$own->id}/approve")->assertForbidden();
        $this->as($partner)->postJson("/api/offline-payments/{$own->id}/approve")->assertForbidden();
        $balance = fn () => (float) \App\Domains\Wallet\Models\Wallet::withoutGlobalScopes()->find($own->wallet_id)->balance;
        $this->assertEquals(0, $balance());

        $this->as($staff)->postJson("/api/offline-payments/{$own->id}/approve")->assertOk();
        $this->as($staff)->postJson("/api/offline-payments/{$own->id}/approve")->assertStatus(422);
        $this->assertEquals(500000, $balance());
        $this->assertSame(1, WalletLedgerEntry::withoutGlobalScopes()->where('reference_type', WalletLedgerEntry::REF_OFFLINE_PAYMENT)->count());
    }

    // ---- 4. Refunds never exceed what was paid ---------------------------

    public function test_an_unpaid_booking_cannot_be_refunded_to_a_wallet(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $held = $this->booking($this->master, $customer, ['status' => Booking::STATUS_CANCELLED]);

        $this->as($staff)->postJson("/api/reports/bookings/{$held->id}/refunds", ['method' => 'wallet', 'amount' => 1000])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Nothing was paid for this booking (or it has already been refunded), so there is nothing to refund.']);
        $this->assertEquals(0, (float) $this->walletFor($customer)->fresh()->balance);
    }

    public function test_a_refund_is_capped_at_what_was_paid_and_not_yet_refunded(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = $this->booking($this->master, $customer, ['total_amount' => '1000.00']);
        $this->paidFromWallet($b, '600.00'); // the rest was a coupon / points

        app(\App\Domains\Settings\Services\SettingsService::class)->put('security', ['two_step_money_approval' => false]);
        $svc = app(RefundService::class);
        $this->assertSame('600.00', (string) $svc->refundableAmount($b));
        $this->as($staff)->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'wallet', 'amount' => 1000])->assertStatus(422);
        $this->as($staff)->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'wallet', 'amount' => 600])->assertOk();
        $this->assertSame('0.00', (string) $svc->refundableAmount($b->fresh()));
    }

    public function test_partners_cannot_cancel_paid_bookings_by_hand_or_refund_them_to_a_wallet(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $agentTenant = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        $b = $this->booking($agentTenant, $agent);
        $this->paidFromWallet($b, '1000.00');

        // Marking it cancelled by hand would keep the airline ticket alive.
        $this->as($partner)->postJson("/api/reports/bookings/{$b->id}/status", ['to_status' => 'cancelled'])->assertForbidden();
        $this->as($agent)->postJson("/api/reports/bookings/{$b->id}/status", ['to_status' => 'cancelled'])->assertForbidden();
        $this->as($partner)->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'wallet', 'amount' => 1000])->assertForbidden();
        $this->as($partner)->postJson("/api/reports/bookings/{$b->id}/refunds", ['method' => 'gateway', 'amount' => 1000])->assertForbidden();
        $this->assertSame(Booking::STATUS_TICKETED, $b->fresh()->status);

        // An unpaid hold can still be cancelled by its agent.
        $hold = $this->booking($agentTenant, $agent, ['status' => Booking::STATUS_HELD]);
        $this->as($agent)->postJson("/api/reports/bookings/{$hold->id}/status", ['to_status' => 'cancelled'])->assertOk();
    }

    // ---- 5. Cashback and commission are set by FyndMyTrip only -----------

    public function test_only_fyndmytrip_staff_set_cashback_and_commission(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $agentTenant = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $cashback = ['name' => 'All back', 'calc_type' => 'percentage', 'value' => 100, 'status' => 'active'];

        $this->as($agent)->postJson('/api/cashback-rules', $cashback)->assertForbidden();
        $this->as($partner)->postJson('/api/cashback-rules', $cashback)->assertForbidden();
        $this->as($partner)->postJson('/api/commission-rules', ['rule_type' => 'percentage', 'percentage' => 100, 'applies_to_type' => 'agent'])->assertForbidden();

        $this->as($staff)->postJson('/api/cashback-rules', ['value' => 150] + $cashback)->assertStatus(422);
        $this->as($staff)->postJson('/api/cashback-rules', ['value' => 5] + $cashback)->assertCreated();
        $this->as($staff)->postJson('/api/commission-rules', ['rule_type' => 'percentage', 'percentage' => 2, 'applies_to_type' => 'agent'])->assertCreated();
    }
}
