<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayCatalogImporter;
use App\Domains\Holiday\Services\HolidayImageMirror;
use App\Domains\Holiday\Services\HolidayStockPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Packages show only sharp photos, topped up with licensed high-resolution destination photos. */
class HolidayPhotoCuratorTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function jpeg(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($i = 0; $i < $w; $i += 7) {
            imageline($im, $i, 0, $w - $i, $h - 1, imagecolorallocate($im, $i % 255, 90, 170));
        }
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    private function fakeSources(string $licence = 'CC BY-SA 4.0'): void
    {
        Http::fake([
            'supplier.example.com/big.jpg' => Http::response($this->jpeg(1800, 1000)),
            'supplier.example.com/small.jpg' => Http::response($this->jpeg(400, 300)),
            'supplier.example.com/banner.jpg' => Http::response($this->jpeg(960, 196)),
            'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['pageimage' => 'Gulmarg_meadow.jpg']]]]),
            'commons.wikimedia.org/*' => function ($req) use ($licence) {
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                if (($q['list'] ?? '') === 'search') {
                    return Http::response(['query' => ['search' => [['title' => 'File:Gulmarg snow.jpg'], ['title' => 'File:Portrait of a man in Gulmarg.jpg'], ['title' => 'File:Gulmarg valley.jpg']]]]);
                }
                $pages = [];
                foreach (explode('|', $q['titles']) as $i => $t) {
                    $pages[] = ['title' => str_replace('_', ' ', $t), 'imageinfo' => [[
                        'width' => 4000, 'height' => 2500, 'mime' => 'image/jpeg',
                        'thumburl' => 'https://upload.wikimedia.org/thumb/'.$i.'-'.md5($t).'.jpg',
                        'extmetadata' => ['LicenseShortName' => ['value' => $licence], 'Artist' => ['value' => '<a href="x">Asha Rao</a>']],
                    ]]];
                }

                return Http::response(['query' => ['pages' => $pages]]);
            },
            'upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(2048, 1280)),
        ]);
    }

    private function import(array $opts = []): HolidayPackage
    {
        app(HolidayCatalogImporter::class)->import([[
            'ref' => 'AK-9', 'name' => 'Kashmir Valley', 'price' => '40000', 'currency' => 'INR', 'destination_country' => 'IN',
            'destination_city' => 'Srinagar', 'route_summary' => 'Srinagar (2N) / Gulmarg (1N)',
            'duration_nights' => 3, 'duration_days' => 4, 'images_licensed' => true,
            'images' => ['https://supplier.example.com/small.jpg', 'https://supplier.example.com/banner.jpg', 'https://supplier.example.com/big.jpg'],
        ]], ['supplier' => 'akbar', 'mirror_images' => true, 'commit' => true, 'status' => 'active', 'share_on_platform_site' => true] + $opts);

        return HolidayPackage::query()->where('supplier_package_ref', 'AK-9')->with('media')->firstOrFail();
    }

    public function test_blurry_photos_are_dropped_and_topped_up_with_credited_sharp_ones(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        $this->fakeSources();
        $p = $this->import(['curate_photos' => true]);
        $mirror = app(HolidayImageMirror::class);

        // The one sharp supplier photo is the cover; small ones and the banner strip are gone.
        $this->assertCount(4, $p->media);
        $this->assertSame($p->cover_image_url, $p->media[0]->url);
        $this->assertNull($p->media[0]->caption);
        $this->assertSame([1800, 1000], $mirror->size($p->cover_image_url));
        foreach ($p->media as $m) {
            [$w, $h] = $mirror->size($m->url);
            $this->assertGreaterThanOrEqual(1200, $w);
            $this->assertGreaterThanOrEqual(1.2, $w / $h);
            // Card copy, 800px wide, next to each photo.
            $card = HolidayImageMirror::cardPath(HolidayImageMirror::pathFor($m->url));
            $this->assertTrue(Storage::disk('public')->exists($card));
            $this->assertSame(800, getimagesize(Storage::disk('public')->path($card))[0]);
        }
        // Destination photos carry their credit; the portrait was skipped by name.
        $stock = $p->media->slice(1)->values();
        $this->assertCount(3, $stock);
        foreach ($stock as $m) {
            $this->assertSame('Photo: Asha Rao, CC BY-SA 4.0, via Wikimedia Commons', $m->caption);
            $this->assertStringContainsString('/storage/holiday-media/'.HolidayImageMirror::folder('commons').'/', $m->url);
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'Portrait') && str_contains($r->url(), 'imageinfo'));

        // Re-import: nothing new downloaded, same photos.
        $before = $p->media->pluck('url')->all();
        $p2 = $this->import(['curate_photos' => true]);
        $this->assertSame($before, $p2->media->pluck('url')->all());

        // The API returns the credit for the page to show.
        $this->getJson('/api/packages/'.$p->slug)->assertOk()->assertJsonPath('data.media.1.caption', 'Photo: Asha Rao, CC BY-SA 4.0, via Wikimedia Commons');
    }

    public function test_command_curates_existing_packages_and_dry_run_changes_nothing(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        $this->fakeSources();
        $p = $this->import();
        $this->assertCount(3, $p->media);
        $this->artisan('holiday:photos', ['--supplier' => 'akbar'])->assertSuccessful();
        $this->assertCount(3, $p->fresh()->media);
        $this->artisan('holiday:photos', ['--supplier' => 'akbar', '--commit' => true])->assertSuccessful();
        $p = $p->fresh('media');
        $this->assertCount(4, $p->media);
        $this->assertSame([1800, 1000], app(HolidayImageMirror::class)->size($p->cover_image_url));
    }

    public function test_only_commercial_licences_are_used(): void
    {
        foreach (['CC BY-SA 4.0', 'CC BY 2.0', 'CC0', 'Public domain'] as $ok) {
            $this->assertTrue(HolidayStockPhotos::licenceOk($ok), $ok);
        }
        foreach (['CC BY-NC-SA 4.0', 'CC BY-ND 3.0', 'GFDL', 'Fair use', ''] as $bad) {
            $this->assertFalse(HolidayStockPhotos::licenceOk($bad), $bad);
        }
        Storage::fake('public');
        $this->createMasterTenant();
        $this->fakeSources('CC BY-NC 4.0');
        $p = $this->import(['curate_photos' => true]);
        // No usable stock photo: just the one sharp supplier photo.
        $this->assertCount(1, $p->media);
    }

    public function test_large_photos_are_scaled_to_2048_wide(): void
    {
        $out = HolidayImageMirror::shrink($this->jpeg(3000, 1800), 'image/jpeg');
        $this->assertSame(2048, getimagesizefromstring($out)[0]);
    }
}
