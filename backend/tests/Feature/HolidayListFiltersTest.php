<?php

namespace Tests\Feature;

use App\Domains\Holiday\Services\HolidayCatalogImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Holiday list: clean package types, theme links and every package reachable. */
class HolidayListFiltersTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function seedCatalog(): void
    {
        $this->createMasterTenant();
        $cats = ['Honeymoon · Beach, Family with Kids', 'Tour · Argentina', 'City Breaks ·', 'Activity · Costa Rica', 'honeymoon · Hill Station', 'Tour · Jordan'];
        $rows = [];
        for ($i = 0; $i < 15; $i++) {
            $rows[] = [
                'ref' => "LF-{$i}", 'name' => "Trip {$i}", 'price' => (string) (30000 + $i * 1000), 'currency' => 'INR',
                'destination_country' => 'ID', 'duration_nights' => 4, 'duration_days' => 5,
                'category' => $cats[$i % count($cats)],
            ];
        }
        app(HolidayCatalogImporter::class)->import($rows, ['supplier' => 'journeymeister', 'commit' => true, 'status' => 'active']);
    }

    public function test_package_types_are_one_clean_entry_each(): void
    {
        $this->seedCatalog();
        $types = $this->getJson('/api/packages/filters')->assertOk()->json('categories');
        $this->assertSame(['Activity', 'City Breaks', 'Honeymoon', 'Tour'], $types);
    }

    public function test_a_type_or_theme_finds_its_packages(): void
    {
        $this->seedCatalog();
        // 15 packages over 6 categories: indexes 0,6,12 and 4,10 are honeymoons.
        $this->assertSame(5, $this->getJson('/api/packages?category=Honeymoon')->json('total'));
        $this->assertSame(3, $this->getJson('/api/packages?category=Beach')->json('total'));
        $this->assertSame(5, $this->getJson('/api/packages?category=Tour')->json('total'));
    }

    public function test_every_package_can_be_listed(): void
    {
        $this->seedCatalog();
        $first = $this->getJson('/api/packages')->assertOk();
        $this->assertCount(12, $first->json('data'));
        $this->assertSame(15, $first->json('total'));
        $this->assertCount(15, $this->getJson('/api/packages?per_page=24')->json('data'));
        // A huge page size is capped.
        $this->assertSame(96, $this->getJson('/api/packages?per_page=5000')->json('per_page'));
    }
}
