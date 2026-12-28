<?php

namespace Tests\Feature;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Services\PartnerGatewaySettings;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * WhatsApp as a paid add-on per tenant (Dec 28 2026): switched on when the
 * tenant is created or later from the Tenants list, by the platform's super
 * admin only. With it on, the tenant's own logins use the inbox and link their
 * own number, which then sends their travellers' messages.
 */
class WhatsAppAddonTest extends WhatsAppTestCase
{
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    public function test_the_super_admin_switches_whatsapp_on_when_creating_a_tenant(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->postJson('/api/tenants', ['type' => 'white_label', 'name' => 'Acme Travels', 'whatsapp_addon' => true, 'whatsapp_monthly_fee' => 1499])
            ->assertCreated()
            ->assertJsonPath('data.whatsapp_addon.enabled', true)
            ->assertJsonPath('data.whatsapp_addon.monthly_fee', 1499);
        $this->assertSame(now()->toDateString(), $res->json('data.whatsapp_addon.since'));

        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => 'Plain Agent'])
            ->assertCreated()->assertJsonPath('data.whatsapp_addon.enabled', false);

        // The Tenants list shows it on every row.
        $rows = collect($this->getJson('/api/tenants')->assertOk()->json('data'))->keyBy('name');
        $this->assertTrue($rows['Acme Travels']['whatsapp_addon']['enabled']);
        $this->assertFalse($rows['Plain Agent']['whatsapp_addon']['enabled']);
    }

    public function test_only_the_super_admin_sells_the_add_on(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $partnerAdmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);

        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => 'Sub agent', 'whatsapp_addon' => true])->assertForbidden();
        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => 'Sub agent'])->assertCreated();
        $this->putJson("/api/tenants/{$partner->id}/whatsapp-addon", ['enabled' => true])->assertForbidden();
        $this->assertFalse((bool) ($partner->fresh()->config['addons']['whatsapp']['enabled'] ?? false));

        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson("/api/tenants/{$this->master->id}/whatsapp-addon", ['enabled' => false])->assertStatus(422);
    }

    public function test_without_the_add_on_a_tenant_cannot_open_the_inbox_and_uses_the_platform_number(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $partnerAdmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);

        $this->getJson('/api/whatsapp/conversations')->assertForbidden()->assertJsonPath('addon_required', true);
        $this->getJson('/api/whatsapp/settings')->assertForbidden();
        $settings = app(PartnerGatewaySettings::class)->for($partner->fresh());
        $this->assertFalse($settings['whatsapp']['allow_own']);
        $this->assertSame('platform', $settings['whatsapp']['mode']);

        // Platform staff keep working on the platform's own number.
        Sanctum::actingAs($this->admin, ['*']);
        $this->getJson('/api/whatsapp/conversations')->assertOk();
    }

    public function test_with_the_add_on_the_tenant_links_its_own_number_and_switching_off_pauses_it(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $partnerAdmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);

        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson("/api/tenants/{$partner->id}/whatsapp-addon", ['enabled' => true, 'monthly_fee' => 999])
            ->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.monthly_fee', 999);

        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);
        $this->getJson('/api/whatsapp/conversations')->assertOk();

        // The tenant's own number, linked from its Number tab, sends its travellers' messages.
        $own = $this->metaGateway($partner->id, '5555');
        WhatsAppConnection::query()->create(['gateway_config_id' => $own->id, 'tenant_id' => $partner->id, 'waba_id' => '6666', 'phone_number_id' => '5555',
            'display_phone_number' => '+91 90000 11111', 'status' => WhatsAppConnection::STATUS_CONNECTED, 'connected_at' => now()]);
        $partner->forceFill(['config' => $partner->fresh()->withMergedConfig(['gateways' => ['whatsapp' => ['mode' => 'own']]])])->save();
        $this->assertTrue(app(PartnerGatewaySettings::class)->usesOwn($partner->fresh(), 'whatsapp'));

        Sanctum::actingAs($this->admin, ['*']);
        $row = collect($this->getJson('/api/tenants')->json('data'))->firstWhere('id', $partner->id);
        $this->assertSame('+91 90000 11111', $row['whatsapp_addon']['number']);

        // Off: the inbox closes and the tenant's number is paused, not deleted.
        $this->putJson("/api/tenants/{$partner->id}/whatsapp-addon", ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertFalse($own->fresh()->is_active);
        $this->assertFalse(app(PartnerGatewaySettings::class)->usesOwn($partner->fresh(), 'whatsapp'));
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);
        $this->getJson('/api/whatsapp/conversations')->assertForbidden();

        // On again: the same number comes back, and the price is kept.
        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson("/api/tenants/{$partner->id}/whatsapp-addon", ['enabled' => true])->assertOk()->assertJsonPath('data.monthly_fee', 999);
        $this->assertTrue($own->fresh()->is_active);
        $this->assertSame(1, NotificationGatewayConfig::query()->where('tenant_id', $partner->id)->count());
    }

    public function test_each_tenant_is_billed_by_wallet_or_invoice_and_wallets_wait_for_the_platform_switch(): void
    {
        $wallet = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Wallet Travels']);
        $invoice = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Invoice Tours']);
        $low = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Low Balance']);
        $addon = app(\App\Domains\WhatsApp\Services\WhatsAppAddon::class);
        $w1 = $this->tenantWallet($wallet, '5000');
        $this->tenantWallet($low, '100');

        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson("/api/tenants/{$wallet->id}/whatsapp-addon", ['enabled' => true, 'monthly_fee' => 999, 'billing' => 'wallet'])
            ->assertOk()->assertJsonPath('data.billing', 'wallet');
        $this->putJson("/api/tenants/{$invoice->id}/whatsapp-addon", ['enabled' => true, 'monthly_fee' => 1499, 'billing' => 'invoice'])->assertOk();
        $this->putJson("/api/tenants/{$low->id}/whatsapp-addon", ['enabled' => true, 'monthly_fee' => 999, 'billing' => 'wallet'])->assertOk();
        $this->putJson("/api/tenants/{$low->id}/whatsapp-addon", ['enabled' => true, 'billing' => 'cash'])->assertStatus(422);

        // The platform switch is off: nobody's wallet is touched.
        $this->assertSame(['charged' => 0, 'due' => 0, 'to_invoice' => 1, 'skipped' => 2], $addon->chargeMonth());
        $this->assertSame('5000.00', (string) $w1->fresh()->balance);

        $this->putJson('/api/whatsapp/settings', ['addon_wallet_charging' => true])->assertOk()->assertJsonPath('addon_billing.wallet_charging', true);
        $this->assertSame(['charged' => 1, 'due' => 1, 'to_invoice' => 1, 'skipped' => 0], $addon->chargeMonth());
        $this->assertSame('4001.00', (string) $w1->fresh()->balance);
        $this->assertDatabaseHas('wallet_ledger_entries', ['wallet_id' => $w1->id, 'reference_type' => 'addon_fee', 'amount' => '999.00']);

        // Run again the same month: nobody is charged twice.
        $addon->chargeMonth();
        $this->assertSame('4001.00', (string) $w1->fresh()->balance);

        // Case by case: switch the invoiced tenant to wallet billing and back.
        $this->putJson("/api/tenants/{$invoice->id}/whatsapp-addon", ['enabled' => true, 'billing' => 'wallet'])->assertOk();
        $this->putJson("/api/tenants/{$invoice->id}/whatsapp-addon", ['enabled' => true, 'billing' => 'invoice'])->assertOk()->assertJsonPath('data.billing', 'invoice');

        $list = collect($this->getJson('/api/whatsapp/settings')->assertOk()->json('addon_billing.charges'))->keyBy('tenant');
        $this->assertSame('charged', $list['Wallet Travels']['status']);
        $this->assertSame('due', $list['Low Balance']['status']);
        $this->assertSame('to_invoice', $list['Invoice Tours']['status']);
        $this->postJson('/api/whatsapp/settings/addon-charges/'.$list['Invoice Tours']['id'].'/invoiced')->assertOk();
        $this->postJson('/api/whatsapp/settings/addon-charges/'.$list['Wallet Travels']['id'].'/invoiced')->assertStatus(422);

        // A tenant's own admin cannot see or change the billing.
        $partnerAdmin = $this->createUserForTenant($wallet, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);
        $this->assertArrayNotHasKey('addon_billing', $this->getJson('/api/whatsapp/settings')->assertOk()->json());
        $this->putJson('/api/whatsapp/settings', ['addon_wallet_charging' => false])->assertForbidden();
    }

    protected function tenantWallet(Tenant $tenant, string $balance): \App\Domains\Wallet\Models\Wallet
    {
        $w = \App\Domains\Wallet\Models\Wallet::withoutTenantScope()->firstOrNew(['owner_type' => \App\Domains\Wallet\Models\Wallet::OWNER_TENANT, 'owner_id' => $tenant->id]);
        $w->forceFill(['tenant_id' => $tenant->id, 'currency' => 'INR', 'balance' => $balance, 'status' => 'active'])->save();

        return $w;
    }
}
