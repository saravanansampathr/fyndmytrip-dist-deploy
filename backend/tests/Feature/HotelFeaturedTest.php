<?php

namespace Tests\Feature;

use App\Domains\Inventory\Models\HotelInventoryItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class HotelFeaturedTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function hotel(string $name, int $stars, array $extra = []): HotelInventoryItem
    {
        return HotelInventoryItem::create(array_merge([
            'tenant_id' => null,
            'title' => $name,
            'city' => 'Goa',
            'hotel_name' => $name,
            'check_in_date' => now()->addDays(10)->toDateString(),
            'check_out_date' => now()->addDays(12)->toDateString(),
            'room_type' => 'Deluxe Room',
            'star_rating' => $stars,
            'meal_plan' => 'Breakfast Included',
            'is_refundable' => true,
            'capacity' => 2,
            'net_price' => '9000.00',
        ], $extra));
    }

    public function test_featured_hotels_list_live_own_inventory_without_prices(): void
    {
        $this->createMasterTenant();
        $this->hotel('Sea Breeze', 3);
        $this->hotel('Palm Grand', 5);
        $this->hotel('Palm Grand', 5, ['check_in_date' => now()->addDays(20)->toDateString(), 'check_out_date' => now()->addDays(22)->toDateString()]);
        $this->hotel('Old Stay', 4, ['check_in_date' => now()->subDays(5)->toDateString(), 'check_out_date' => now()->subDays(3)->toDateString()]);
        $this->hotel('Closed Inn', 4, ['status' => HotelInventoryItem::STATUS_INACTIVE]);

        $res = $this->getJson('/api/hotels/featured')->assertOk();

        $top = collect($res->json('data.top'));
        $this->assertSame(['Palm Grand', 'Sea Breeze'], $top->pluck('hotel_name')->all(), 'one card per property, best rated first, no past or inactive stays');
        $this->assertCount(2, $res->json('data.newest'));
        $this->assertArrayNotHasKey('net_price', $top->first());
        $this->assertStringNotContainsString('9000', $res->getContent());
    }
}
