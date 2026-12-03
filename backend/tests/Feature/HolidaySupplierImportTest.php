<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackagePriceChange;
use App\Domains\Holiday\Services\HolidayCatalogImporter;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Supplier holiday catalogues (Akbar Travels, Journeymeister) imported at
 * supplier price + our 10% margin, keeping the supplier price and reference.
 */
class HolidaySupplierImportTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->seed(RolePermissionSeeder::class);
    }

    protected function feed(array $over = []): array
    {
        return array_replace_recursive([
            'ref' => 'JM-1001',
            'name' => 'Kuala Lumpur Weekend',
            'price' => '42,900',
            'currency' => 'INR',
            'destination_country' => 'MY',
            'destination_city' => 'Kuala Lumpur',
            'route_summary' => 'Kochi – Kuala Lumpur – Kochi',
            'duration_nights' => 3,
            'duration_days' => 4,
            'category' => 'City break',
            'tiers' => ['adult_single' => 55000, 'child_with_bed' => ['price' => 30000, 'age_label' => '6-11 years'], 'infant' => 0],
            'inclusions' => 'Return flights | 3 nights hotel | Breakfast',
            'exclusions' => ['Visa'],
            'itinerary' => [
                ['day' => 1, 'title' => 'Arrive in Kuala Lumpur', 'description' => 'Hotel check-in, evening free.'],
                ['day' => 2, 'title' => 'City tour'],
            ],
            'images' => ['https://cdn.example.com/kl.jpg'],
            'source_url' => 'https://www.journeymeister.com/package/kl-weekend',
        ], $over);
    }

    protected function run_(array $rows, array $opts = []): array
    {
        return app(HolidayCatalogImporter::class)->import($rows, $opts + ['supplier' => 'journeymeister', 'commit' => true]);
    }

    public function test_imports_at_supplier_price_plus_ten_percent_keeping_source(): void
    {
        $report = $this->run_([$this->feed()]);
        $this->assertSame([], $report['errors']);
        $this->assertSame(1, $report['created']);

        $p = HolidayPackage::query()->where('supplier_package_ref', 'JM-1001')->with('priceTiers', 'itineraryDays', 'media')->firstOrFail();
        $this->assertSame('journeymeister', $p->supplier_code);
        $this->assertSame('42900.00', (string) $p->source_price);
        $this->assertSame('42900.00', (string) $p->net_price);
        $this->assertSame('10.00', (string) $p->markup_percent);
        $this->assertSame('47190.00', (string) $p->sell_price);
        $this->assertSame('INR', $p->source_currency);
        $this->assertSame('https://www.journeymeister.com/package/kl-weekend', $p->source_url);
        $this->assertSame(HolidayPackage::STATUS_DRAFT, $p->status, 'new imports are not on sale until checked');
        $this->assertSame('international', $p->booking_scope);

        $tiers = $p->priceTiers->keyBy('occupancy_type');
        $this->assertSame('60500.00', (string) $tiers['adult_single']->sell_price);
        $this->assertSame('33000.00', (string) $tiers['child_with_bed']->sell_price);
        $this->assertSame('6-11 years', $tiers['child_with_bed']->age_label);
        $this->assertSame('0.00', (string) $tiers['infant']->sell_price);
        $this->assertSame('47190.00', (string) $tiers['adult_sharing']->sell_price);

        $this->assertSame(['Return flights', '3 nights hotel', 'Breakfast'], $p->inclusions);
        $this->assertCount(2, $p->itineraryDays);
        // Photos are not reused unless we are licensed to use them.
        $this->assertCount(0, $p->media);
        $this->assertStringContainsString('/img/destinations/', $p->cover_image_url);
        $this->assertSame(1, HolidayPackagePriceChange::query()->where('holiday_package_id', $p->id)->count());
    }

    public function test_dry_run_writes_nothing_and_bad_row_blocks_whole_feed(): void
    {
        $report = app(HolidayCatalogImporter::class)->import([$this->feed()], ['supplier' => 'journeymeister']);
        $this->assertSame(1, $report['created']);
        $this->assertFalse($report['committed']);
        $this->assertSame(0, HolidayPackage::query()->count());

        $bad = $this->run_([$this->feed(), $this->feed(['ref' => 'JM-2', 'price' => 'abc']), $this->feed()]);
        $this->assertArrayHasKey(2, $bad['errors']);
        $this->assertArrayHasKey(3, $bad['errors'], 'duplicate ref reported');
        $this->assertSame(0, HolidayPackage::query()->count());
    }

    public function test_reimport_updates_in_place_keeps_admin_margin_and_status_and_logs_price(): void
    {
        $this->run_([$this->feed()]);
        $p = HolidayPackage::query()->firstOrFail();
        $p->update(['status' => 'active', 'markup_percent' => '15.00', 'sell_price' => HolidayPackage::priceWithMarkup('42900', '15')]);

        $same = $this->run_([$this->feed()]);
        $this->assertSame(1, $same['unchanged'] + $same['updated']);

        $r = $this->run_([$this->feed(['price' => 45000])]);
        $this->assertSame(1, $r['updated']);
        $this->assertSame(1, HolidayPackage::query()->count());
        $p->refresh();
        $this->assertSame('active', $p->status);
        $this->assertSame('15.00', (string) $p->markup_percent);
        $this->assertSame('51750.00', (string) $p->sell_price);
        $this->assertTrue(HolidayPackagePriceChange::query()->where('holiday_package_id', $p->id)->where('label', 'like', 'Supplier price updated%')->exists());

        $this->run_([$this->feed(['price' => 45000])], ['reset_markup' => true]);
        $this->assertSame('49500.00', (string) $p->fresh()->sell_price);
    }

    public function test_departures_licensed_images_pause_missing_and_reprice(): void
    {
        $date = now()->addDays(30)->toDateString();
        $this->run_([
            $this->feed(['ref' => 'AK-1', 'departures' => [['date' => $date, 'price' => 40000, 'seats' => 20]], 'images_licensed' => true]),
            $this->feed(['ref' => 'AK-2', 'name' => 'Goa Beaches', 'destination_country' => 'IN', 'status' => 'active']),
        ], ['supplier' => 'akbar']);

        $a = HolidayPackage::query()->where('supplier_package_ref', 'AK-1')->with('rates', 'media')->firstOrFail();
        $this->assertSame('departures', $a->pricing_mode);
        $this->assertCount(1, $a->rates);
        $this->assertSame('40000.00', (string) $a->rates[0]->adult_sharing_net);
        $this->assertSame('https://cdn.example.com/kl.jpg', $a->cover_image_url);
        $this->assertCount(1, $a->media);
        $price = app(\App\Domains\Holiday\Services\HolidayPricing::class)->priceFor($a, 'adult_sharing', $date);
        $this->assertSame('44000.00', $price['sell_price']);

        $goa = HolidayPackage::query()->where('supplier_package_ref', 'AK-2')->firstOrFail();
        $this->assertSame('domestic', $goa->booking_scope);

        // AK-2 dropped from the feed: paused only when asked.
        $r = $this->run_([$this->feed(['ref' => 'AK-1'])], ['supplier' => 'akbar', 'pause_missing' => true]);
        $this->assertSame(1, $r['paused']);
        $this->assertSame('paused', $goa->fresh()->status);
        // Journeymeister packages are untouched by an Akbar import.
        $this->run_([$this->feed(['ref' => 'JM-9'])]);
        $this->run_([$this->feed(['ref' => 'AK-1'])], ['supplier' => 'akbar', 'pause_missing' => true]);
        $this->assertSame(1, HolidayPackage::query()->where('supplier_code', 'journeymeister')->count());

        $rep = app(HolidayCatalogImporter::class)->reprice('akbar', '12', true);
        $this->assertSame(2, $rep['repriced']);
        $this->assertSame('48048.00', (string) $a->fresh()->sell_price);
        $this->assertSame('47190.00', (string) HolidayPackage::query()->where('supplier_package_ref', 'JM-9')->value('sell_price'));
    }

    public function test_public_api_hides_source_and_partner_markup_adds_on_top(): void
    {
        $this->run_([$this->feed(['status' => 'active'])], ['share_on_platform_site' => true]);
        $p = HolidayPackage::query()->firstOrFail();

        $res = $this->getJson("/api/packages/{$p->slug}")->assertOk();
        $json = json_encode($res->json());
        $this->assertStringNotContainsString('journeymeister.com', $json);
        $this->assertStringNotContainsString('source_price', $json);
        $this->assertStringNotContainsString('JM-1001', $json);
        $this->assertSame('47190.00', number_format((float) $res->json('data.sell_price'), 2, '.', ''));

        // An agent's own holiday markup comes on top of our price, never instead of it.
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT);
        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $agency->id, 'module' => 'holiday', 'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '5'], 'applies_to_role' => MarkupRule::ROLE_ALL,
            'booking_scope' => MarkupRule::SCOPE_BOTH, 'is_active' => true,
        ]);
        Sanctum::actingAs($agent, ['*']);
        $quote = $this->postJson("/api/packages/{$p->slug}/quote", [
            'travel_date' => now()->addDays(20)->toDateString(),
            'travelers' => [['occupancy_type' => 'adult_sharing'], ['occupancy_type' => 'adult_sharing']],
        ])->assertOk()->json('data');
        // 2 x 47,190 (supplier 42,900 + our 10%) = 94,380, + agent 5% = 99,099.
        $this->assertSame('99099.00', number_format((float) $quote['total_amount'] - (float) $quote['tcs_amount'], 2, '.', ''));
    }

    public function test_fixed_departures_search_by_dates_listing_and_booking_window(): void
    {
        $d1 = now()->addDays(10)->toDateString();
        $d2 = now()->addDays(40)->toDateString();
        $d3 = now()->addDays(75)->toDateString();
        $this->run_([
            $this->feed(['ref' => 'FD-1', 'name' => 'KL Fixed Departure', 'status' => 'active', 'booking_cutoff_days' => 15,
                'departures' => [['date' => $d1, 'price' => 40000, 'seats' => 10], ['date' => $d2, 'price' => 41000, 'seats' => 3], ['date' => $d3, 'price' => 45000]]]),
            $this->feed(['ref' => 'FD-2', 'name' => 'Any Day Bali', 'status' => 'active', 'valid_from' => now()->addDays(60)->toDateString(), 'valid_to' => now()->addDays(120)->toDateString()]),
            $this->feed(['ref' => 'FD-3', 'name' => 'Closed Sale', 'status' => 'active', 'book_until' => now()->subDay()->toDateString()]),
        ], ['share_on_platform_site' => true]);

        $names = fn ($q) => collect($this->getJson('/api/packages?'.http_build_query($q))->assertOk()->json('data'))->pluck('name')->all();
        // Booking window closed: not listed at all.
        $this->assertNotContains('Closed Sale', $names([]));
        // Dates around the 2nd departure: the fixed departure matches, Bali (travel from day 60) does not.
        $this->assertSame(['KL Fixed Departure'], $names(['travel_from' => now()->addDays(35)->toDateString(), 'travel_to' => now()->addDays(45)->toDateString()]));
        $this->assertEqualsCanonicalizing(['KL Fixed Departure', 'Any Day Bali'], $names(['travel_from' => now()->addDays(70)->toDateString(), 'travel_to' => now()->addDays(80)->toDateString()]));
        $this->assertSame(['Any Day Bali'], $names(['travel_from' => now()->addDays(90)->toDateString(), 'travel_to' => now()->addDays(100)->toDateString()]));
        $this->assertContains('KL Fixed Departure', $names(['month' => substr($d2, 0, 7)]));

        $card = collect($this->getJson('/api/packages?fixed_departure=1')->json('data'))->firstWhere('name', 'KL Fixed Departure');
        // Day-10 departure is inside the 15-day cut-off: closed, so the open ones lead.
        $this->assertSame([$d2, $d3], array_column($card['next_departures'], 'date'));
        $this->assertSame(2, $card['departure_count']);
        $this->assertSame('filling_fast', $card['next_departures'][0]['status']);
        $this->assertSame(now()->addDays(25)->toDateString(), $card['next_departures'][0]['book_by']);
        $this->assertSame('45100.00', number_format((float) $card['next_departures'][0]['price'], 2, '.', ''));
        $this->assertSame(15, $card['booking_window']['cutoff_days']);

        $p = HolidayPackage::query()->where('supplier_package_ref', 'FD-1')->firstOrFail();
        $detail = $this->getJson("/api/packages/{$p->slug}")->json('data.departures');
        $this->assertSame('closed', $detail[0]['status']);
        $this->assertFalse($detail[0]['available']);

        $q = fn ($date) => $this->postJson("/api/packages/{$p->slug}/quote", ['travel_date' => $date, 'travelers' => [['occupancy_type' => 'adult_sharing']]])->assertOk()->json('data');
        $this->assertStringContainsString('at least 15 days', $q($d1)['unavailable_reason']);
        $this->assertTrue($q($d2)['available']);
        $this->assertStringContainsString('fixed departure dates only', $q(now()->addDays(50)->toDateString())['unavailable_reason']);
        $bali = HolidayPackage::query()->where('supplier_package_ref', 'FD-2')->firstOrFail();
        $this->assertStringContainsString('travelled from', $this->postJson("/api/packages/{$bali->slug}/quote", ['travel_date' => now()->addDays(30)->toDateString(), 'travelers' => [['occupancy_type' => 'adult_sharing']]])->json('data.unavailable_reason'));
    }

    public function test_selling_price_rounds_up_to_whole_rupee(): void
    {
        $this->assertSame('74105.00', HolidayPackage::priceWithMarkup('67368', '10'));   // 74104.80
        $this->assertSame('32865.00', HolidayPackage::priceWithMarkup('29877', '10'));   // 32864.70
        $this->assertSame('11000.00', HolidayPackage::priceWithMarkup('10000', '10'));   // already whole
        $this->assertSame('101.00', HolidayPackage::priceWithMarkup('100.01', '0'));     // never below cost
    }
}
