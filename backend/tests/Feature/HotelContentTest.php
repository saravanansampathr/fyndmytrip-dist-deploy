<?php

namespace Tests\Feature;

use App\Domains\Hotels\Services\HotelContentService;
use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Hotel search sends one content block per property (photos, amenities,
 * policies, do's and don'ts) and room facts on every rate, so the website
 * can show one card per hotel and a full property page.
 */
class HotelContentTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function search(): \Illuminate\Testing\TestResponse
    {
        $master = $this->createMasterTenant();
        $supplier = Supplier::create(['code' => 'MOCKHOTEL', 'name' => 'Mock Hotel Supplier', 'supported_modules' => ['hotel'], 'adapter_class' => MockHotelSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['api_key' => 'test'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        return $this->postJson('/api/hotels/search', [
            'city' => 'Goa', 'check_in_date' => now()->addDays(10)->toDateString(),
            'check_out_date' => now()->addDays(12)->toDateString(), 'rooms' => 1, 'guests' => 2,
        ])->assertOk();
    }

    public function test_search_returns_one_property_block_per_hotel_and_room_facts_on_each_rate(): void
    {
        $res = $this->search();
        $offers = $res->json('data.offers');
        $properties = $res->json('data.properties');

        $this->assertNotEmpty($offers);
        $keys = array_unique(array_column($offers, 'property_key'));
        $this->assertEqualsCanonicalizing($keys, array_keys($properties), 'every rate points at a property block and vice versa');
        $this->assertLessThan(count($offers), count($properties), 'several rates per hotel collapse into one property');

        foreach ($offers as $o) {
            $this->assertArrayNotHasKey('hotel_content', $o, 'content is sent once per property, not on every rate');
            $this->assertArrayNotHasKey('room_content', $o);
            $this->assertNotEmpty($o['room']['name']);
            $this->assertGreaterThan(0, $o['room']['size_sqft']);
            $this->assertNotEmpty($o['room']['bed']);
            $this->assertNotEmpty($o['room']['inclusions']);
            $this->assertNotEmpty($o['room']['exclusions']);
        }

        foreach ($properties as $key => $p) {
            $this->assertSame($key, $p['key']);
            $this->assertSame(HotelContentService::key($p['name'], 'Goa'), $key);
            $this->assertNotEmpty($p['description']);
            $this->assertNotEmpty($p['locality']);
            $this->assertGreaterThanOrEqual(5, count($p['images']), 'gallery has at least five photo slots');
            $this->assertGreaterThanOrEqual(6, count($p['amenities']));
            foreach ($p['amenities'] as $a) {
                $this->assertArrayHasKey($a['code'], HotelContentService::AMENITIES);
            }
            $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $p['check_in_time']);
            $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', $p['check_out_time']);
            $this->assertNotEmpty($p['house_rules']);
            $this->assertNotEmpty($p['dos']);
            $this->assertNotEmpty($p['donts']);
            $this->assertNotEmpty($p['property_type']);
        }
    }

    public function test_hotel_with_no_supplier_content_still_gets_full_defaults(): void
    {
        $svc = app(HotelContentService::class);
        $p = $svc->property(['carrier_or_provider' => 'Plain Inn', 'star_rating' => 3, 'segments' => []], 'Pune');

        $this->assertSame('plain-inn-pune', $p['key']);
        $this->assertSame('14:00', $p['check_in_time']);
        $this->assertSame('11:00', $p['check_out_time']);
        $this->assertNotEmpty($p['amenities']);
        $this->assertNotEmpty($p['images']);
        foreach ($p['images'] as $im) {
            $this->assertNull($im['url'], 'no made-up photo URLs when the hotel has no photos');
            $this->assertNotEmpty($im['category']);
        }

        $room = $svc->room(['fare_basis' => 'Executive Suite', 'meal_plan' => 'Breakfast included', 'is_refundable' => true], 2);
        $this->assertSame('suite', $room['grade']);
        $this->assertContains('Daily breakfast for up to 2 guests', $room['inclusions']);
        $this->assertStringStartsWith('Free cancellation', $room['cancellation']);
    }
}
