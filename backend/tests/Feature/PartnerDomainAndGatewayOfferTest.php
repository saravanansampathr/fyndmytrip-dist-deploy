<?php

namespace Tests\Feature;

use App\Domains\PaymentOffers\Models\PaymentOffer;
use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Middleware\AllowTenantOrigins;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Audit SEC-12 and SEC-13 (30 Dec 2026). */
class PartnerDomainAndGatewayOfferTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
    }

    public function test_a_typed_in_domain_opens_nothing_until_its_dns_check_passes(): void
    {
        config(['cors.allowed_origins' => ['https://demo.fyndmytrip.com'], 'tenancy.default_hosting_suffix' => '.fyndmytrip.com']);
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Rival Claim', 'custom_domain' => 'travels.rival-example.com', 'dns_status' => Tenant::DNS_NOT_CONFIGURED]);
        Cache::forget('security:tenant-domains');

        $this->assertFalse(AllowTenantOrigins::isTenantOrigin('https://travels.rival-example.com'));
        $this->assertNull(Tenant::query()->withCheckedDomain('travels.rival-example.com')->first());
        $r = $this->withHeaders(['Origin' => 'https://travels.rival-example.com'])->getJson('/api/currency-rates');
        $this->assertNotSame('https://travels.rival-example.com', $r->headers->get('Access-Control-Allow-Origin'));

        $wl->forceFill(['dns_status' => Tenant::DNS_VERIFIED])->save();
        Cache::forget('security:tenant-domains');
        $this->assertTrue(AllowTenantOrigins::isTenantOrigin('https://travels.rival-example.com'));
        $this->assertSame($wl->id, Tenant::query()->withCheckedDomain('travels.rival-example.com')->value('id'));
    }

    private function verifyRazorpay(int $paidPaise): void
    {
        PaymentOffer::query()->create(['title' => 'HDFC ₹500 off', 'kind' => 'gateway', 'payment_method' => 'credit_card', 'provider' => 'HDFC',
            'razorpay_offer_id' => 'offer_HDFC500', 'value_type' => 'flat', 'value' => 500, 'status' => 'active']);
        $config = new PaymentGatewayConfig(['gateway' => 'razorpay', 'credentials_encrypted' => ['key_id' => 'rzp_test_x', 'key_secret' => 's']]);
        $txn = new PaymentTransaction(['amount' => 10000, 'currency' => 'INR', 'gateway' => 'razorpay']);
        $txn->gateway_order_id = 'order_X1';
        $sig = hash_hmac('sha256', 'order_X1|pay_X1', 's');
        Http::fake(['api.razorpay.com/v1/payments/pay_X1' => Http::response([
            'id' => 'pay_X1', 'order_id' => 'order_X1', 'amount' => $paidPaise, 'currency' => 'INR', 'status' => 'captured', 'offer_id' => 'offer_HDFC500',
        ])]);

        app(GatewayClient::class)->verify($config, $txn, ['razorpay_payment_id' => 'pay_X1', 'razorpay_signature' => $sig]);
    }

    public function test_our_razorpay_offer_may_take_off_what_it_gives(): void
    {
        $this->verifyRazorpay(950000); // ₹10,000 less the ₹500 offer
        $this->addToAssertionCount(1);
    }

    public function test_our_razorpay_offer_cannot_let_a_far_smaller_payment_through(): void
    {
        $this->expectException(PaymentNotVerifiedException::class);
        $this->verifyRazorpay(100000); // ₹1,000 paid on a ₹10,000 order
    }
}
