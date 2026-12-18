<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class StorefrontTemplatesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private const AXES = ['header', 'hero', 'results', 'details', 'travellers', 'payment', 'footer', 'sections'];

    public function test_the_catalog_has_fifty_plus_distinct_full_flow_templates(): void
    {
        $templates = array_values(array_filter(config('whitelabel_templates'), fn ($t) => $t['family'] === 'classic'));

        $this->assertGreaterThanOrEqual(50, count($templates));
        $this->assertSame(range(1, count($templates)), array_column($templates, 'id'));
        $this->assertCount(count(config('whitelabel_templates')), array_unique(array_column(config('whitelabel_templates'), 'name')));

        $layouts = [];
        foreach ($templates as $tpl) {
            $this->assertSame(self::AXES, array_keys($tpl['storefront_layout']), $tpl['name']);
            $this->assertNotEmpty($tpl['homepage_hero']);
            $layouts[] = implode('|', $tpl['storefront_layout']);
        }
        $this->assertCount(count($templates), array_unique($layouts), 'every template has its own set of page layouts');
    }

    public function test_the_approved_family_has_twenty_plus_templates_four_for_fyndmytrip(): void
    {
        $approved = array_values(array_filter(config('whitelabel_templates'), fn ($t) => $t['family'] === 'approved'));

        $this->assertGreaterThanOrEqual(24, count($approved));
        $this->assertCount(4, array_filter($approved, fn ($t) => $t['audience'] === 'admin'));
        $this->assertGreaterThanOrEqual(20, count(array_filter($approved, fn ($t) => $t['audience'] === 'tenant')));
        $combos = [];
        foreach ($approved as $tpl) {
            $this->assertSame(self::AXES, array_keys($tpl['storefront_layout']), $tpl['name']);
            $l = $tpl['approved_layout'];
            $this->assertMatchesRegularExpression('/^D(0[1-9]|1[0-2])$/', $l['ref']);
            $combos[] = implode('|', [$l['home'], $l['search'], $l['results'], $l['header'], $l['footer']]);
        }
        $this->assertCount(count($approved), array_unique($combos), 'no approved template is only a recolour of another');
        // FyndMyTrip's own four use the logo colours.
        foreach (array_filter($approved, fn ($t) => $t['audience'] === 'admin') as $tpl) {
            $this->assertSame(['#ff234f', '#1e1c66'], [$tpl['approved_layout']['cta'], $tpl['approved_layout']['ink']]);
        }
    }

    public function test_a_partner_can_pick_any_partner_template_and_its_storefront_uses_it(): void
    {
        $master = $this->createMasterTenant();
        $partner = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['subdomain' => 'acme']);
        $admin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        $all = collect(config('whitelabel_templates'));
        $forPartners = $all->where('audience', '!=', 'admin');
        $last = $all->last();
        $approved = $forPartners->firstWhere('family', 'approved');
        $ours = $all->firstWhere('audience', 'admin');

        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/whitelabel/templates')
            ->assertOk()
            ->assertJsonCount($forPartners->count(), 'data');

        // FyndMyTrip's own templates are not a partner's to take.
        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => $ours['id']])
            ->assertStatus(422);

        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => $last['id']])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'acme'.config('tenancy.default_hosting_suffix')])
            ->assertOk()
            ->assertJsonPath('data.template_id', $last['id'])
            ->assertJsonPath('data.template_name', $last['name'])
            ->assertJsonPath('data.storefront_layout.results', $last['storefront_layout']['results']);

        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => $approved['id']])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'acme'.config('tenancy.default_hosting_suffix')])
            ->assertOk()
            ->assertJsonPath('data.template_id', $approved['id'])
            ->assertJsonPath('data.template_family', 'approved')
            ->assertJsonPath('data.approved_layout.home', $approved['approved_layout']['home']);
    }

    public function test_fyndmytrip_and_its_agents_get_the_approved_default_and_partners_keep_theirs(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT);
        $partner = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['subdomain' => 'acme']);
        $subAgent = $this->createChildTenant($partner, Tenant::TYPE_AGENT);

        $current = fn (Tenant $t) => $this->getJson('/api/whitelabel/current', $t->subdomain ? ['X-Storefront-Host' => $t->subdomain.config('tenancy.default_hosting_suffix')] : [])->json('data');

        $this->assertSame(101, $current($master)['template_id']);
        Sanctum::actingAs($this->createUserForTenant($agent, User::ROLE_AGENT), ['*']);
        $this->assertSame(101, $this->getJson('/api/whitelabel/current')->json('data.template_id'));
        $this->app['auth']->forgetGuards();
        // A partner that never picked one keeps the original look, and so do its agents.
        $this->assertSame(1, $current($partner)['template_id']);
        $partner->update(['template_id' => 111]);
        Sanctum::actingAs($this->createUserForTenant($subAgent, User::ROLE_AGENT), ['*']);
        $this->assertSame(111, $this->getJson('/api/whitelabel/current')->json('data.template_id'));
    }
}
