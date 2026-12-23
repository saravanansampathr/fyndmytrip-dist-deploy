<?php

namespace Tests\Feature;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Settings\Services\LaunchReadiness;
use App\Domains\Settings\Services\SystemStatus;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Admin → Launch readiness / `php artisan launch:check`: what still blocks
 * the first real booking. Payment gateways that cannot charge, suppliers
 * whose API is not built, demo suppliers and test keys never count as ready.
 */
class LaunchReadinessTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->master->forceFill(['enabled_modules' => ['flight', 'hotel', 'holiday', 'visa']])->save();
        config(['security.allow_simulated_payments' => false, 'mail.default' => 'smtp']);
    }

    protected function item(string $key): ?array
    {
        return collect(app(LaunchReadiness::class)->run())->firstWhere('key', $key);
    }

    public function test_no_gateway_blocks_and_incomplete_keys_never_count(): void
    {
        $this->assertSame('fail', $this->item('gateway')['level']);

        // PayU charges since Dec 23 2026, but only with both the key and the salt.
        $payu = PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'payu', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['merchant_key' => 'abc']]);
        $this->assertSame('fail', $this->item('gateway')['level']);
        $this->assertNull($this->item('gateway_unsupported'));

        $payu->update(['credentials_encrypted' => ['merchant_key' => 'abc', 'salt' => 'x']]);
        $this->assertStringContainsString('TEST keys', $this->item('gateway')['message']);
    }

    public function test_test_keys_block_on_production_and_live_keys_pass(): void
    {
        $this->app['env'] = 'production';
        $cfg = PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => 'rzp_test_1', 'key_secret' => 's']]);
        $this->assertSame('fail', $this->item('gateway')['level']);
        $this->assertStringContainsString('TEST keys', $this->item('gateway')['message']);

        $cfg->update(['credentials_encrypted' => ['key_id' => 'rzp_live_1', 'key_secret' => 's']]);
        $this->assertSame('ok', $this->item('gateway')['level']);
        $this->assertSame('warn', $this->item('webhook')['level']);

        $cfg->update(['credentials_encrypted' => ['key_id' => 'rzp_live_1', 'key_secret' => 's', 'webhook_secret' => 'w']]);
        $this->assertSame('ok', $this->item('webhook')['level']);
    }

    public function test_suppliers_waiting_for_api_docs_and_demo_suppliers_are_not_ready(): void
    {
        $this->app['env'] = 'production';
        $akbar = Supplier::query()->updateOrCreate(['code' => 'AKBAR'], ['name' => 'Akbar Travels', 'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\AkbarTravelsFlightSupplierAdapter::class]);
        TenantSupplierConfig::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'supplier_id' => $akbar->id, 'is_active' => true,
            'credentials_encrypted' => ['api_key' => 'k', 'api_secret' => 's']]);
        $mock = Supplier::query()->updateOrCreate(['code' => 'MOCKAIR'], ['name' => 'Demo air', 'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'supplier_id' => $mock->id, 'is_active' => true, 'credentials_encrypted' => []]);

        $flight = $this->item('supplier_flight');
        $this->assertSame('fail', $flight['level']);
        $this->assertStringContainsString('Akbar Travels is saved, but its flight API is not built yet', $flight['message']);
        // Services switched off for the site are not listed at all.
        $this->assertNull($this->item('supplier_bus'));

        $tbo = Supplier::query()->updateOrCreate(['code' => 'TBO'], ['name' => 'TBO', 'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\TBOFlightSupplierAdapter::class]);
        TenantSupplierConfig::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'supplier_id' => $tbo->id, 'is_active' => true,
            'credentials_encrypted' => ['client_id' => 'c', 'username' => 'u', 'password' => 'p']]);
        $this->assertSame('ok', $this->item('supplier_flight')['level']);
        $this->assertStringContainsString('TBO', $this->item('supplier_flight')['message']);
    }

    public function test_email_cron_and_company_details(): void
    {
        config(['mail.default' => 'log']);
        $this->assertSame('fail', $this->item('email')['level']);
        $this->assertSame('fail', $this->item('cron')['level']);

        Cache::put(SystemStatus::HEARTBEAT_KEY, now()->toIso8601String());
        config(['mail.default' => 'smtp']);
        $this->assertSame('ok', $this->item('email')['level']);
        $this->assertSame('ok', $this->item('cron')['level']);

        $this->master->forceFill(['legal_name' => 'AFYND PRIVATE LIMITED', 'support_email' => 'care@example.com', 'support_phone' => '+91 90000 00000',
            'business_registration_no' => '33AATCA4633R1Z0'])->save();
        $this->assertSame('ok', $this->item('company')['level']);
    }

    public function test_only_platform_staff_see_the_page_and_the_command_exits_non_zero_while_blocked(): void
    {
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN));
        $res = $this->getJson('/api/admin/launch-readiness')->assertOk();
        $this->assertFalse($res->json('data.ready'));
        $this->assertGreaterThan(0, $res->json('data.fail'));
        $this->assertNotEmpty(collect($res->json('data.items'))->firstWhere('key', 'gateway'));

        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Agent', 'subdomain' => 'agent1']);
        Sanctum::actingAs($this->createUserForTenant($agentTenant, User::ROLE_PARTNER_ADMIN));
        $this->getJson('/api/admin/launch-readiness')->assertForbidden();

        $this->artisan('launch:check')->assertExitCode(1);
    }

    public function test_gateway_screen_marks_gateways_that_cannot_charge(): void
    {
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN));
        $rows = collect($this->getJson('/api/payment-gateway-configs')->assertOk()->json('data'))->keyBy('gateway');
        $this->assertTrue($rows['razorpay']['can_charge']);
        $this->assertTrue($rows['stripe']['can_charge']);
        foreach (['payu', 'cashfree', 'ccavenue'] as $g) {
            $this->assertTrue($rows[$g]['can_charge'], $g);
            $this->assertStringNotContainsString('coming soon', $rows[$g]['label']);
            $this->assertContains('mode', array_column($rows[$g]['credential_fields'], 'key'), $g);
        }
    }

    public function test_demo_site_is_not_blocked_by_demo_payments_and_demo_suppliers(): void
    {
        $this->app['env'] = 'production';
        config(['security.allow_simulated_payments' => true, 'seo.allow_indexing' => false]);
        $mock = Supplier::query()->updateOrCreate(['code' => 'MOCKAIR'], ['name' => 'Demo air', 'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'supplier_id' => $mock->id, 'is_active' => true, 'credentials_encrypted' => []]);
        $this->assertSame('ok', $this->item('simulated')['level']);
        $this->assertSame('warn', $this->item('supplier_flight')['level']);

        // The same server settings on the indexed (live) site block bookings.
        config(['seo.allow_indexing' => true]);
        $this->assertSame('fail', $this->item('simulated')['level']);
        $this->assertSame('fail', $this->item('supplier_flight')['level']);
    }
}
