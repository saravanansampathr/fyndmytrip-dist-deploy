<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Template gallery (tools/template-gallery): a partner picks a ready-made template and makes
 * it its own (colours, font, button shape, search button text); its storefront shows that.
 */
class TemplateGalleryTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function partner(): array
    {
        $master = $this->createMasterTenant();
        $partner = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['subdomain' => 'acme']);
        $admin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);

        return [$partner, $admin];
    }

    public function test_a_partner_saves_a_template_with_its_own_look_and_its_site_shows_it(): void
    {
        [$partner, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $theme = ['primary_color' => '#0f3d3e', 'accent_color' => '#0d9488', 'font_family' => 'poppins', 'button_style' => 'pill', 'cta_label' => 'Find trips'];

        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => 117, 'theme' => $theme])->assertOk();

        $this->getJson("/api/tenants/{$partner->id}/whitelabel")->assertOk()->assertJsonPath('data.theme.cta_label', 'Find trips');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/whitelabel/current', ['X-Storefront-Host' => 'acme'.config('tenancy.default_hosting_suffix')])
            ->assertOk()
            ->assertJsonPath('data.template_id', 117)
            ->assertJsonPath('data.theme', $theme);
    }

    public function test_the_search_button_text_is_short_plain_text(): void
    {
        [$partner, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);

        foreach (['A very long search button text', '<b>Go</b>', 'Say "hi"', "Two\nlines"] as $bad) {
            $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['theme' => ['cta_label' => $bad]])
                ->assertStatus(422)->assertJsonValidationErrors('theme.cta_label');
        }
        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['theme' => ['cta_label' => 'Book now']])->assertOk();
        $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['theme' => ['cta_label' => null]])->assertOk();
    }

    public function test_partners_are_offered_twenty_approved_templates_and_none_of_fyndmytrips(): void
    {
        [$partner, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);

        $offered = collect($this->getJson('/api/whitelabel/templates')->assertOk()->json('data'));
        $approved = $offered->where('family', 'approved');
        $this->assertCount(20, $approved);
        $this->assertCount(0, $offered->where('audience', 'admin'));
        foreach ([101, 102, 103, 104] as $ours) {
            $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => $ours])->assertStatus(422);
        }
        foreach ($approved->pluck('id') as $id) {
            $this->putJson("/api/tenants/{$partner->id}/whitelabel", ['template_id' => $id])->assertOk();
        }
    }
}
