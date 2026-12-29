<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\PaymentOffers\Models\PaymentOffer;
use App\Domains\PaymentOffers\Models\PaymentOfferClaim;
use App\Domains\PaymentOffers\Services\AfterPaymentService;
use App\Domains\PaymentOffers\Services\PaymentOfferService;
use App\Domains\Payments\Models\PaymentChargeRule;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\PaymentChargeService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\CustomerFare;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BooksEveryService;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Payment charge passed to the customer per gateway and method, B2C and B2B
 * apart, never on UPI or RuPay debit; payment page offers (Saravanan, 2026-12-28).
 */
class PaymentChargesAndOffersTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['holiday_gst' => ['enabled' => false], 'tcs' => ['enabled' => false]]);
        Cache::flush();
        Mail::fake();
        config(['security.allow_simulated_payments' => true]);
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->seedEveryService($this->master);
    }

    protected function rule(string $method, float $percent, string $audience = 'b2c', ?string $gateway = null): PaymentChargeRule
    {
        return PaymentChargeRule::query()->create(['payment_method' => $method, 'percent' => $percent, 'audience' => $audience, 'gateway' => $gateway]);
    }

    protected function heldFlight(User $c): Booking
    {
        $b = $this->searchAndHold('flight', $c)['booking'];
        $this->postJson("/api/flights/bookings/{$b->id}/confirm", ['wallet_amount' => 0])->assertOk()->assertJsonPath('requires_payment', true);

        return $b->fresh();
    }

    public function test_charge_is_off_until_switched_on_and_then_grossed_up_so_the_fare_arrives_whole(): void
    {
        $this->rule('credit_card', 2.0);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        $base = (float) $b->recalculateTotal();

        $off = $this->getJson("/api/payments/charges?booking_id={$b->id}")->assertOk()->json('data');
        $this->assertFalse($off['customer_pays']);
        $this->assertSame('0.00', collect($off['methods'])->firstWhere('method', 'credit_card')['charge']);

        app(PaymentChargeService::class)->save(['b2c_customer_pays' => true]);
        $on = collect($this->getJson("/api/payments/charges?booking_id={$b->id}")->assertOk()->json('data.methods'))->keyBy('method');
        $fee = (float) $on['credit_card']['charge'];
        // After 2% + 18% GST on the whole amount, the fare is left.
        $total = $base + $fee;
        $this->assertEqualsWithDelta($base, $total - $total * 0.02 * 1.18, 0.02);
        $this->assertEqualsWithDelta($base * 0.02417, $fee, 0.5);
        $this->assertSame('0.00', $on['upi']['charge']);
        $this->assertSame('No charge on UPI', $on['upi']['note']);
        $this->assertSame('0.00', $on['debit_card']['charge']); // no debit rule
        // Nothing saved by looking.
        $this->assertEqualsWithDelta($base, (float) $b->fresh()->total_amount, 0.001);

        $this->postJson("/api/flights/bookings/{$b->id}/pay", ['method' => 'credit_card'])->assertOk();
        $paid = $b->fresh();
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->where('status', 'success')->firstOrFail();
        $this->assertEqualsWithDelta($fee, (float) $txn->card_fee, 0.011);
        $this->assertEqualsWithDelta($base + $fee, (float) $paid->total_amount, 0.011);
        $this->assertEqualsWithDelta($fee, PaymentChargeService::feeOf($paid), 0.011);
        $rows = CustomerFare::rows($paid);
        $this->assertContains('Payment charge (incl. GST)', array_column($rows, 'label'));
        $this->assertEqualsWithDelta((float) $paid->total_amount, array_sum(array_column($rows, 'amount')), 0.02);
    }

    public function test_upi_never_carries_a_charge_even_with_a_rule_and_b2b_has_its_own_switch(): void
    {
        $this->assertSame('0.00', app(PaymentChargeService::class)->quote(new Booking(['module' => 'flight', 'channel' => 'direct']), 'upi', 'razorpay', '10000.00')['fee']);
        app(PaymentChargeService::class)->save(['b2c_customer_pays' => true, 'b2b_customer_pays' => false]);
        $this->rule('netbanking', 1.5, 'b2c');
        $this->rule('netbanking', 1.0, 'b2b');
        $svc = app(PaymentChargeService::class);
        $b2c = new Booking(['module' => 'hotel', 'channel' => Booking::CHANNEL_DIRECT]);
        $b2b = new Booking(['module' => 'hotel', 'channel' => Booking::CHANNEL_AGENT]);
        $this->assertGreaterThan(0, (float) $svc->quote($b2c, 'netbanking', 'razorpay', '10000.00')['fee']);
        $this->assertSame('0.00', $svc->quote($b2b, 'netbanking', 'razorpay', '10000.00')['fee']);
        $svc->save(['b2b_customer_pays' => true]);
        $this->assertEqualsWithDelta(10000 / (1 - 0.0118) - 10000, (float) $svc->quote($b2b, 'netbanking', 'cashfree', '10000.00')['fee'], 0.02);
        // Gateways we cannot lock or read back never charge; a partner's own gateway never charges.
        $this->assertSame('0.00', $svc->quote($b2c, 'netbanking', 'payu', '10000.00')['fee']);
        $this->assertSame('0.00', $svc->quote($b2c, 'netbanking', 'razorpay', '10000.00', true)['fee']);
    }

    public function test_paying_by_rupay_debit_or_upi_after_a_card_charge_refunds_the_charge(): void
    {
        app(PaymentChargeService::class)->save(['b2c_customer_pays' => true]);
        $this->rule('debit_card', 1.0);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'debit_card'])->assertOk();
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->where('status', 'initiated')->firstOrFail();
        $fee = (float) $txn->card_fee;
        $this->assertGreaterThan(0, $fee);
        $txn->update(['status' => 'success', 'method' => 'debit_card', 'gateway' => 'razorpay', 'gateway_order_id' => 'order_T1']);

        $config = PaymentGatewayConfig::query()->create(['gateway' => 'razorpay', 'credentials_encrypted' => ['key_id' => 'rzp_test_x', 'key_secret' => 's'], 'is_active' => true]);
        Http::fake([
            'api.razorpay.com/v1/payments/pay_1*' => Http::response(['id' => 'pay_1', 'method' => 'card', 'amount' => (int) round($txn->amount * 100), 'card' => ['network' => 'RuPay', 'type' => 'debit', 'issuer' => 'SBIN']]),
            'api.razorpay.com/v1/payments/pay_1/refund' => Http::response(['id' => 'rfnd_1']),
        ]);
        app(AfterPaymentService::class)->handle($txn->fresh(), $config, 'pay_1');

        $after = $b->fresh();
        $this->assertSame(0.0, PaymentChargeService::feeOf($after));
        $this->assertEqualsWithDelta($fee, (float) $after->metadata['pay_charge_refund']['amount'], 0.011);
        $this->assertSame('rupay_debit', $after->metadata['pay_charge_refund']['paid_with']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/refund') && (int) $r['amount'] === (int) round($fee * 100));
        $this->assertSame('debit_card', $txn->fresh()->raw_gateway_response['paid_with']['method']);
    }

    public function test_offers_listed_on_the_payment_page_and_cashback_only_when_paid_the_offer_way(): void
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        PaymentOffer::query()->create(['title' => 'Paytm wallet cashback', 'kind' => 'cashback', 'payment_method' => 'wallet', 'provider' => 'paytm',
            'value_type' => 'percentage', 'value' => 5, 'max_reward' => 150, 'status' => 'active']);
        PaymentOffer::query()->create(['title' => 'PhonePe cashback', 'kind' => 'provider', 'payment_method' => 'wallet', 'provider' => 'phonepe',
            'value_type' => 'flat', 'value' => 100, 'status' => 'active']);
        PaymentOffer::query()->create(['title' => 'Draft one', 'kind' => 'cashback', 'payment_method' => 'any', 'value' => 50, 'status' => 'draft']);
        PaymentOffer::query()->create(['title' => 'Hotels only', 'kind' => 'provider', 'payment_method' => 'any', 'value' => 50, 'modules' => ['hotel'], 'status' => 'active']);

        $cards = collect($this->getJson("/api/payments/offers?booking_id={$b->id}")->assertOk()->json('data'));
        $this->assertSame(['Paytm wallet cashback', 'PhonePe cashback'], $cards->pluck('title')->all());
        $this->assertSame('5% cashback up to ₹150', $cards[0]['value_text']);
        $this->assertSame(['wallet'], $cards[0]['page_methods']);
        $this->assertNull($cards[1]['reward']);

        // Paid with PhonePe: no Paytm cashback.
        $this->postJson("/api/flights/bookings/{$b->id}/pay", ['method' => 'wallet'])->assertOk();
        // Cashback comes out of our margin (audit 29 Dec 2026, ACC-3): give the
        // test fare ₹500 of margin so the ₹150 cashback fits.
        $b->refresh()->forceFill(['supplier_net_amount' => (string) ((float) $b->gross_amount - 500)])->saveQuietly();
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->where('status', 'success')->firstOrFail();
        $raw = $txn->raw_gateway_response;
        $raw['paid_with'] = ['method' => 'wallet', 'provider' => 'phonepe', 'source' => 'razorpay'];
        $txn->forceFill(['raw_gateway_response' => $raw])->save();
        PaymentOfferClaim::query()->delete();
        app(PaymentOfferService::class)->creditCashback($b->fresh(), $c);
        $claim = PaymentOfferClaim::query()->firstOrFail();
        $this->assertSame('not_eligible', $claim->status);

        // Paid with Paytm: 5% capped at 150 to the wallet.
        PaymentOfferClaim::query()->delete();
        $raw['paid_with']['provider'] = 'paytm';
        $txn->forceFill(['raw_gateway_response' => $raw])->save();
        app(PaymentOfferService::class)->creditCashback($b->fresh(), $c);
        $claim = PaymentOfferClaim::query()->firstOrFail();
        $this->assertSame('credited', $claim->status);
        $this->assertEqualsWithDelta(min(150, round((float) $txn->amount * 0.05, 2)), $claim->amount, 0.011);
        // Once only.
        app(PaymentOfferService::class)->creditCashback($b->fresh(), $c);
        $this->assertSame(1, PaymentOfferClaim::query()->count());
    }

    public function test_coupon_extras_cap_first_booking_and_payment_method_lock(): void
    {
        $coupon = Coupon::query()->create(['code' => 'UPI10', 'discount_type' => 'percentage', 'value' => 10, 'applicable_modules' => ['flight'],
            'valid_from' => now()->subDay(), 'valid_to' => now()->addMonth(), 'status' => 'active', 'max_discount' => 100, 'payment_methods' => ['upi'], 'max_uses_per_user' => 5]);
        $this->assertSame('100.00', app(\App\Domains\Coupons\Services\CouponService::class)->calculateDiscount($coupon, '5000.00'));

        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->searchAndHold('flight', $c)['booking'];
        $this->postJson("/api/flights/bookings/{$b->id}/coupon", ['code' => 'UPI10'])->assertOk();
        $this->postJson("/api/flights/bookings/{$b->id}/confirm", ['wallet_amount' => 0])->assertOk();
        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'credit_card'])->assertStatus(402)
            ->assertJsonFragment(['message' => 'Code UPI10 works only when you pay by UPI. Choose that method, or remove the code to pay another way.']);
        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'upi'])->assertOk();
        $this->postJson("/api/flights/bookings/{$b->id}/pay", ['method' => 'upi'])->assertOk();

        $coupon->update(['first_booking_only' => true, 'payment_methods' => null]);
        $b2 = $this->searchAndHold('flight', $c)['booking'];
        $this->postJson("/api/flights/bookings/{$b2->id}/coupon", ['code' => 'UPI10'])->assertStatus(422);
    }

    public function test_only_a_super_admin_changes_charges_and_switches_on_money_offers(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/admin/payment-charges')->assertOk()->assertJsonPath('can_edit', false);
        $this->putJson('/api/admin/payment-charges/settings', ['b2c_customer_pays' => true])->assertForbidden();
        $this->postJson('/api/admin/payment-charge-rules', ['payment_method' => 'upi', 'audience' => 'b2c', 'percent' => 1])->assertForbidden();
        $this->postJson('/api/admin/payment-offers', ['title' => 'Paytm 5%', 'kind' => 'cashback', 'payment_method' => 'wallet', 'value_type' => 'flat', 'value' => 50, 'audience' => 'b2c', 'status' => 'active'])->assertForbidden();
        $this->postJson('/api/admin/payment-offers', ['title' => 'Paytm 5%', 'kind' => 'cashback', 'payment_method' => 'wallet', 'value_type' => 'flat', 'value' => 50, 'audience' => 'b2c', 'status' => 'draft'])->assertCreated();

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/admin/payment-charges/settings', ['b2c_customer_pays' => true])->assertOk()->assertJsonPath('settings.b2c_customer_pays', true);
        // UPI can't have a rule at all.
        $this->postJson('/api/admin/payment-charge-rules', ['payment_method' => 'upi', 'audience' => 'b2c', 'percent' => 1])->assertStatus(422);
        $this->postJson('/api/admin/payment-charge-rules', ['payment_method' => 'credit_card', 'audience' => 'b2b', 'percent' => 1.8, 'gateway' => 'cashfree'])->assertCreated();
        $p = $this->postJson('/api/admin/payment-charges/preview', ['percent' => 2, 'amount' => 10000])->assertOk()->json('data');
        $this->assertEqualsWithDelta(10000, (float) $p['you_receive'], 0.02);
        $this->postJson('/api/admin/payment-offers', ['title' => 'Razorpay HDFC', 'kind' => 'gateway', 'payment_method' => 'credit_card', 'value_type' => 'flat', 'value' => 500, 'audience' => 'b2c', 'status' => 'active'])->assertStatus(422);
        $this->postJson('/api/admin/payment-offers', ['title' => 'Razorpay HDFC', 'kind' => 'gateway', 'payment_method' => 'credit_card', 'provider' => 'HDFC', 'razorpay_offer_id' => 'offer_ABC123', 'value_type' => 'flat', 'value' => 500, 'audience' => 'b2c', 'status' => 'active'])->assertCreated();
    }
}
