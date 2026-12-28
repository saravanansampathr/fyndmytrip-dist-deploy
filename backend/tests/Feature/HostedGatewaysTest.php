<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Payments\Services\GatewayTester;
use App\Domains\Payments\Services\Hosted\CcAvenue;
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
 * PayU, Cashfree and CCAvenue take real payments (Dec 23 2026): the customer pays on the gateway's
 * own page, the reply is checked (hash, encryption or the gateway's API) and only then is the
 * booking confirmed. Rupees only; test or live from the saved Mode.
 */
class HostedGatewaysTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        config(['security.allow_simulated_payments' => false]);
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->seedEveryService($this->master);
    }

    protected function useGateway(string $gateway, array $creds): void
    {
        PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => $gateway, 'is_active' => true, 'priority' => 1, 'credentials_encrypted' => $creds]);
        PaymentMethodRoute::query()->create(['tenant_id' => null, 'payment_method' => 'upi', 'gateway' => $gateway, 'is_active' => true]);
    }

    /** @return array{0: Booking, 1: array} a held hotel booking and the opened checkout */
    protected function openCheckout(): array
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '+919876543210']);
        Sanctum::actingAs($c, ['*']);
        $b = $this->searchAndHold('hotel', $c)['booking'];
        $b->forceFill(['contact_phone' => '+919876543210'])->save();
        $this->postJson("/api/hotels/bookings/{$b->id}/confirm", ['wallet_amount' => 0])->assertOk();
        $open = $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'upi', 'currency' => 'USD'])->assertOk()->json('data');
        $this->assertSame('hosted', $open['mode']);
        $this->assertSame('INR', $open['currency'], 'rupees only, whatever currency the prices show in');
        $this->assertStringContainsString('/payments/hosted/', $open['checkout_url']);

        return [$b, $open];
    }

    protected function txn(Booking $b): PaymentTransaction
    {
        return PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->latest('id')->firstOrFail();
    }

    public function test_payu_pays_after_the_reverse_hash_and_verify_api_agree(): void
    {
        $this->useGateway('payu', ['merchant_key' => 'gtKFFx', 'salt' => 'eCwWELxi', 'mode' => 'test']);
        [$b, $open] = $this->openCheckout();
        $txn = $this->txn($b);
        $amount = number_format((float) $txn->charge_amount, 2, '.', '');

        // The start page posts a hashed form to PayU's test site.
        $page = $this->get($open['checkout_url'])->assertOk()->getContent();
        $this->assertStringContainsString('https://test.payu.in/_payment', $page);
        $this->assertStringContainsString('name="txnid" value="'.$txn->gateway_order_id.'"', $page);
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $open['checkout_url']))->assertForbidden();

        // A reply with a wrong hash is ignored (and PayU itself says it is not paid yet).
        $payuPaid = false;
        Http::fake(['test.payu.in/merchant/postservice.php*' => function () use (&$payuPaid, $txn, $amount) {
            return Http::response($payuPaid
                ? ['status' => 1, 'transaction_details' => [$txn->gateway_order_id => ['status' => 'success', 'amt' => $amount, 'mihpayid' => '403993715']]]
                : ['status' => 0, 'transaction_details' => []], 200);
        }]);
        $reply = ['txnid' => $txn->gateway_order_id, 'status' => 'success', 'amount' => $amount, 'productinfo' => 'x', 'firstname' => 'A', 'email' => 'a@b.c', 'udf1' => (string) $txn->id, 'mihpayid' => '403993715'];
        $this->post('/api/payments/hosted/payu/return', $reply + ['hash' => 'nope'])->assertRedirect();
        $this->assertFalse($this->getJson("/api/payments/checkout/{$open['transaction_id']}/status")->json('data.paid'));

        $payuPaid = true;
        $hash = hash('sha512', implode('|', ['eCwWELxi', 'success', '', '', '', '', '', '', '', '', '', (string) $txn->id, 'a@b.c', 'A', 'x', $amount, $txn->gateway_order_id, 'gtKFFx']));
        $back = $this->post('/api/payments/hosted/payu/return', $reply + ['hash' => $hash]);
        $this->assertStringContainsString('status=success', $back->headers->get('Location'));
        $this->assertTrue($this->getJson("/api/payments/checkout/{$open['transaction_id']}/status")->json('data.paid'));

        $this->postJson("/api/hotels/bookings/{$b->id}/pay", ['method' => 'upi'])->assertOk();
        $this->assertSame('403993715', $this->txn($b)->gateway_payment_id);
        $this->assertContains($b->fresh()->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED]);
    }

    public function test_cashfree_order_is_created_and_paid_status_is_read_from_cashfree(): void
    {
        $this->useGateway('cashfree', ['app_id' => 'TEST123', 'secret_key' => 'cfsk_test', 'mode' => 'test']);
        Http::fake(function ($r) {
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/pg/orders')) {
                return Http::response(['order_id' => $r['order_id'], 'payment_session_id' => 'session_abc'], 200);
            }
            if (str_contains($r->url(), '/payments')) {
                return Http::response([['cf_payment_id' => 885, 'payment_status' => 'SUCCESS']], 200);
            }

            return Http::response(['order_status' => 'PAID', 'order_amount' => 999999, 'order_currency' => 'INR', 'cf_order_id' => 1], 200);
        });
        [$b, $open] = $this->openCheckout();
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://sandbox.cashfree.com/pg/orders') && $r->hasHeader('x-client-id', 'TEST123') && $r['order_currency'] === 'INR');
        $this->assertStringContainsString('session_abc', $this->get($open['checkout_url'])->assertOk()->getContent());

        $txn = $this->txn($b);
        $this->get('/api/payments/hosted/cashfree/return?order_id='.$txn->gateway_order_id)->assertRedirect();
        $this->postJson("/api/hotels/bookings/{$b->id}/pay", ['method' => 'upi'])->assertOk();
        $this->assertSame('885', $this->txn($b)->gateway_payment_id);
    }

    public function test_ccavenue_reply_only_counts_when_it_opens_with_our_working_key(): void
    {
        $key = str_repeat('A1', 16);
        $this->useGateway('ccavenue', ['merchant_id' => '123456', 'access_code' => 'AVXX01', 'working_key' => $key, 'mode' => 'test']);
        [$b, $open] = $this->openCheckout();
        $txn = $this->txn($b);
        $page = $this->get($open['checkout_url'])->assertOk()->getContent();
        $this->assertStringContainsString('test.ccavenue.com/transaction/transaction.do', $page);
        preg_match('/name="encRequest" value="([0-9a-f]+)"/', $page, $m);
        parse_str(CcAvenue::decrypt($m[1], $key), $sent);
        $this->assertSame($txn->gateway_order_id, $sent['order_id']);
        $this->assertSame('INR', $sent['currency']);

        $amount = number_format((float) $txn->charge_amount, 2, '.', '');
        $forged = CcAvenue::encrypt(http_build_query(['order_id' => $txn->gateway_order_id, 'order_status' => 'Success', 'amount' => $amount, 'tracking_id' => '1']), str_repeat('B2', 16));
        $this->post('/api/payments/hosted/ccavenue/return', ['encResp' => $forged, 'orderNo' => $txn->gateway_order_id]);
        $this->assertFalse($this->getJson("/api/payments/checkout/{$open['transaction_id']}/status")->json('data.paid'), 'a reply made with another key is ignored');

        // CCAvenue's order status API is the judge: the encrypted reply is not signed,
        // so a reply saying "Success" for an order CCAvenue reports unpaid is refused.
        $ccStatus = 'Aborted';
        Http::fake(['apitest.ccavenue.com/*' => function () use (&$ccStatus, $txn, $amount, $key) {
            $json = json_encode(['order_no' => $txn->gateway_order_id, 'order_status' => $ccStatus, 'order_amt' => $amount, 'order_currncy' => 'INR', 'reference_no' => '310008']);

            return Http::response('status=0&enc_response='.CcAvenue::encrypt($json, $key));
        }]);
        $real = CcAvenue::encrypt(http_build_query(['order_id' => $txn->gateway_order_id, 'order_status' => 'Success', 'amount' => $amount, 'currency' => 'INR', 'tracking_id' => '310008']), $key);
        $this->post('/api/payments/hosted/ccavenue/return', ['encResp' => $real, 'orderNo' => $txn->gateway_order_id])->assertRedirect();
        $this->assertFalse($this->getJson("/api/payments/checkout/{$open['transaction_id']}/status")->json('data.paid'), 'a Success reply for an order CCAvenue says is unpaid is refused');
        $this->postJson("/api/hotels/bookings/{$b->id}/pay", ['method' => 'upi'])->assertStatus(402);

        $ccStatus = 'Successful';
        $this->post('/api/payments/hosted/ccavenue/return', ['encResp' => $real, 'orderNo' => $txn->gateway_order_id])->assertRedirect();
        $this->postJson("/api/hotels/bookings/{$b->id}/pay", ['method' => 'upi'])->assertOk();
        $this->assertSame('310008', $this->txn($b)->gateway_payment_id);
    }

    public function test_gateways_can_charge_and_keys_are_checked(): void
    {
        foreach (['payu', 'cashfree', 'ccavenue'] as $g) {
            $this->assertContains($g, GatewayClient::SUPPORTED);
        }
        Http::fake(['sandbox.cashfree.com/*' => Http::response(['message' => 'order not found'], 404)]);
        $cf = PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'cashfree', 'is_active' => true, 'priority' => 1, 'credentials_encrypted' => ['app_id' => 'A', 'secret_key' => 'B']]);
        $this->assertTrue(app(GatewayTester::class)->testPayment($cf)['ok']);
        $this->assertFalse(app(GatewayClient::class)->isLive($cf), 'test unless Mode says live');
    }
}
