<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\GatewaySettlement;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * White-label / API partners choose, per kind (payment, SMS, WhatsApp,
 * email), FyndMyTrip's gateway or their own. Covers: the choice and who
 * may change what, the live key test, routing of payments and messages,
 * settlement with the partner's wallet, refunds, webhooks, and that one
 * partner can never reach another's keys.
 */
class PartnerGatewayChoiceTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $partner;

    protected Tenant $other;

    protected User $staff;

    protected User $partnerAdmin;

    protected User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.allow_simulated_payments' => true]);
        $this->master = $this->createMasterTenant();
        $this->partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sun Travels', 'subdomain' => 'sun']);
        $this->other = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Moon Trips', 'subdomain' => 'moon']);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->partnerAdmin = $this->createUserForTenant($this->partner, User::ROLE_PARTNER_ADMIN);
        $this->otherAdmin = $this->createUserForTenant($this->other, User::ROLE_PARTNER_ADMIN);
        PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => 'rzp_test_PLATFORM', 'key_secret' => 'platform-secret', 'webhook_secret' => 'platform-wh']]);
    }

    /** @param  int  ...$testStatuses  answers to successive "Test connection" calls */
    protected function fakeRazorpay(int ...$testStatuses): void
    {
        $tests = Http::sequence();
        foreach ($testStatuses ?: [200] as $st) {
            $tests->push(['items' => []], $st);
        }
        Http::fake([
            'api.razorpay.com/v1/payments?*' => $tests,
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_P1'], 200),
            'api.razorpay.com/v1/payments/pay_P1' => Http::response(['id' => 'pay_P1', 'order_id' => 'order_P1', 'amount' => 99999999, 'status' => 'captured', 'currency' => 'INR'], 200),
            'api.razorpay.com/v1/payments/pay_P1/refund' => Http::response(['id' => 'rfnd_P1'], 200),
        ]);
    }

    /** Partner saves its own Razorpay keys (tested on save) and switches payments to them. */
    protected function partnerOwnRazorpay(): PaymentGatewayConfig
    {
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $res = $this->postJson('/api/my/gateways/payment', ['gateway' => 'razorpay', 'credentials' => [
            'key_id' => 'rzp_test_PARTNER1234', 'key_secret' => 'partner-secret', 'webhook_secret' => 'partner-wh',
        ]])->assertCreated();
        $this->assertTrue($res->json('test.ok'), json_encode($res->json('test')));
        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'own']])->assertOk()->assertJsonPath('data.payment.mode', 'own');

        return PaymentGatewayConfig::query()->where('tenant_id', $this->partner->id)->firstOrFail();
    }

    protected function partnerWallet(string $topUp = '0'): Wallet
    {
        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $this->partner->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $this->partner->id]);
        if ((float) $topUp > 0) {
            app(WalletService::class)->credit($wallet, $topUp, WalletLedgerEntry::REF_TOPUP);
        }

        return $wallet->fresh();
    }

    /** A customer of the white-label site holds a package booking and goes to pay by card/UPI. */
    protected function heldPartnerBooking(): array
    {
        $this->seed(HolidaySamplePackageSeeder::class);
        $customer = $this->createUserForTenant($this->partner, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $id = $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => now()->addDays(40)->toDateString(),
            'travelers' => [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing']],
        ])->assertCreated()->json('data.id');
        $this->assertSame($this->partner->id, Booking::withoutTenantScope()->find($id)->tenant_id);
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();

        return [$id, $customer];
    }

    /* ---------------------------------------------------------------- choice */

    public function test_partners_start_on_our_gateways_and_need_tested_keys_to_switch(): void
    {
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $show = $this->getJson('/api/my/gateways')->assertOk();
        $show->assertJsonPath('data.settings.payment.mode', 'platform')->assertJsonPath('data.settings.sms.mode', 'platform');
        $this->assertSame(['razorpay'], $show->json('data.platform.payment'));
        $this->assertFalse($show->json('data.can_edit_terms'));

        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'own']])->assertStatus(422)->assertJsonValidationErrors('payment.mode');

        // Wrong keys: tested, refused, not usable.
        $this->fakeRazorpay(401);
        $res = $this->postJson('/api/my/gateways/payment', ['gateway' => 'razorpay', 'credentials' => ['key_id' => 'rzp_test_BAD', 'key_secret' => 'nope']])->assertCreated();
        $this->assertFalse($res->json('test.ok'));
        $this->assertStringContainsString('refused these keys', $res->json('test.message'));
        $this->assertFalse($res->json('data.verified'));
        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'own']])->assertStatus(422);
    }

    public function test_keys_are_tested_stored_encrypted_and_never_shown_back(): void
    {
        $this->fakeRazorpay();
        $config = $this->partnerOwnRazorpay();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.razorpay.com/v1/payments') && $r->method() === 'GET'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_PARTNER1234:partner-secret')));

        $raw = \DB::table('payment_gateway_configs')->where('id', $config->id)->value('credentials_encrypted');
        $this->assertStringNotContainsString('partner-secret', $raw);

        $body = $this->getJson('/api/my/gateways')->assertOk()->getContent();
        $this->assertStringNotContainsString('partner-secret', $body);
        $this->assertStringNotContainsString('partner-wh', $body);
        $this->assertStringNotContainsString('rzp_test_PARTNER1234', $body);
        $own = $this->getJson('/api/my/gateways')->json('data.payment.own.0');
        $this->assertSame('saved', $own['hints']['key_secret']);
        $this->assertStringEndsWith('1234', $own['hints']['key_id']);
        $this->assertTrue($own['verified']);

        // Unknown credential fields are dropped, not stored.
        $this->postJson('/api/my/gateways/payment', ['gateway' => 'razorpay', 'credentials' => ['evil' => 'x', 'key_secret' => 'partner-secret-2']])->assertCreated();
        $this->assertArrayNotHasKey('evil', $config->fresh()->credentials_encrypted);
        $this->assertSame('partner-secret-2', $config->fresh()->credentials_encrypted['key_secret']);
    }

    public function test_only_staff_set_terms_and_can_lock_a_partner_to_our_gateways(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();

        $this->putJson('/api/my/gateways/settings', ['payment' => ['platform_fee_percent' => 0]])->assertOk(); // unchanged value is fine
        $this->putJson('/api/my/gateways/settings', ['payment' => ['platform_fee_percent' => 5]])->assertForbidden();
        $this->putJson('/api/my/gateways/settings', ['sms' => ['allow_own' => false]])->assertForbidden();
        $this->getJson('/api/admin/partner-gateways')->assertForbidden();
        $this->getJson("/api/admin/partner-gateways/{$this->partner->id}")->assertForbidden();

        Sanctum::actingAs($this->staff, ['*']);
        $list = collect($this->getJson('/api/admin/partner-gateways')->assertOk()->json('data'));
        $this->assertSame('own', $list->firstWhere('id', $this->partner->id)['modes']['payment']);
        $this->assertSame(['razorpay'], $list->firstWhere('id', $this->partner->id)['own_ready']['payment']);
        $this->assertNull($list->firstWhere('id', $this->master->id));

        $this->putJson("/api/admin/partner-gateways/{$this->partner->id}/settings", ['payment' => ['allow_own' => false, 'platform_fee_percent' => 1.5, 'settlement' => 'invoice']])
            ->assertOk()->assertJsonPath('data.payment.mode', 'platform')->assertJsonPath('data.payment.settlement', 'invoice');
        $this->putJson("/api/admin/partner-gateways/{$this->partner->id}/settings", ['payment' => ['platform_fee_percent' => 25]])->assertStatus(422);
        $this->putJson("/api/admin/partner-gateways/{$this->master->id}/settings", ['payment' => ['mode' => 'platform']])->assertStatus(422);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'own']])->assertStatus(422);
    }

    /* ------------------------------------------------------------- isolation */

    public function test_one_partner_can_never_reach_another_partners_keys_or_settlements(): void
    {
        $this->fakeRazorpay();
        $mine = $this->partnerOwnRazorpay();
        GatewaySettlement::create(['tenant_id' => $this->partner->id, 'booking_id' => 1, 'payment_transaction_id' => 991, 'collected_by' => 'partner',
            'gross_amount' => 100, 'partner_owes' => 100, 'settlement_method' => 'wallet', 'status' => 'settled']);

        Sanctum::actingAs($this->otherAdmin, ['*']);
        $this->postJson("/api/my/gateways/payment/{$mine->id}/test")->assertNotFound();
        $this->deleteJson("/api/my/gateways/payment/{$mine->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/my/gateways')->assertOk()->json('data.payment.own'));
        $this->assertSame([], $this->getJson('/api/my/gateway-settlements')->assertOk()->json('data'));
        $this->assertNotNull($mine->fresh());
        // Saving "own" keys always writes to the caller's own account.
        $this->postJson('/api/my/gateways/payment', ['gateway' => 'razorpay', 'tenant_id' => $this->partner->id, 'credentials' => ['key_id' => 'rzp_test_MOON', 'key_secret' => 's']])->assertCreated();
        $this->assertSame('rzp_test_PARTNER1234', $mine->fresh()->credentials_encrypted['key_id']);
        $this->assertSame(1, PaymentGatewayConfig::query()->where('tenant_id', $this->other->id)->count());

        // Customers and staff users of a partner cannot manage gateways.
        Sanctum::actingAs($this->createUserForTenant($this->partner, User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/my/gateways')->assertForbidden();
        Sanctum::actingAs($this->createUserForTenant($this->partner, User::ROLE_STAFF_USER), ['*']);
        $this->getJson('/api/my/gateways')->assertForbidden();

        // The partner sees its own settlement; staff see everyone's.
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $this->assertCount(1, $this->getJson('/api/my/gateway-settlements')->json('data'));
        Sanctum::actingAs($this->staff, ['*']);
        $this->assertCount(1, $this->getJson('/api/admin/gateway-settlements?tenant_id='.$this->partner->id)->json('data'));
        $this->assertCount(0, $this->getJson('/api/admin/gateway-settlements?tenant_id='.$this->other->id)->json('data'));
    }

    public function test_switching_off_keys_in_use_is_refused_and_a_failed_retest_falls_back_to_ours(): void
    {
        $this->fakeRazorpay(200, 401);
        $mine = $this->partnerOwnRazorpay();
        $this->deleteJson("/api/my/gateways/payment/{$mine->id}")->assertStatus(422);
        $this->postJson('/api/my/gateways/payment', ['gateway' => 'razorpay', 'is_active' => false])->assertStatus(422);

        // The keys stop working (e.g. revoked in Razorpay): back to ours.
        $this->postJson("/api/my/gateways/payment/{$mine->id}/test")->assertOk()->assertJsonPath('test.ok', false);
        $this->getJson('/api/my/gateways')->assertJsonPath('data.settings.payment.mode', 'platform');
    }

    /* -------------------------------------------------------------- payments */

    public function test_own_gateway_takes_the_payment_and_the_partner_wallet_pays_us(): void
    {
        $this->fakeRazorpay();
        $config = $this->partnerOwnRazorpay();
        $wallet = $this->partnerWallet('100000.00');
        [$id] = $this->heldPartnerBooking();

        $checkout = $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('rzp_test_PARTNER1234', $checkout['key_id']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.razorpay.com/v1/orders'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_PARTNER1234:partner-secret')));
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->firstOrFail();
        $this->assertSame($config->id, $txn->gateway_config_id);
        $this->assertSame('partner', $txn->collected_by);

        // Signed with OUR secret instead of the partner's: refused.
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'platform-secret')])->assertStatus(402);
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'partner-secret')])->assertOk();

        $booking = Booking::withoutTenantScope()->find($id);
        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->status);
        $row = GatewaySettlement::query()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('partner', $row->collected_by);
        $this->assertSame('settled', $row->status);
        $this->assertEquals((float) $txn->amount, (float) $row->partner_owes);
        $this->assertEqualsWithDelta(100000 - (float) $txn->amount, (float) $wallet->fresh()->balance, 0.001);

        // Refund on the partner's gateway: the partner gets back what it paid us.
        app(PaymentGatewayService::class)->refundToSource($booking, (float) $txn->amount);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'pay_P1/refund') && $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_PARTNER1234:partner-secret')));
        $this->assertEqualsWithDelta(100000, (float) $wallet->fresh()->balance, 0.001);
        $this->assertSame('reversed', $row->fresh()->status);
    }

    /* ------------------------------------- money rule (Saravanan, 2026-11-30)
     * 1. Own gateway + wallet covers the price: partner's gateway takes it,
     *    our price comes out of the partner's wallet, commission credited.
     * 2. Own gateway + wallet too low: NOT blocked; our gateway takes it,
     *    wallet untouched except the commission credit.
     * 3. Our gateway: booking money is ours; partner gets only commission
     *    (and pays our fee if staff set one).
     */

    /** Master pays white-label partners 5% on holidays. */
    protected function partnerCommission(): void
    {
        CommissionRule::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'name' => 'WL holidays 5%',
            'module' => Booking::MODULE_HOLIDAY, 'applies_to_type' => Tenant::TYPE_WHITE_LABEL,
            'rule_type' => CommissionRule::TYPE_PERCENTAGE, 'config' => ['percentage' => 5], 'is_active' => true]);
    }

    protected function commissionCredited(Wallet $wallet, int $bookingId): float
    {
        return (float) WalletLedgerEntry::query()->where('wallet_id', $wallet->id)->where('reference_id', $bookingId)
            ->where('reference_type', WalletLedgerEntry::REF_COMMISSION_PAYOUT)->sum('amount');
    }

    public function test_rule_1_wallet_covers_price_so_partner_gateway_takes_it_and_wallet_pays_us(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();
        $this->partnerCommission();
        $wallet = $this->partnerWallet('100000.00');
        [$id] = $this->heldPartnerBooking();

        $checkout = $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('rzp_test_PARTNER1234', $checkout['key_id']);
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'partner-secret')])->assertOk();

        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('partner', $txn->collected_by);
        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($id)->status);
        $commission = $this->commissionCredited($wallet, $id);
        $this->assertGreaterThan(0, $commission);
        $this->assertEqualsWithDelta(100000 - (float) $txn->amount + $commission, (float) $wallet->fresh()->balance, 0.01);
    }

    public function test_rule_2_wallet_too_low_falls_back_to_our_gateway_instead_of_blocking(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();
        $this->partnerCommission();
        $wallet = $this->partnerWallet('10.00');
        [$id] = $this->heldPartnerBooking();

        // Not refused: our gateway opens with OUR keys.
        $checkout = $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('rzp_test_PLATFORM', $checkout['key_id']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.razorpay.com/v1/orders'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_PLATFORM:platform-secret')));
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'platform-secret')])->assertOk();

        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($id)->status);
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('platform', $txn->collected_by);
        $this->assertNull(PaymentGatewayConfig::query()->find($txn->gateway_config_id)->tenant_id);
        $row = GatewaySettlement::query()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('platform', $row->collected_by);
        $this->assertEquals(0.0, (float) $row->partner_owes);
        // Wallet: nothing taken for the booking, only the commission added.
        $commission = $this->commissionCredited($wallet, $id);
        $this->assertGreaterThan(0, $commission);
        $this->assertEqualsWithDelta(10 + $commission, (float) $wallet->fresh()->balance, 0.01);
        $this->assertFalse(WalletLedgerEntry::query()->where('wallet_id', $wallet->id)->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->exists());
    }

    public function test_rule_2_demo_simulated_payment_with_low_wallet_is_also_taken_on_our_side(): void
    {
        // Demo: no live keys on our side either, so payments are simulated.
        PaymentGatewayConfig::query()->whereNull('tenant_id')->update(['is_active' => false]);
        $this->partner->forceFill(['config' => ['gateways' => ['payment' => ['mode' => 'own']]]])->save();
        $wallet = $this->partnerWallet('10.00');
        [$id] = $this->heldPartnerBooking();
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi'])->assertOk();

        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($id)->status);
        $this->assertSame('platform', GatewaySettlement::query()->where('booking_id', $id)->firstOrFail()->collected_by);
        $this->assertEqualsWithDelta(10, (float) $wallet->fresh()->balance, 0.001);
    }

    public function test_rule_3_our_gateway_keeps_the_booking_money_and_only_credits_commission(): void
    {
        $this->fakeRazorpay();
        $this->partnerCommission();
        $wallet = $this->partnerWallet('0');
        [$id] = $this->heldPartnerBooking();

        $checkout = $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('rzp_test_PLATFORM', $checkout['key_id']);
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'platform-secret')])->assertOk();

        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('platform', $txn->collected_by);
        $commission = $this->commissionCredited($wallet, $id);
        $this->assertGreaterThan(0, $commission);
        $this->assertLessThan((float) $txn->amount, $commission);
        // Wallet holds exactly the commission (no fee set): nothing else in or out.
        $this->assertEqualsWithDelta($commission, (float) $wallet->fresh()->balance, 0.01);
    }

    public function test_platform_mode_uses_our_keys_even_when_the_partner_has_its_own_and_charges_the_fee(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();
        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'platform']])->assertOk();
        Sanctum::actingAs($this->staff, ['*']);
        $this->putJson("/api/admin/partner-gateways/{$this->partner->id}/settings", ['payment' => ['platform_fee_percent' => 2]])->assertOk();
        $wallet = $this->partnerWallet('5000.00');
        [$id] = $this->heldPartnerBooking();

        $checkout = $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('rzp_test_PLATFORM', $checkout['key_id']);
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'platform-secret')])->assertOk();

        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('platform', $txn->collected_by);
        $row = GatewaySettlement::query()->where('booking_id', $id)->firstOrFail();
        $fee = round((float) $txn->amount * 0.02, 2);
        $this->assertEqualsWithDelta($fee, (float) $row->fee_amount, 0.001);
        $this->assertSame('settled', $row->status);
        $this->assertEqualsWithDelta(5000 - $fee, (float) $wallet->fresh()->balance, 0.001);
        $this->assertTrue(WalletLedgerEntry::query()->where('wallet_id', $wallet->id)->where('reference_type', WalletLedgerEntry::REF_GATEWAY_FEE)->exists());
    }

    public function test_webhooks_for_a_partner_order_only_accept_that_partners_secret(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();
        $this->partnerWallet('100000.00');
        [$id] = $this->heldPartnerBooking();
        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk();

        $payload = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_P1', 'order_id' => 'order_P1']]]]);
        $this->call('POST', '/api/payments/webhooks/razorpay', [], [], [], ['HTTP_X-Razorpay-Signature' => hash_hmac('sha256', $payload, 'platform-wh'), 'CONTENT_TYPE' => 'application/json'], $payload)->assertStatus(400);
        $this->call('POST', '/api/payments/webhooks/razorpay', [], [], [], ['HTTP_X-Razorpay-Signature' => hash_hmac('sha256', $payload, 'partner-wh'), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->assertSame('pay_P1', PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->value('gateway_payment_id'));
    }

    public function test_invoice_settlement_records_the_amount_as_due_and_staff_can_mark_it_paid(): void
    {
        $this->fakeRazorpay();
        $this->partnerOwnRazorpay();
        Sanctum::actingAs($this->staff, ['*']);
        $this->putJson("/api/admin/partner-gateways/{$this->partner->id}/settings", ['payment' => ['settlement' => 'invoice']])->assertOk();
        $wallet = $this->partnerWallet();
        [$id] = $this->heldPartnerBooking();

        // Invoice settlement: no wallet balance is needed to take the payment.
        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk();
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'partner-secret')])->assertOk();

        $row = GatewaySettlement::query()->where('booking_id', $id)->firstOrFail();
        $this->assertSame('due', $row->status);
        $this->assertEquals(0.0, (float) $wallet->fresh()->balance);

        Sanctum::actingAs($this->staff, ['*']);
        $list = $this->getJson('/api/admin/gateway-settlements?status=due')->assertOk();
        $this->assertEqualsWithDelta((float) $row->partner_owes, $list->json('totals.due'), 0.001);
        $this->assertStringContainsString('Partner owes', $this->get('/api/admin/gateway-settlements?format=csv')->assertOk()->getContent());
        $this->postJson("/api/admin/gateway-settlements/{$row->id}/mark-paid", ['note' => 'NEFT UTR 123'])->assertOk()->assertJsonPath('data.status', 'settled');

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $this->postJson("/api/admin/gateway-settlements/{$row->id}/mark-paid")->assertForbidden();
    }

    public function test_simulated_demo_payment_in_own_mode_is_settled_like_a_real_one(): void
    {
        // Partner chose own keys that are not a checkout-capable gateway yet:
        // on the demo (simulated payments on) the flow still runs end to end.
        $this->partner->forceFill(['config' => ['gateways' => ['payment' => ['mode' => 'own']]]])->save();
        $wallet = $this->partnerWallet('100000.00');
        [$id] = $this->heldPartnerBooking();
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi'])->assertOk();

        $row = GatewaySettlement::query()->where('booking_id', $id)->firstOrFail();
        $this->assertTrue($row->simulated);
        $this->assertSame('partner', $row->collected_by);
        $this->assertLessThan(100000, (float) $wallet->fresh()->balance);
    }

    public function test_bookings_on_the_platform_site_are_not_settled(): void
    {
        $this->seed(HolidaySamplePackageSeeder::class);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $id = $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => now()->addDays(40)->toDateString(),
            'travelers' => [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing']],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();
        $this->fakeRazorpay();
        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk()->assertJsonPath('data.key_id', 'rzp_test_PLATFORM');
        $this->postJson("/api/holiday-bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_P1|pay_P1', 'platform-secret')])->assertOk();
        $this->assertSame(0, GatewaySettlement::query()->count());
    }

    /* ------------------------------------------------------------- messaging */

    public function test_sms_goes_through_the_partners_own_twilio_only_when_chosen(): void
    {
        NotificationGatewayConfig::create(['tenant_id' => null, 'channel' => 'sms', 'provider' => 'twilio', 'is_active' => true,
            'credentials_encrypted' => ['account_sid' => 'ACplatform00', 'auth_token' => 'pt', 'from_number' => '+15550000']]);
        Http::fake([
            'api.twilio.com/2010-04-01/Accounts/ACpartner123.json' => Http::response(['status' => 'active'], 200),
            'api.twilio.com/*/Messages.json' => Http::response(['sid' => 'SM1'], 201),
        ]);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $res = $this->postJson('/api/my/gateways/messaging', ['channel' => 'sms', 'provider' => 'twilio', 'sender_id' => 'SUNTRV',
            'credentials' => ['account_sid' => 'ACpartner123', 'auth_token' => 'partner-token', 'from_number' => '+15551111']])->assertCreated();
        $this->assertTrue($res->json('test.ok'), json_encode($res->json('test')));
        $this->assertStringNotContainsString('partner-token', $res->getContent());

        $notify = app(NotificationService::class);
        // Still on ours until the partner switches.
        $notify->send('booking_confirmed', 'sms', '9876543210', ['brand_name' => 'Sun'], $this->partner);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'Accounts/ACplatform00/Messages.json'));

        $this->putJson('/api/my/gateways/settings', ['sms' => ['mode' => 'own']])->assertOk();
        $notify->send('booking_confirmed', 'sms', '9876543210', ['brand_name' => 'Sun'], $this->partner->fresh());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'Accounts/ACpartner123/Messages.json'));

        // An agent under the partner inherits the partner's choice.
        $agent = $this->createChildTenant($this->partner, Tenant::TYPE_AGENT);
        Http::fake(['api.twilio.com/*/Messages.json' => Http::response(['sid' => 'SM2'], 201)]);
        $notify->send('booking_confirmed', 'sms', '9876543210', ['brand_name' => 'Sun'], $agent);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'Accounts/ACpartner123/Messages.json'));

        // The other partner still uses ours.
        Http::fake(['api.twilio.com/*/Messages.json' => Http::response(['sid' => 'SM3'], 201)]);
        $notify->send('booking_confirmed', 'sms', '9876543210', ['brand_name' => 'Moon'], $this->other);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'Accounts/ACplatform00/Messages.json'));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'ACpartner123/Messages.json') && str_contains((string) $r['Body'], 'Moon'));
    }

    public function test_smtp_test_never_connects_into_our_own_network_and_unsupported_providers_are_refused(): void
    {
        config(['security.ssrf.allow_private' => false]);
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $res = $this->postJson('/api/my/gateways/messaging', ['channel' => 'email', 'provider' => 'smtp',
            'credentials' => ['host' => 'localhost', 'port' => '587', 'username' => 'u', 'password' => 'p', 'from_email' => 'a@b.test']])->assertCreated();
        $this->assertFalse($res->json('test.ok'));
        $this->assertStringContainsString('inside our own network', $res->json('test.message'));

        $this->postJson('/api/my/gateways/messaging', ['channel' => 'sms', 'provider' => 'gupshup', 'credentials' => ['api_key' => 'k']])->assertStatus(422);
        $this->postJson('/api/my/gateways/payment', ['gateway' => 'paytm', 'credentials' => ['merchant_key' => 'k']])->assertStatus(422);
        $this->postJson('/api/my/gateways/messaging', ['channel' => 'sms', 'provider' => 'twilio', 'test_to' => 'not-a-number', 'credentials' => ['account_sid' => 'ACx12345678', 'auth_token' => 't']])->assertStatus(422);
    }
}
