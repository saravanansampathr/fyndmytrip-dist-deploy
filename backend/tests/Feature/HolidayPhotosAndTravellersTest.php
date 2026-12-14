<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayCatalogImporter;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Supplier photos copied to our own storage; full traveller details on holiday bookings. */
class HolidayPhotosAndTravellersTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function jpeg(): string
    {
        $im = imagecreatetruecolor(400, 300);
        imagefilledrectangle($im, 0, 0, 399, 299, imagecolorallocate($im, 30, 120, 200));
        for ($i = 0; $i < 400; $i += 3) {
            imageline($im, $i, 0, 399 - $i, 299, imagecolorallocate($im, $i % 255, 80, 160));
        }
        ob_start();
        imagejpeg($im, null, 95);

        return (string) ob_get_clean();
    }

    public function test_imported_photos_are_copied_to_our_storage_and_bad_ones_skipped(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        Http::fake([
            'supplier.example.com/good.jpg' => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
            // Some supplier storage sends photos as a generic download.
            'supplier.example.com/octet.jpg' => Http::response($this->jpeg(), 200, ['Content-Type' => 'application/octet-stream']),
            'supplier.example.com/page.jpg' => Http::response('<html>not an image</html>', 200, ['Content-Type' => 'text/html']),
            'supplier.example.com/gone.jpg' => Http::response('', 404),
        ]);
        $row = [
            'ref' => 'JM-7', 'name' => 'Bali Escape', 'price' => '50000', 'currency' => 'INR', 'destination_country' => 'ID',
            'duration_nights' => 4, 'duration_days' => 5, 'images_licensed' => true,
            'images' => ['https://supplier.example.com/good.jpg', 'https://supplier.example.com/octet.jpg', 'https://supplier.example.com/page.jpg', 'https://supplier.example.com/gone.jpg'],
        ];
        $importer = app(HolidayCatalogImporter::class);
        // A dry run downloads nothing.
        $importer->import([$row], ['supplier' => 'journeymeister', 'mirror_images' => true]);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $importer->import([$row], ['supplier' => 'journeymeister', 'mirror_images' => true, 'commit' => true]);
        $p = HolidayPackage::query()->where('supplier_package_ref', 'JM-7')->with('media')->firstOrFail();
        $this->assertCount(2, $p->media);
        $this->assertStringNotContainsString('supplier.example.com', $p->cover_image_url);
        // Our address doesn't name the supplier.
        $folder = \App\Domains\Holiday\Services\HolidayImageMirror::folder('journeymeister');
        $this->assertStringContainsString("/storage/holiday-media/{$folder}/", $p->cover_image_url);
        $this->assertStringNotContainsString('journeymeister', $p->cover_image_url);
        // Each photo plus its 800px card copy.
        $this->assertCount(4, Storage::disk('public')->allFiles("holiday-media/{$folder}"));
        $this->assertCount(2, preg_grep('/-w800\./', Storage::disk('public')->allFiles("holiday-media/{$folder}")));

        // Re-import: same file reused, nothing downloaded again, nothing changes.
        Http::fake(fn () => throw new \RuntimeException('should not download again'));
        $r = $importer->import([$row], ['supplier' => 'journeymeister', 'mirror_images' => true, 'commit' => true]);
        $this->assertSame(1, $r['unchanged']);
        $this->assertSame($p->cover_image_url, $p->fresh()->cover_image_url);
    }

    public function test_derived_child_and_infant_prices_are_whole_rupees(): void
    {
        $this->createMasterTenant();
        app(HolidayCatalogImporter::class)->import([[
            'ref' => 'AK-5', 'name' => 'Simply Dubai', 'price' => '29877', 'currency' => 'INR', 'destination_country' => 'AE',
            'duration_nights' => 4, 'duration_days' => 5,
        ]], ['supplier' => 'akbar', 'commit' => true]);
        $p = HolidayPackage::query()->where('supplier_package_ref', 'AK-5')->firstOrFail();
        $this->assertSame('32865.00', (string) $p->sell_price);
        $this->assertSame('24649.00', $p->priceForOccupancy('child_with_bed')['sell_price']);   // 24648.75 up
        $this->assertSame('16433.00', $p->priceForOccupancy('child_without_bed')['sell_price']); // 16432.50 up
        $this->assertSame('3287.00', $p->priceForOccupancy('infant')['sell_price']);            // 3286.50 up
    }

    public function test_booking_keeps_title_names_gender_and_phone_with_country_code(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(HolidaySamplePackageSeeder::class);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
        $date = now()->addDays(40)->toDateString();

        $res = $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => $date,
            'contact_phone' => '+971501234567',
            'travelers' => [
                ['name' => 'Mrs Asha Rao', 'title' => 'Mrs', 'first_name' => 'Asha', 'last_name' => 'Rao', 'gender' => 'female', 'occupancy_type' => 'adult_sharing'],
                ['name' => 'Master Dev Rao', 'title' => 'Master', 'first_name' => 'Dev', 'last_name' => 'Rao', 'gender' => 'male', 'occupancy_type' => 'child_with_bed', 'dob' => now()->subYears(7)->toDateString()],
            ],
        ])->assertCreated();
        $t = $res->json('data.metadata.travelers');
        $this->assertSame(['Mrs', 'Asha', 'Rao', 'female'], [$t[0]['title'], $t[0]['first_name'], $t[0]['last_name'], $t[0]['gender']]);
        $this->assertSame('Master', $t[1]['title']);
        $this->assertSame('+971501234567', $res->json('data.contact_phone'));

        $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => $date,
            'travelers' => [['name' => 'X Y', 'title' => 'Sir', 'gender' => 'robot', 'occupancy_type' => 'adult_sharing']],
        ])->assertStatus(422)->assertJsonValidationErrors(['travelers.0.title', 'travelers.0.gender']);
    }

    public function test_big_photos_are_scaled_down_for_the_web(): void
    {
        $img = imagecreatetruecolor(2400, 1600);
        mt_srand(7);
        for ($i = 0; $i < 60000; $i++) {
            imagesetpixel($img, mt_rand(0, 2399), mt_rand(0, 1599), mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($img, null, 98);
        $big = (string) ob_get_clean();
        $this->assertGreaterThan(300 * 1024, strlen($big));

        $small = \App\Domains\Holiday\Services\HolidayImageMirror::shrink($big, 'image/jpeg');
        $this->assertLessThan(strlen($big), strlen($small));
        $this->assertSame(\App\Domains\Holiday\Services\HolidayImageMirror::MAX_WIDTH, getimagesizefromstring($small)[0]);
        $this->assertSame('tiny', \App\Domains\Holiday\Services\HolidayImageMirror::shrink('tiny', 'image/jpeg'));
    }
}
