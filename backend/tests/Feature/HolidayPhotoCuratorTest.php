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

    private function fakeSources(string $licence = 'CC BY-SA 4.0', array $extra = []): void
    {
        $places = $extra + [
            'Srinagar' => ['title' => 'Srinagar', 'coordinates' => [['lat' => 34.08, 'lon' => 74.80]], 'pageimage' => 'Dal_lake.jpg'],
            'Gulmarg' => ['title' => 'Gulmarg', 'coordinates' => [['lat' => 34.05, 'lon' => 74.38]], 'pageimage' => 'Gulmarg_meadow.jpg'],
            'Nadi' => ['title' => 'Nadi, Fiji', 'coordinates' => [['lat' => -17.80, 'lon' => 177.42]], 'pageimage' => 'Nadi_bay.jpg'],
            // A hotel brand and an ordinary word have no map position: never used as places.
            'Novotel' => ['title' => 'Novotel', 'pageimage' => 'Novotel_lobby.jpg'],
            // A region from the route may have no map position.
            'Queensland' => ['title' => 'Queensland', 'pageimage' => 'Queensland_coast.jpg'],
            'Fiji' => ['title' => 'Fiji', 'coordinates' => [['lat' => -18.0, 'lon' => 178.0]], 'pageimage' => 'Fiji_flag.jpg'],
        ];
        $galleries = [
            'Gulmarg' => ['File:Gulmarg snow.jpg', 'File:Portrait of a man in Gulmarg.jpg', 'File:Gulmarg valley.jpg', 'File:Gulmarg birds.jpg', 'File:Berlaymont.jpg', 'File:Kashmir.svg', 'File:Lake view at dusk.jpg'],
            'Nadi, Fiji' => ['File:Berlaymont.jpg', 'File:Nadi temple.jpg'],
        ];
        Http::fake([
            'supplier.example.com/big.jpg' => Http::response($this->jpeg(1800, 1000)),
            'supplier.example.com/small.jpg' => Http::response($this->jpeg(400, 300)),
            'supplier.example.com/banner.jpg' => Http::response($this->jpeg(960, 196)),
            'en.wikipedia.org/*' => function ($req) use ($places, $galleries) {
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                if (($q['prop'] ?? '') === 'images') {
                    return Http::response(['query' => ['pages' => [['title' => $q['titles'], 'images' => array_map(fn ($t) => ['title' => $t], $galleries[$q['titles']] ?? [])]]]]);
                }
                $found = [];
                foreach ($places as $name => $page) {
                    if (str_starts_with($q['gsrsearch'], $name)) {
                        $found[] = $page + ['index' => 1];
                    }
                }

                return Http::response($found ? ['query' => ['pages' => $found]] : []);
            },
            'commons.wikimedia.org/*' => function ($req) use ($licence) {
                parse_str(parse_url($req->url(), PHP_URL_QUERY), $q);
                $pages = [];
                foreach (explode('|', $q['titles']) as $i => $t) {
                    $page = ['title' => str_replace('_', ' ', $t), 'imageinfo' => [[
                        'width' => 4000, 'height' => 2500, 'mime' => 'image/jpeg',
                        'thumburl' => 'https://upload.wikimedia.org/thumb/'.$i.'-'.md5($t).'.jpg',
                        'extmetadata' => ['LicenseShortName' => ['value' => $licence], 'Artist' => ['value' => '<a href="x">Asha Rao</a>'],
                            'Categories' => ['value' => str_contains($t, 'birds') ? 'Birds of Jammu and Kashmir|Quality images' : 'Landscapes of Kashmir|Quality images']],
                    ]]];
                    if (str_contains($t, 'Berlaymont')) {
                        // Taken in Brussels: far from every place here.
                        $page['coordinates'] = [['lat' => 50.84, 'lon' => 4.38]];
                    }
                    $pages[] = $page;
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
        $this->assertCount(5, $p->media);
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
        $this->assertCount(4, $stock);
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
        $this->assertCount(5, $p->media);
        $this->assertSame([1800, 1000], app(HolidayImageMirror::class)->size($p->cover_image_url));
    }

    public function test_only_photos_of_the_real_place_are_picked(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        $this->fakeSources();
        $stock = app(HolidayStockPhotos::class);

        // No route or city: real places are found in the name, hotel brands and plain words are not.
        $fiji = new HolidayPackage(['name' => 'Fun in Fiji with Novotel Nadi', 'destination_country' => 'FJ']);
        $this->assertNull($stock->article('Novotel', 'Fiji'));
        $this->assertSame('Nadi, Fiji', $stock->article('Nadi', 'Fiji')['title']);
        $urls = array_column($stock->forPackage($fiji, 6), 'url');
        $this->assertNotEmpty($urls);
        foreach ($urls as $u) {
            // Neither the Brussels photo, the lobby of the brand's article nor the flag.
            $this->assertStringNotContainsString(md5('File:Berlaymont.jpg'), $u);
            $this->assertStringNotContainsString(md5('File:Novotel_lobby.jpg'), $u);
            $this->assertStringNotContainsString(md5('File:Fiji_flag.jpg'), $u);
        }

        // A region named in the route counts without a map position; the same word in a name would not.
        $this->assertSame('Queensland', $stock->article('Queensland', 'Australia', false)['title']);
        $this->assertNull($stock->article('Queensland', 'Australia'));
        $qld = new HolidayPackage(['name' => 'Magical Queensland', 'destination_country' => 'AU', 'route_summary' => 'Queensland (5N)']);
        $this->assertCount(1, $stock->forPackage($qld, 4));

        // Kashmir: the far-away photo, the bird photo (by its category) and a photo that
        // neither names the place nor was taken near it are skipped.
        $kashmir = new HolidayPackage(['name' => 'Kashmir Valley', 'destination_country' => 'IN', 'destination_city' => 'Srinagar', 'route_summary' => 'Srinagar (2N) / Gulmarg (1N)']);
        $picked = $stock->forPackage($kashmir, 10);
        $sent = [];
        Http::assertSent(function ($r) use (&$sent) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (str_contains($r->url(), 'commons') && isset($q['titles'])) {
                foreach (explode('|', $q['titles']) as $i => $t) {
                    $sent['https://upload.wikimedia.org/thumb/'.$i.'-'.md5($t).'.jpg'] = $t;
                }
            }

            return true;
        });
        $names = array_map(fn ($p) => $sent[$p['url']] ?? '?', $picked);
        $this->assertSame(['File:Dal_lake.jpg', 'File:Gulmarg_meadow.jpg', 'File:Gulmarg snow.jpg', 'File:Gulmarg valley.jpg'], $names);
    }

    public function test_refresh_replaces_earlier_destination_photos(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        $this->fakeSources();
        $p = $this->import(['curate_photos' => true]);
        $p->media()->where('caption', 'like', '%Wikimedia%')->update(['caption' => 'Photo: Old pick, CC BY 2.0, via Wikimedia Commons']);
        $this->artisan('holiday:photos', ['--supplier' => 'akbar', '--commit' => true])->assertSuccessful();
        $this->assertSame(4, $p->fresh('media')->media->where('caption', 'Photo: Old pick, CC BY 2.0, via Wikimedia Commons')->count());
        $this->artisan('holiday:photos', ['--supplier' => 'akbar', '--commit' => true, '--refresh-stock' => true])->assertSuccessful();
        $p = $p->fresh('media');
        $this->assertCount(5, $p->media);
        $this->assertSame(0, $p->media->where('caption', 'Photo: Old pick, CC BY 2.0, via Wikimedia Commons')->count());
        $this->assertSame([1800, 1000], app(HolidayImageMirror::class)->size($p->cover_image_url));
    }

    public function test_the_country_photo_only_fills_in_when_the_route_has_too_few(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        // "India" leads with a famous temple: it must not open every Indian package.
        $this->fakeSources('CC BY-SA 4.0', ['India' => ['title' => 'India', 'coordinates' => [['lat' => 34.0, 'lon' => 74.7]], 'pageimage' => 'India_temple.jpg']]);
        $stock = app(HolidayStockPhotos::class);
        $kashmir = new HolidayPackage(['name' => 'Kashmir Valley', 'destination_country' => 'IN', 'destination_city' => 'Srinagar', 'route_summary' => 'Srinagar (2N) / Gulmarg (1N)']);
        $sent = function () {
            $map = [];
            Http::assertSent(function ($r) use (&$map) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                if (str_contains($r->url(), 'commons') && isset($q['titles'])) {
                    foreach (explode('|', $q['titles']) as $i => $t) {
                        $map['https://upload.wikimedia.org/thumb/'.$i.'-'.md5($t).'.jpg'] = $t;
                    }
                }

                return true;
            });

            return $map;
        };
        $four = $stock->forPackage($kashmir, 4);
        $names = array_map(fn ($p) => $sent()[$p['url']] ?? '?', $four);
        $this->assertNotContains('File:India_temple.jpg', $names);
        $this->assertCount(4, $four);
        // Asked for more than the places have: the country photo comes last.
        $six = $stock->forPackage($kashmir, 6);
        $names = array_map(fn ($p) => $sent()[$p['url']] ?? '?', $six);
        $this->assertSame('File:India_temple.jpg', end($names));
        $this->assertNotSame('File:India_temple.jpg', $names[0]);
    }

    public function test_packages_to_the_same_place_open_with_different_photos(): void
    {
        $pools = ['Gulmarg' => [['url' => 'a'], ['url' => 'b'], ['url' => 'c']], 'Srinagar' => [['url' => 'x'], ['url' => 'y']]];
        // Nobody uses them yet: best first, places in turn.
        $this->assertSame(['a', 'x', 'b', 'y'], array_column(HolidayStockPhotos::pick($pools, 4), 'url'));
        // 'a' and 'x' already open other packages: the next package starts with the less used ones.
        $used = ['a' => 3, 'x' => 2, 'b' => 1];
        $picked = array_column(HolidayStockPhotos::pick($pools, 4, fn ($u) => $used[$u] ?? 0), 'url');
        $this->assertSame(['c', 'y', 'b', 'x'], $picked);
        // Never the same photo twice, even when two places share it.
        $this->assertSame(['a', 'b'], array_column(HolidayStockPhotos::pick(['P' => [['url' => 'a']], 'Q' => [['url' => 'a'], ['url' => 'b']]], 5), 'url'));
    }

    public function test_the_command_spreads_destination_photos_across_packages(): void
    {
        $this->createMasterTenant();
        Storage::fake('public');
        $this->fakeSources();
        $rows = [];
        foreach (['AK-21', 'AK-22', 'AK-23'] as $ref) {
            $rows[] = ['ref' => $ref, 'name' => 'Kashmir '.$ref, 'price' => '30000', 'currency' => 'INR', 'destination_country' => 'IN',
                'destination_city' => 'Srinagar', 'route_summary' => 'Srinagar (2N) / Gulmarg (1N)', 'duration_nights' => 3, 'duration_days' => 4];
        }
        app(HolidayCatalogImporter::class)->import($rows, ['supplier' => 'akbar', 'commit' => true, 'status' => 'active', 'share_on_platform_site' => true]);
        $this->artisan('holiday:photos', ['--supplier' => 'akbar', '--commit' => true])->assertSuccessful();
        $covers = HolidayPackage::query()->whereIn('supplier_package_ref', ['AK-21', 'AK-22', 'AK-23'])->orderBy('id')->pluck('cover_image_url')->all();
        $this->assertCount(3, array_filter($covers));
        // Four photos of the two places between three packages: no two open with the same one.
        $this->assertCount(3, array_unique($covers));
        foreach (HolidayPackage::query()->whereIn('supplier_package_ref', ['AK-21', 'AK-22', 'AK-23'])->with('media')->get() as $p) {
            $this->assertCount(4, $p->media);
        }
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
