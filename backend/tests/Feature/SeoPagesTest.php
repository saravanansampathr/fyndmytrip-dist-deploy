<?php

namespace Tests\Feature;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Cms\Models\ContentItem;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Visa\Models\VisaProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Search-engine data for the website (GET /api/seo/page, /api/seo/sitemap):
 * every database page gets its own title, description, headline, text and
 * structured data from live data, per site (main site or white-label
 * partner), and only what a guest on that site can open is listed.
 */
class SeoPagesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $acme;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.platform.site_url' => 'https://fyndmytrip.com', 'seo.allow_indexing' => true]);
        $this->master = $this->createMasterTenant();
        $this->master->update(['name' => 'FyndMyTrip (Master)', 'support_phone' => '+91 44 4000 0000', 'support_email' => 'care@fyndmytrip.com']);
        $this->acme = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
    }

    private function package(array $attrs = []): HolidayPackage
    {
        return HolidayPackage::create(array_merge([
            'slug' => 'goa-beach-escape', 'name' => 'Goa Beach Escape', 'package_type' => 'tour', 'booking_scope' => 'domestic',
            'destination_city' => 'Goa', 'destination_country' => 'IN', 'route_summary' => 'North Goa and South Goa',
            'duration_nights' => 3, 'duration_days' => 4, 'net_price' => 10000, 'sell_price' => 11000, 'currency' => 'INR',
            'category' => 'Beach', 'inclusions' => ['3 nights hotel stay', 'Daily breakfast', 'Airport transfers', 'Sightseeing'],
            'exclusions' => ['Flights'], 'status' => HolidayPackage::STATUS_ACTIVE,
        ], $attrs));
    }

    private function visa(array $attrs = []): VisaProduct
    {
        return VisaProduct::create(array_merge([
            'destination_country' => 'TH', 'destination_country_name' => 'Thailand', 'visa_type' => 'tourist',
            'processing_time_label' => '3-5 working days', 'entry_type' => 'single', 'validity_days' => 90, 'stay_days' => 30,
            'net_price' => 2500, 'markup_percent' => 10, 'sell_price' => 2750, 'currency' => 'INR',
            'documents_required' => ['Passport valid for 6 months', 'Photo on white background'], 'status' => VisaProduct::STATUS_ACTIVE,
        ], $attrs));
    }

    private function seo(string $path, ?string $host = null)
    {
        return $this->withHeaders($host ? ['X-Storefront-Host' => $host] : [])->getJson('/api/seo/page?path='.urlencode($path));
    }

    public function test_package_page_has_its_own_title_description_text_and_structured_data(): void
    {
        $p = $this->package();
        $p->itineraryDays()->create(['day_number' => 1, 'title' => 'Arrive in Goa', 'description' => 'Check in and relax at the beach.']);

        $r = $this->seo('/packages/goa-beach-escape')->assertOk();
        $page = $r->json('data.page');
        $this->assertSame(200, $page['status']);
        $this->assertSame('Goa Beach Escape (3N/4D) – Holiday Package | FyndMyTrip', $page['title']);
        $this->assertStringContainsString('3 Nights / 4 Days', $page['description']);
        $this->assertStringContainsString('From ₹11,000 per person', $page['description']);
        $this->assertLessThanOrEqual(160, mb_strlen($page['description']));
        $this->assertStringContainsString('Day 1: Arrive in Goa', $page['html']);
        $this->assertStringContainsString('/holidays/goa-tour-packages', $page['html']);
        $node = $page['jsonld'][0];
        $this->assertSame(['Product', 'TouristTrip'], $node['@type']);
        $this->assertSame('11000.00', $node['offers']['price']);
        $this->assertSame('INR', $node['offers']['priceCurrency']);
        $this->assertSame('https://fyndmytrip.com/packages/goa-beach-escape', $node['url']);
        $this->assertArrayNotHasKey('aggregateRating', $node, 'no rating without approved reviews');
        $this->assertSame(['/holidays/goa-tour-packages', 'Goa tour packages'], $page['breadcrumbs'][2]);
        $this->assertSame('FyndMyTrip', $r->json('data.site.name'));
        $this->assertSame('https://fyndmytrip.com', $r->json('data.site.origin'));
        $this->assertSame('TravelAgency', $r->json('data.organization.@type'));
        $this->assertSame('+91 44 4000 0000', $r->json('data.organization.telephone'));
    }

    public function test_unknown_draft_or_expired_package_is_not_found(): void
    {
        $this->package(['slug' => 'draft-trip', 'status' => HolidayPackage::STATUS_DRAFT]);
        $this->package(['slug' => 'closed-trip', 'book_until' => now()->subDay()->toDateString()]);
        $this->package(['slug' => 'partner-only', 'tenant_id' => $this->acme->id]);
        foreach (['/packages/no-such-trip', '/packages/draft-trip', '/packages/closed-trip', '/packages/partner-only'] as $path) {
            $this->assertSame(404, $this->seo($path)->json('data.page.status'), $path);
        }
    }

    public function test_partner_site_gets_its_own_brand_and_address(): void
    {
        $this->package();
        $r = $this->seo('/packages/goa-beach-escape', 'acmetravel.com')->assertOk();
        $this->assertSame('Acme Travel', $r->json('data.site.name'));
        $this->assertSame('https://acmetravel.com', $r->json('data.site.origin'));
        $this->assertTrue($r->json('data.site.is_partner'));
        $this->assertNull($r->json('data.site.logo'), 'a partner without a logo must not show ours');
        $this->assertStringEndsWith('| Acme Travel', $r->json('data.page.title'));
        $this->assertStringNotContainsString('FyndMyTrip', json_encode($r->json('data.page')));
    }

    public function test_signed_in_visitor_still_gets_the_site_of_the_host(): void
    {
        $agent = $this->createUserForTenant($this->acme, User::ROLE_AGENT);
        $this->package();
        $r = $this->actingAs($agent, 'sanctum')->getJson('/api/seo/page?path=/packages/goa-beach-escape')->assertOk();
        $this->assertSame('FyndMyTrip', $r->json('data.site.name'));
        $this->assertStringContainsString('₹11,000', $r->json('data.page.description'), 'always the public price');
    }

    public function test_service_switched_off_for_a_partner_hides_its_pages(): void
    {
        $this->package();
        $this->acme->update(['enabled_modules' => ['flight', 'hotel']]);
        $r = $this->seo('/packages/goa-beach-escape', 'acmetravel.com');
        $this->assertSame(404, $r->json('data.page.status'));
        $this->assertNotContains('holiday', $r->json('data.site.modules'));
        $urls = collect($this->withHeaders(['X-Storefront-Host' => 'acmetravel.com'])->getJson('/api/seo/sitemap')->json('data.urls'))->pluck('path');
        $this->assertNotContains('/packages/goa-beach-escape', $urls);
    }

    public function test_destination_pages_for_cities_and_countries(): void
    {
        $this->package();
        $this->package(['slug' => 'goa-family-fun', 'name' => 'Family Fun in Goa', 'sell_price' => 9000]);
        $this->package(['slug' => 'bangkok-pattaya', 'name' => 'Bangkok & Pattaya Delight', 'booking_scope' => 'international',
            'destination_city' => 'Bangkok', 'destination_country' => 'TH', 'sell_price' => 30000]);

        $goa = $this->seo('/holidays/goa-tour-packages')->json('data.page');
        $this->assertSame(200, $goa['status']);
        $this->assertStringStartsWith('Goa Tour Packages '.now()->year.': 2 Goa Holiday Packages from ₹9,000', $goa['title']);
        $this->assertSame(['booking_scope' => 'domestic', 'destination_city' => 'Goa'], $goa['params']);
        $this->assertStringContainsString('/packages/goa-family-fun', $goa['html']);
        $this->assertStringContainsString('/holidays/thailand-tour-packages', $goa['html'], 'links to other destinations');
        $this->assertSame('ItemList', $goa['jsonld'][0]['@type']);
        $this->assertSame(2, $goa['jsonld'][0]['numberOfItems']);

        $th = $this->seo('/holidays/thailand-tour-packages')->json('data.page');
        $this->assertSame(['booking_scope' => 'international', 'destination_country' => 'TH'], $th['params']);
        $this->assertStringContainsString('Bangkok &amp; Pattaya Delight', $th['html']);

        $this->assertSame(404, $this->seo('/holidays/atlantis-tour-packages')->json('data.page.status'));
        $hub = $this->seo('/packages')->json('data.page');
        $this->assertStringContainsString('/holidays/goa-tour-packages', $hub['html_append']);
        $this->assertSame(301, $this->seo('/holidays')->json('data.page.status'));
    }

    public function test_visa_country_page_with_faq_from_the_product(): void
    {
        $this->visa();
        $this->visa(['visa_type' => 'business', 'sell_price' => 5500, 'entry_type' => 'multiple']);
        $this->visa(['destination_country' => 'AE', 'destination_country_name' => 'United Arab Emirates', 'status' => 'draft']);

        $page = $this->seo('/visa/thailand-visa')->json('data.page');
        $this->assertSame(200, $page['status']);
        $this->assertSame('Thailand Visa: Apply Online for Tourist Visa from ₹2,750 | FyndMyTrip', $page['title']);
        $this->assertSame('United Arab Emirates Visa: Apply Online for Tourist Visa | Long Partner Name Travels', \App\Domains\Seo\Services\SeoService::fitTitle(['United Arab Emirates Visa: Apply Online for United Arab Emirates Tourist Visa', 'United Arab Emirates Visa: Apply Online for Tourist Visa'], 'Long Partner Name Travels', 90));
        $this->assertLessThanOrEqual(75, mb_strlen(\App\Domains\Seo\Services\SeoService::fitTitle([str_repeat('Kashmir valley getaway ', 6)], 'Acme Travel (White-Label demo)')));
        $this->assertSame(['q' => 'Thailand'], $page['params']);
        $this->assertStringContainsString('Passport valid for 6 months', $page['html']);
        $faq = collect($page['jsonld'])->firstWhere('@type', 'FAQPage');
        $this->assertSame('How long does a Thailand visa take?', $faq['mainEntity'][0]['name']);
        $this->assertCount(2, collect($page['jsonld'])->firstWhere('@type', 'Service')['offers']);
        $this->assertSame(404, $this->seo('/visa/united-arab-emirates-visa')->json('data.page.status'), 'draft visa has no page');
        $this->assertStringContainsString('/visa/thailand-visa', $this->seo('/visa')->json('data.page.html_append'));
    }

    public function test_policy_pages_and_admin_overrides(): void
    {
        CmsPage::create(['slug' => 'about-us', 'title' => 'About FyndMyTrip', 'body' => '<p>We are a Chennai travel company.</p>', 'meta_description' => 'Who we are and how we help travellers.', 'is_published' => true]);
        $about = $this->seo('/about-us')->json('data.page');
        $this->assertSame('About FyndMyTrip | FyndMyTrip', $about['title']);
        $this->assertSame('Who we are and how we help travellers.', $about['description']);
        $this->assertSame('AboutPage', $about['jsonld'][0]['@type']);

        $contact = $this->seo('/contact-us')->json('data.page');
        $this->assertStringContainsString('+91 44 4000 0000', $contact['description']);

        ContentItem::create(['type' => 'seo', 'tenant_id' => null, 'title' => 'x', 'data' => ['path' => '/flights', 'meta_title' => 'Cheap Flights Today', 'meta_description' => 'Our own flight text.'], 'is_active' => true, 'sort_order' => 0]);
        $r = $this->seo('/flights');
        $this->assertNull($r->json('data.page'), 'fixed page: the website has its own data');
        $this->assertSame(['title' => 'Cheap Flights Today', 'description' => 'Our own flight text.'], $r->json('data.override'));
    }

    public function test_sitemap_lists_only_what_a_guest_can_open(): void
    {
        $this->package();
        $this->package(['slug' => 'draft-trip', 'status' => HolidayPackage::STATUS_DRAFT]);
        $this->visa();
        CmsPage::create(['slug' => 'disclaimer', 'title' => 'Disclaimer', 'body' => 'x', 'is_published' => false]);
        $urls = collect($this->getJson('/api/seo/sitemap')->assertOk()->json('data.urls'))->keyBy('path');
        foreach (['/packages/goa-beach-escape', '/holidays/goa-tour-packages', '/visa/thailand-visa', '/about-us', '/contact-us', '/privacy-policy'] as $path) {
            $this->assertTrue($urls->has($path), $path);
        }
        $this->assertFalse($urls->has('/packages/draft-trip'));
        $this->assertFalse($urls->has('/disclaimer'), 'unpublished page');
        $this->assertNotEmpty($urls['/packages/goa-beach-escape']['lastmod']);
    }

    public function test_packages_with_the_same_name_get_unique_titles(): void
    {
        $this->package();
        $this->package(['slug' => 'goa-beach-escape-2']);
        $this->package(['slug' => 'goa-beach-escape-3', 'net_price' => 12000, 'sell_price' => 13200]);
        $titles = collect(['goa-beach-escape', 'goa-beach-escape-2', 'goa-beach-escape-3'])
            ->map(fn ($s) => $this->seo('/packages/'.$s)->json('data.page.title'));
        $this->assertSame('Goa Beach Escape (3N/4D) – Holiday Package | FyndMyTrip', $titles[0], 'the first keeps its plain title');
        $this->assertStringContainsString('Goa Beach Escape (3N/4D) – Option 2', $titles[1], 'same price: numbered');
        $this->assertStringContainsString('Goa Beach Escape (3N/4D) from ₹', $titles[2], 'other price: shown');
        $this->assertCount(3, $titles->unique());
    }

    public function test_demo_switch_and_bad_paths(): void
    {
        config(['seo.allow_indexing' => false]);
        $this->assertFalse($this->seo('/')->json('data.site.indexable'));
        config(['seo.allow_indexing' => true]);
        $this->acme->update(['status' => Tenant::STATUS_SUSPENDED]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertFalse($this->seo('/', 'acmetravel.com')->json('data.site.indexable'), 'suspended partner site');
        $this->assertNull($this->seo('/../../etc/passwd')->json('data.page'));
        $this->assertNull($this->seo('/packages/<script>')->json('data.page'));
    }
}
