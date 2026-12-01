<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Packages seeded with Lorem Picsum links (or no cover at all) get our own
 * destination artwork served by the API; a real uploaded photo is untouched.
 */
class HolidayCoverArtTest extends TestCase
{
    use RefreshDatabase;

    private function package(array $attrs): HolidayPackage
    {
        return HolidayPackage::create(array_merge([
            'name' => 'Test package '.uniqid(), 'package_type' => 'tour', 'duration_nights' => 3, 'duration_days' => 4,
            'net_price' => 10000, 'status' => HolidayPackage::STATUS_ACTIVE,
        ], $attrs));
    }

    public function test_stock_photo_link_becomes_destination_artwork(): void
    {
        $p = $this->package(['cover_image_url' => 'https://picsum.photos/seed/goa-beach/900/500', 'category' => 'Beach']);
        $this->assertStringEndsWith('/img/destinations/goa.svg', $p->fresh()->cover_image_url);
        $this->assertFileExists(public_path('img/destinations/goa.svg'));
    }

    public function test_missing_cover_uses_the_category_artwork(): void
    {
        $p = $this->package(['cover_image_url' => null, 'category' => 'Hill Station']);
        $this->assertStringEndsWith('/img/destinations/hills.svg', $p->fresh()->cover_image_url);
        $p = $this->package(['cover_image_url' => 'https://picsum.photos/seed/unknown-place/900/500', 'category' => 'Something else']);
        $this->assertStringEndsWith('/img/destinations/beach.svg', $p->fresh()->cover_image_url);
    }

    public function test_real_photo_is_returned_as_is(): void
    {
        $url = 'https://cdn.example.com/photos/goa-beach.jpg';
        $p = $this->package(['cover_image_url' => $url, 'category' => 'Beach']);
        $this->assertSame($url, $p->fresh()->cover_image_url);
    }

    public function test_every_seeded_artwork_file_exists(): void
    {
        foreach (array_unique(array_merge(array_values(HolidayPackage::ART_BY_SEED), array_values(HolidayPackage::ART_BY_CATEGORY), ['beach'])) as $art) {
            $this->assertFileExists(public_path("img/destinations/{$art}.svg"), $art);
        }
    }
}
