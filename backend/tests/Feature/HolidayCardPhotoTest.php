<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Package cards show no photo that needs a credit, the same rule as the package page:
 * card_photo is the cover or the first gallery photo without a "Photo: ..." credit, or null.
 */
class HolidayCardPhotoTest extends TestCase
{
    use RefreshDatabase;

    private function package(string $name, string $cover, array $media): HolidayPackage
    {
        $p = HolidayPackage::create([
            'name' => $name, 'package_type' => 'tour', 'duration_nights' => 3, 'duration_days' => 4,
            'net_price' => 10000, 'status' => HolidayPackage::STATUS_ACTIVE, 'cover_image_url' => $cover,
        ]);
        foreach ($media as $i => [$url, $caption]) {
            DB::table('holiday_package_media')->insert(['holiday_package_id' => $p->id, 'media_type' => 'image', 'url' => $url,
                'caption' => $caption, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $p;
    }

    public function test_card_photo_skips_photos_that_need_a_credit(): void
    {
        $own = 'https://cdn.example.com/own/a.jpg';
        $wiki = 'https://cdn.example.com/wiki/b.jpg';
        $this->package('Own cover', $own, [[$own, null]]);
        $this->package('Credited cover, free gallery', $wiki, [[$wiki, 'Photo: Someone, CC BY 4.0, via Wikimedia Commons'], ['https://cdn.example.com/own/c.jpg', null]]);
        $this->package('Only credited', $wiki, [[$wiki, 'Photo: Someone, CC BY 4.0, via Wikimedia Commons']]);

        $rows = collect($this->getJson('/api/packages?per_page=10')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame($own, $rows['Own cover']['card_photo']);
        $this->assertSame('https://cdn.example.com/own/c.jpg', $rows['Credited cover, free gallery']['card_photo']);
        $this->assertNull($rows['Only credited']['card_photo']);
    }

    public function test_default_order_lists_packages_with_a_showable_cover_first(): void
    {
        $wiki = 'https://cdn.example.com/wiki/d.jpg';
        $this->package('Own photo, older', 'https://cdn.example.com/own/e.jpg', []);
        $this->travel(1)->minutes();
        $this->package('Credited, newer', $wiki, [[$wiki, 'Photo: Someone, CC BY 4.0, via Wikimedia Commons']]);

        $names = collect($this->getJson('/api/packages?per_page=10')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Own photo, older', 'Credited, newer'], $names);
    }
}
