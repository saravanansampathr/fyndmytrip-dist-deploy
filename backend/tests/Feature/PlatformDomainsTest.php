<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Go-live on fyndmytrip.com (docs/deploy/DOMAINS.md): the website, demo and
 * API live on subdomains of the same domain white-label partners get their
 * subdomains on, and nothing may depend on fyndmytrip.in.
 */
class PlatformDomainsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.default_hosting_suffix' => '.fyndmytrip.com']);
        $this->master = $this->createMasterTenant();
        $this->master->update(['name' => 'FyndMyTrip Master', 'subdomain' => null]);
        $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['subdomain' => 'acme', 'name' => 'Acme Travels']);
    }

    public function test_our_own_subdomains_are_the_master_site(): void
    {
        foreach (['fyndmytrip.com', 'www.fyndmytrip.com', 'demo.fyndmytrip.com', 'api.fyndmytrip.com', 'api-demo.fyndmytrip.com', 'partner.fyndmytrip.com'] as $host) {
            $this->app->forgetInstance(\App\Domains\Tenancy\Services\TenantContext::class);
            $this->flushHeaders()->getJson('/api/whitelabel/current', ['X-Storefront-Host' => $host])
                ->assertOk()->assertJsonPath('data.name', 'FyndMyTrip Master');
        }
    }

    public function test_master_shows_fyndmytrip_and_the_one_site_logo_partners_their_own(): void
    {
        $this->master->update(['name' => 'FyndMyTrip (Master)', 'logo_url' => 'https://old.example/old-logo.png']);
        $this->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'fyndmytrip.com'])
            ->assertOk()->assertJsonPath('data.name', 'FyndMyTrip')->assertJsonPath('data.logo_url', null);

        Tenant::where('subdomain', 'acme')->update(['logo_url' => 'https://acme.example/logo.png']);
        $this->app->forgetInstance(\App\Domains\Tenancy\Services\TenantContext::class);
        $this->flushHeaders()->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'acme.fyndmytrip.com'])
            ->assertOk()->assertJsonPath('data.logo_url', 'https://acme.example/logo.png');
    }

    public function test_partner_subdomains_still_resolve_and_unknown_ones_do_not_become_master(): void
    {
        $this->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'acme.fyndmytrip.com'])
            ->assertOk()->assertJsonPath('data.name', 'Acme Travels')
            ->assertJsonPath('data.domain', 'acme.fyndmytrip.com');

        // Unknown partner subdomain: no partner, and not dressed up as master
        // either. (Fresh tenant context, as on a real separate request.)
        $this->app->forgetInstance(\App\Domains\Tenancy\Services\TenantContext::class);
        $this->flushHeaders()->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'nosuchsite.fyndmytrip.com'])
            ->assertOk()->assertJsonPath('data.domain', 'fyndmytrip.com');
    }

    public function test_a_partner_cannot_take_one_of_our_subdomains(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Beta']);
        Sanctum::actingAs($this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN), ['*']);

        foreach (['www', 'api', 'api-demo', 'demo', 'partner', 'mail', 'cdn', 'staging'] as $label) {
            $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['domain_type' => 'subdomain', 'subdomain' => $label])
                ->assertStatus(422)->assertJsonValidationErrors('subdomain');
        }
        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['domain_type' => 'subdomain', 'subdomain' => 'betatravel'])
            ->assertOk();
    }

    public function test_partner_api_spec_names_the_api_host_that_serves_it(): void
    {
        $spec = $this->getJson('https://api.fyndmytrip.com/api/partner/v1/openapi.json')->assertOk()->json();
        $this->assertSame('https://api.fyndmytrip.com/api/partner/v1', $spec['servers'][0]['url']);
    }

    public function test_links_in_emails_use_the_configured_site_not_a_hard_coded_domain(): void
    {
        $this->assertSame('https://fyndmytrip.com', config('app.frontend_url'));

        $code = '';
        foreach (['app', 'config'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir)));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getExtension() === 'php') {
                    $code .= file_get_contents($f->getPathname());
                }
            }
        }
        $this->assertStringNotContainsString('fyndmytrip.in', $code, 'the API must not depend on fyndmytrip.in');
    }
}
