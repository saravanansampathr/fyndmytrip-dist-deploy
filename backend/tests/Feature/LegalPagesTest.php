<?php

namespace Tests\Feature;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The legal pages (Dec 2026): company details are entered once and filled
 * into every page, partners with their own legal name get their own details,
 * and the publish command never overwrites a page an admin already saved.
 */
class LegalPagesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->master->update(['name' => 'FyndMyTrip']);
    }

    public function test_company_details_fill_every_published_page(): void
    {
        $this->artisan('cms:publish-legal', ['--apply' => true])->expectsOutputToContain('PUBLISH-OK')->assertSuccessful();
        $this->assertSame(7, CmsPage::query()->whereNull('tenant_id')->where('is_published', true)->count());

        // Blank details show as visible bracketed labels.
        $page = $this->getJson('/api/pages/grievance-redressal')->assertOk()->json('data');
        $this->assertStringContainsString('[CIN]', $this->getJson('/api/pages/terms-and-conditions')->json('data.body'));
        $this->assertStringContainsString('[Grievance officer name]', $page['body']);

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/admin/page-legal-details', [
            'legal_name' => 'Afynd Pvt Ltd', 'business_address' => "12 Anna Salai\nChennai 600002", 'business_registration_no' => '33abcde1234f1z5',
            'cin' => 'u12345tn2020ptc000000', 'support_email' => 'help@example.test', 'support_phone' => '+91 44 0000 0000',
            'grievance_name' => 'A. Officer', 'grievance_designation' => 'Grievance Officer', 'grievance_email' => 'grievance@example.test',
        ])->assertOk()->assertJsonPath('data.missing', ['whatsapp']);

        $terms = $this->getJson('/api/pages/terms-and-conditions')->json('data.body');
        $this->assertStringContainsString('FyndMyTrip is a brand of Afynd Pvt Ltd and a product of FyndTech, a division of Afynd Pvt Ltd.', $terms);
        $this->assertStringContainsString('CIN U12345TN2020PTC000000', $terms);
        $this->assertStringContainsString('12 Anna Salai, Chennai 600002', $terms);
        $this->assertStringNotContainsString('{{', $terms);
        $this->assertStringContainsString('A. Officer', $this->getJson('/api/pages/grievance-redressal')->json('data.body'));
        // Privacy email falls back to support email.
        $this->assertStringContainsString('help@example.test', $this->getJson('/api/pages/privacy-policy')->json('data.body'));
        // The stored page still holds tokens, so later edits to the details apply everywhere.
        $this->assertStringContainsString('{{legal_name}}', CmsPage::query()->where('slug', 'disclaimer')->value('body'));
    }

    public function test_a_partner_with_its_own_legal_name_gets_its_own_details(): void
    {
        $this->master->update(['legal_name' => 'Afynd Pvt Ltd']);
        $acme = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
        $this->artisan('cms:publish-legal', ['--apply' => true, '--only' => 'disclaimer'])->assertSuccessful();

        // Without its own legal name the partner site shows the platform's details.
        $body = $this->withHeaders(['X-Storefront-Host' => 'acmetravel.com'])->getJson('/api/pages/disclaimer')->json('data.body');
        $this->assertStringContainsString('Afynd Pvt Ltd', $body);

        $acme->update(['legal_name' => 'Acme Holidays LLP']);
        $body = $this->withHeaders(['X-Storefront-Host' => 'acmetravel.com'])->getJson('/api/pages/disclaimer')->json('data.body');
        $this->assertStringContainsString('Acme Travel is operated by Acme Holidays LLP. Bookings run on the FyndMyTrip platform, a product of FyndTech, a division of Afynd Pvt Ltd.', $body);

        // A partner admin edits only its own details.
        $partnerAdmin = $this->createUserForTenant($acme, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($partnerAdmin, ['*']);
        $this->putJson('/api/admin/page-legal-details', ['cin' => 'ACME123'])->assertOk();
        $this->assertSame('ACME123', $acme->fresh()->config['legal']['cin']);
        $this->assertArrayNotHasKey('legal', $this->master->fresh()->config ?? []);

        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        Sanctum::actingAs($agent, ['*']);
        $this->getJson('/api/admin/page-legal-details')->assertForbidden();
    }

    public function test_publish_keeps_pages_an_admin_already_saved_unless_told(): void
    {
        CmsPage::query()->create(['tenant_id' => null, 'slug' => 'privacy-policy', 'title' => 'Our privacy', 'body' => '<p>Edited by staff</p>', 'is_published' => true]);

        $this->artisan('cms:publish-legal')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(1, CmsPage::query()->count());

        $this->artisan('cms:publish-legal', ['--apply' => true])->assertSuccessful();
        $this->assertSame('<p>Edited by staff</p>', CmsPage::query()->where('slug', 'privacy-policy')->value('body'));

        $this->artisan('cms:publish-legal', ['--apply' => true, '--replace' => 'privacy-policy'])->assertSuccessful();
        $this->assertStringContainsString('Digital Personal Data Protection Act', CmsPage::query()->where('slug', 'privacy-policy')->value('body'));

        $this->artisan('cms:publish-legal', ['--replace' => 'no-such-page'])->assertFailed();
    }

    public function test_admin_list_offers_the_original_text_and_new_pages_reach_search_engines_once_published(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $rows = collect($this->getJson('/api/admin/pages')->json('data'))->keyBy('slug');
        $this->assertTrue($rows->has('cookie-policy') && $rows->has('grievance-redressal'));
        $this->assertStringContainsString('{{brand_line}}', $rows['cookie-policy']['starter_body']);

        $paths = fn () => collect(app(\App\Domains\Seo\Services\SeoService::class)->sitemap(null))->pluck('path');
        $this->assertNotContains('/cookie-policy', $paths());
        $this->artisan('cms:publish-legal', ['--apply' => true, '--only' => 'cookie-policy'])->assertSuccessful();
        $this->assertContains('/cookie-policy', $paths());
    }

    public function test_whatsapp_number_reads_as_a_phone_number_on_the_pages(): void
    {
        $this->assertSame('+91 98405 94820', \App\Domains\Cms\Services\LegalDetails::phoneForDisplay('919840594820'));
        $this->assertSame('+971501234567', \App\Domains\Cms\Services\LegalDetails::phoneForDisplay('+971 50 123 4567'));
        $this->assertSame('', \App\Domains\Cms\Services\LegalDetails::phoneForDisplay(''));
    }
}
