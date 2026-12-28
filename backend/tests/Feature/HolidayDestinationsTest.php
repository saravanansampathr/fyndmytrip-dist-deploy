<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayDestinations;
use App\Domains\Holiday\Services\HolidayImageMirror;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * "Explore by destination": tiles list the destinations that have packages,
 * each with a sharp, credited photo of the place, and searching a
 * destination's name finds every package there.
 */
class HolidayDestinationsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function package(array $attrs): HolidayPackage
    {
        return HolidayPackage::create(array_merge([
            'name' => 'Package '.uniqid(), 'package_type' => 'tour', 'duration_nights' => 3, 'duration_days' => 4,
            'net_price' => 10000, 'sell_price' => 12000, 'status' => HolidayPackage::STATUS_ACTIVE, 'booking_scope' => 'domestic',
            'destination_country' => 'IN',
        ], $attrs));
    }

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200));
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    private function seedCatalog(): void
    {
        $this->createMasterTenant();
        $this->package(['name' => 'Misty Munnar Escape', 'destination_city' => 'Munnar', 'route_summary' => 'Munnar (2N) - Thekkady (1N)']);
        $this->package(['name' => 'Cochin Weekend', 'destination_city' => 'Kochi']);
        $this->package(['name' => 'Kashmir Paradise', 'destination_city' => 'Srinagar', 'route_summary' => 'Srinagar (3N) / Gulmarg (1N)']);
        $this->package(['name' => 'Phi Phi & Krabi', 'booking_scope' => 'international', 'destination_country' => 'TH', 'destination_city' => 'Krabi']);
        $this->package(['name' => 'Fun in Phuket', 'booking_scope' => 'international', 'destination_country' => 'TH', 'destination_city' => 'Phuket']);
        // Not shown: a draft, and a package whose sale window has closed.
        $this->package(['name' => 'Goa draft', 'destination_city' => 'Goa', 'status' => HolidayPackage::STATUS_DRAFT]);
        $this->package(['name' => 'Old Goa trip', 'destination_city' => 'Goa', 'book_until' => now()->subDay()->toDateString()]);
    }

    public function test_tiles_list_destinations_with_packages_india_first(): void
    {
        $this->seedCatalog();
        $rows = $this->getJson('/api/packages/destinations')->assertOk()->json('data');
        $this->assertSame(['kerala', 'kashmir', 'thailand'], array_column($rows, 'key'));
        $this->assertSame([2, 1, 2], array_column($rows, 'packages'));
        $this->assertSame('Kerala', $rows[0]['title']);
        $this->assertNull($rows[0]['image_url']);
        // Never the supplier's net or our cost.
        $this->assertArrayNotHasKey('net_price', $rows[0]);
    }

    public function test_searching_a_destination_name_finds_every_package_there(): void
    {
        $this->seedCatalog();
        $names = fn (string $url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Cochin Weekend', 'Misty Munnar Escape'], $names('/api/packages?q=Kerala'));
        $this->assertSame(['Fun in Phuket', 'Phi Phi & Krabi'], $names('/api/packages?q=thailand'));
        $this->assertSame(['Fun in Phuket', 'Phi Phi & Krabi'], $names('/api/packages?destination=thailand'));
        // Plain text still finds by name, and now by city and route too.
        $this->assertSame(['Misty Munnar Escape'], $names('/api/packages?q=Thekkady'));
        $this->assertSame(['Kashmir Paradise'], $names('/api/packages?q=Gulmarg'));
        $this->assertSame(['Cochin Weekend'], $names('/api/packages?q=Cochin'));
        $this->assertSame([], $names('/api/packages?destination=atlantis'));
    }

    public function test_destination_photos_are_picked_sharp_licensed_and_credited(): void
    {
        $this->seedCatalog();
        Storage::fake('public');
        Http::fake([
            'en.wikipedia.org/*' => function ($req) {
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                if (($q['prop'] ?? '') === 'images') {
                    return Http::response(['query' => ['pages' => [['title' => $q['titles'], 'images' => []]]]]);
                }
                $pages = [
                    'Dal Lake' => ['title' => 'Dal Lake', 'coordinates' => [['lat' => 34.11, 'lon' => 74.87]], 'pageimage' => 'Dal_Lake_shikara.jpg'],
                    'Kerala backwaters' => ['title' => 'Kerala backwaters', 'coordinates' => [['lat' => 9.5, 'lon' => 76.4]], 'pageimage' => 'Backwater_houseboat.jpg'],
                    // Only a small photo for Phi Phi: the next place (Phuket) is used.
                    'Phi Phi Islands' => ['title' => 'Phi Phi Islands', 'coordinates' => [['lat' => 7.74, 'lon' => 98.77]], 'pageimage' => 'Small_phiphi.jpg'],
                    'Phuket' => ['title' => 'Phuket (city)', 'coordinates' => [['lat' => 7.88, 'lon' => 98.39]], 'pageimage' => 'Phuket_bay.jpg'],
                ];
                foreach ($pages as $name => $page) {
                    if (str_starts_with((string) $q['gsrsearch'], $name)) {
                        return Http::response(['query' => ['pages' => [$page + ['index' => 1]]]]);
                    }
                }

                return Http::response([]);
            },
            'commons.wikimedia.org/*' => function ($req) {
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                if (! isset($q['titles'])) {
                    return Http::response(['query' => ['geosearch' => []]]);
                }
                $pages = [];
                foreach (explode('|', $q['titles']) as $t) {
                    $small = str_contains($t, 'Small');
                    $pages[] = ['title' => str_replace('_', ' ', $t), 'imageinfo' => [[
                        'width' => $small ? 900 : 4000, 'height' => $small ? 600 : 2400, 'mime' => 'image/jpeg',
                        'thumburl' => 'https://upload.wikimedia.org/thumb/'.md5($t).'.jpg',
                        'extmetadata' => ['LicenseShortName' => ['value' => 'CC BY-SA 4.0'], 'Artist' => ['value' => 'Ravi K'], 'Categories' => ['value' => 'Landscapes']],
                    ]]];
                }

                return Http::response(['query' => ['pages' => $pages]]);
            },
            'upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(2048, 1230)),
        ]);

        // Dry run saves nothing.
        $this->artisan('holiday:destination-photos', ['--only' => 'kashmir'])->assertSuccessful();
        $this->assertSame([], HolidayDestinations::photos());

        foreach (['kashmir', 'kerala', 'thailand'] as $key) {
            $this->artisan('holiday:destination-photos', ['--only' => $key, '--commit' => true])->assertSuccessful();
        }
        $photos = HolidayDestinations::photos();
        $this->assertSame(['kashmir', 'kerala', 'thailand'], array_keys($photos));
        $this->assertSame('Dal Lake', $photos['kashmir']['place']);
        $this->assertSame('Phuket', $photos['thailand']['place']);

        // The mirrored copies are kept for the admin, sharp and with their 800px card copy...
        foreach (['kashmir', 'kerala', 'thailand'] as $key) {
            $this->assertSame('Photo: Ravi K, CC BY-SA 4.0, via Wikimedia Commons', $photos[$key]['caption']);
            $this->assertSame([2048, 1230], app(HolidayImageMirror::class)->size($photos[$key]['url']));
            $card = HolidayImageMirror::pathFor($photos[$key]['card_url']);
            $this->assertTrue(Storage::disk('public')->exists($card));
            $this->assertSame(800, getimagesize(Storage::disk('public')->path($card))[0]);
        }
        $this->assertNotSame($photos['kashmir']['url'], $photos['kerala']['url']);

        // ...but the site shows no photo that asks for a credit: a tile uses one of its own
        // packages' cover photos instead, or none.
        $rows = collect($this->getJson('/api/packages/destinations')->assertOk()->json('data'))->keyBy('key');
        foreach (['kashmir', 'kerala', 'thailand'] as $key) {
            $this->assertNull($rows[$key]['image_credit']);
            $this->assertNotSame($photos[$key]['url'], $rows[$key]['image_url']);
        }
    }
}
