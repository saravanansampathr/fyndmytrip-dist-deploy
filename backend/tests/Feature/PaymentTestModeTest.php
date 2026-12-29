<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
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
 * Test payments on demo (Saravanan, 2026-12-29): test keys only off the live
 * API, and failed or abandoned attempts written on the booking, which stays on hold.
 */
class PaymentTestModeTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['holiday_gst' => ['enabled' => false], 'tcs' => ['enabled' => false]]);
        Cache::flush();
        Mail::fake();
        config(['security.allow_simulated_payments' => true, 'security.is_live_api' => false]);
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->seedEveryService($this->master);
    }

    protected function heldFlight(User $c): Booking
    {
        $b = $this->searchAndHold('flight', $c)['booking'];
        $this->postJson("/api/flights/bookings/{$b->id}/confirm", ['wallet_amount' => 0])->assertOk()->assertJsonPath('requires_payment', true);

        return $b->fresh();
    }

    protected function razorpay(string $keyId): PaymentGatewayConfig
    {
        return PaymentGatewayConfig::query()->create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => $keyId, 'key_secret' => 'secret', 'webhook_secret' => 'wh']]);
    }

    public function test_a_test_server_refuses_live_keys_when_saving_and_when_paying(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/payment-gateway-configs', ['gateway' => 'razorpay', 'target' => 'platform', 'credentials' => ['key_id' => 'rzp_live_ABC', 'key_secret' => 'x']])
            ->assertStatus(422)->assertJsonPath('errors.credentials.0', 'Test keys only on this server.');
        $this->postJson('/api/payment-gateway-configs', ['gateway' => 'cashfree', 'target' => 'platform', 'credentials' => ['app_id' => 'a', 'secret_key' => 'b', 'mode' => 'live']])->assertStatus(422);
        $this->postJson('/api/payment-gateway-configs', ['gateway' => 'razorpay', 'target' => 'platform', 'credentials' => ['key_id' => 'rzp_test_ABC', 'key_secret' => 'x']])->assertCreated();

        // Live keys saved before the check: not used for a test payment.
        PaymentGatewayConfig::query()->where('gateway', 'razorpay')->first()?->forceFill(['credentials_encrypted' => ['key_id' => 'rzp_live_OLD', 'key_secret' => 's']])->save();
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        Http::fake(['api.razorpay.com/*' => Http::response(['id' => 'order_X'], 200)]);
        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'credit_card'])->assertStatus(402)
            ->assertJsonPath('message', 'This test site has live payment keys. Payment is stopped so no real money is taken: put test keys in Payment gateways.');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'razorpay'));

        // The live API itself takes live keys.
        config(['security.is_live_api' => true]);
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/payment-gateway-configs', ['gateway' => 'stripe', 'target' => 'platform', 'credentials' => ['publishable_key' => 'pk_live_1', 'secret_key' => 'sk_live_1']])->assertCreated();
    }

    public function test_failed_and_abandoned_attempts_go_on_the_booking_and_it_stays_on_hold(): void
    {
        $this->razorpay('rzp_test_KEY');
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        Http::fake([
            'api.razorpay.com/v1/orders/order_T1/payments' => Http::sequence()
                ->push(['items' => []])
                ->push(['items' => [['id' => 'pay_F1', 'method' => 'upi', 'status' => 'failed', 'error_description' => 'Payment failed because the UPI ID is incorrect', 'created_at' => time()]]])
                ->push(['items' => [['id' => 'pay_F1', 'method' => 'upi', 'status' => 'failed', 'error_description' => 'Payment failed because the UPI ID is incorrect', 'created_at' => time()]]]),
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_T1', 'amount' => 100, 'currency' => 'INR'], 200),
        ]);
        $open = $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'upi'])->assertOk()->json('data');
        $this->assertSame('razorpay', $open['mode']);
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->latest('id')->first();

        // 1. Closed without trying: one note, then nothing more within a minute.
        $this->postJson("/api/payments/checkout/{$txn->id}/closed", ['how' => 'dismissed'])->assertOk()
            ->assertJsonPath('data.paid', false)->assertJsonPath('data.message', 'Payment was not completed. Your booking is still on hold, so you can pay again.');
        $this->assertSame(1, BookingEvent::query()->where('booking_id', $b->id)->where('message', 'like', '%closed the payment page%')->count());

        // 2. A failed UPI attempt: on the booking once, with the gateway's reason.
        $r = $this->postJson("/api/payments/checkout/{$txn->id}/closed", ['how' => 'failed'])->assertOk()->json('data');
        $this->assertStringContainsString('UPI ID is incorrect', $r['message']);
        $this->postJson("/api/payments/checkout/{$txn->id}/closed", ['how' => 'failed'])->assertOk();
        $this->assertSame(1, BookingEvent::query()->where('booking_id', $b->id)->where('event_type', BookingEvent::TYPE_PAYMENT_FAILED)->count());

        $this->assertSame(Booking::STATUS_HELD, $b->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_INITIATED, $txn->fresh()->status);
        $this->assertSame('failed', $txn->fresh()->raw_gateway_response['attempts']['pay_F1']['status']);

        // Another customer cannot touch it.
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_CUSTOMER), ['*']);
        $this->postJson("/api/payments/checkout/{$txn->id}/closed")->assertForbidden();
    }

    public function test_the_payment_page_knows_test_simulated_and_live_modes(): void
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->heldFlight($c);
        $d = $this->getJson("/api/payments/charges?booking_id={$b->id}")->assertOk()->json('data');
        $this->assertTrue($d['test_server']);
        $this->assertSame('simulated', collect($d['methods'])->firstWhere('method', 'upi')['mode']);
        $this->razorpay('rzp_test_KEY');
        $this->assertSame('test', collect($this->getJson("/api/payments/charges?booking_id={$b->id}")->json('data.methods'))->firstWhere('method', 'upi')['mode']);
    }
}
