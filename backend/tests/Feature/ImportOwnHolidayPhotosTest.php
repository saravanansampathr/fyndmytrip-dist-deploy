<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportOwnHolidayPhotosTest extends TestCase
{
    use RefreshDatabase;

    private function pkg(string $slug, string $city, ?string $caption): HolidayPackage
    {
        $wiki = "https://cdn.example.com/wiki/$slug.jpg";
        $p = HolidayPackage::create(['name' => $slug, 'slug' => $slug, 'package_type' => 'tour', 'duration_nights' => 3, 'duration_days' => 4,
            'net_price' => 10000, 'status' => HolidayPackage::STATUS_ACTIVE, 'cover_image_url' => $wiki, 'destination_city' => $city]);
        DB::table('holiday_package_media')->insert(['holiday_package_id' => $p->id, 'media_type' => 'image', 'url' => $wiki, 'caption' => $caption, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $p;
    }

    public function test_package_and_place_photos_become_covers(): void
    {
        Storage::fake('public');
        $a = $this->pkg('magical-maldives', 'Maldives', 'Photo: X, CC BY 4.0, via Wikimedia Commons');
        $b = $this->pkg('sunny-maldives', 'Maldives', 'Photo: Y, CC BY 4.0, via Wikimedia Commons');
        $c = $this->pkg('own-maldives', 'Maldives', null);
        $dir = sys_get_temp_dir().'/own-photos-'.uniqid(); mkdir($dir);
        foreach (['magical-maldives', 'place-maldives', 'tiny'] as $n) {
            $img = imagecreatetruecolor($n === 'tiny' ? 400 : 2400, $n === 'tiny' ? 300 : 1500);
            imagejpeg($img, "$dir/$n.jpg");
        }

        $this->artisan('holiday:own-photos', ['folder' => $dir])->assertSuccessful();
        $this->assertStringContainsString('/wiki/', DB::table('holiday_packages')->where('id', $a->id)->value('cover_image_url'), 'dry run changes nothing');

        $this->artisan('holiday:own-photos', ['folder' => $dir, '--commit' => true])->assertSuccessful();
        $cover = fn ($p) => DB::table('holiday_packages')->where('id', $p->id)->value('cover_image_url');
        $this->assertStringEndsWith('/holiday-media/own/magical-maldives.jpg', $cover($a));
        $this->assertStringEndsWith('/holiday-media/own/place-maldives.jpg', $cover($b));
        $this->assertStringContainsString('/wiki/', $cover($c), 'a package with its own photo keeps it');
        Storage::disk('public')->assertExists('holiday-media/own/place-maldives-w800.jpg');
        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get('holiday-media/own/place-maldives.jpg'));
        $this->assertSame([2048, 1280], [$w, $h]);
        $photos = collect($this->getJson('/api/packages?per_page=10')->json('data'))->pluck('card_photo', 'slug');
        $this->assertStringEndsWith('place-maldives.jpg', $photos['sunny-maldives']);
    }
}
