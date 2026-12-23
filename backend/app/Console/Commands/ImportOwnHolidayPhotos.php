<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayImageMirror;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * FyndMyTrip's own holiday photos (Dec 22 2026), named as in "FyndMyTrip holiday photos.xlsx":
 *   <package-slug>.jpg  becomes that package's cover photo
 *   place-<place>.jpg   becomes the cover of every package in that place that has no photo
 *                       we can show (only photos that need a credit), unless the same batch
 *                       has a photo for the package itself
 * Each photo is cropped to 16:10, scaled to at most 2048 px wide, saved under
 * storage/app/public/holiday-media/own/ with its 800 px card copy, and added first to the gallery.
 *   php artisan holiday:own-photos <folder>            dry run: lists what would change
 *   php artisan holiday:own-photos <folder> --commit   saves
 */
class ImportOwnHolidayPhotos extends Command
{
    protected $signature = 'holiday:own-photos {folder} {--commit : Save the changes (otherwise a dry run)}';

    protected $description = 'Use FyndMyTrip\'s own photos as holiday package covers (by package slug or by place)';

    private const MIN_W = 1600;

    private const MIN_H = 1000;

    public function handle(HolidayImageMirror $mirror): int
    {
        $dir = rtrim((string) $this->argument('folder'), '/');
        if (! is_dir($dir)) {
            $this->error("No folder $dir");

            return self::FAILURE;
        }
        $files = collect(glob($dir.'/*.{jpg,jpeg,JPG,JPEG,png,PNG,webp}', GLOB_BRACE))->sort()->values();
        $commit = (bool) $this->option('commit');
        $slugs = HolidayPackage::query()->pluck('id', 'slug');
        $own = $files->map(fn ($f) => Str::slug(pathinfo($f, PATHINFO_FILENAME)))->filter(fn ($n) => isset($slugs[$n]))->flip();
        $done = 0;
        foreach ($files as $f) {
            $name = Str::slug(pathinfo($f, PATHINFO_FILENAME));
            $info = @getimagesize($f);
            if (! $info || $info[0] < self::MIN_W || $info[1] < self::MIN_H) {
                $this->warn("SKIP $name: ".($info ? "{$info[0]}x{$info[1]} is smaller than ".self::MIN_W.'x'.self::MIN_H : 'not an image'));

                continue;
            }
            if (isset($slugs[$name])) {
                $targets = HolidayPackage::query()->whereKey($slugs[$name])->get();
            } elseif (str_starts_with($name, 'place-')) {
                $place = substr($name, 6);
                $targets = HolidayPackage::query()->get()->filter(fn ($p) => ($p->destination_city ? Str::slug($p->destination_city) : Str::slug(self::country($p->destination_country))) === $place)
                    ->reject(fn ($p) => isset($own[$p->slug]) || $this->hasShowablePhoto($p))->values();
            } else {
                $this->warn("SKIP $name: no package with this code, and it does not start with place-");

                continue;
            }
            if ($targets->isEmpty()) {
                $this->line("$name: no package needs it");

                continue;
            }
            $url = null;
            if ($commit) {
                $path = HolidayImageMirror::DIR.'/own/'.$name.'.jpg';
                Storage::disk('public')->put($path, self::crop((string) file_get_contents($f)));
                Storage::disk('public')->delete(HolidayImageMirror::cardPath($path));
                $mirror->ensureCardCopy($path);
                $url = Storage::disk('public')->url($path);
            }
            foreach ($targets as $p) {
                $this->line(($commit ? 'SET ' : 'WOULD SET ')."#{$p->id} {$p->slug} <- $name.jpg");
                if ($commit) {
                    DB::transaction(function () use ($p, $url) {
                        DB::table('holiday_package_media')->where('holiday_package_id', $p->id)->where('url', $url)->delete();
                        DB::table('holiday_package_media')->where('holiday_package_id', $p->id)->increment('sort_order');
                        DB::table('holiday_package_media')->insert(['holiday_package_id' => $p->id, 'media_type' => 'image', 'url' => $url,
                            'caption' => null, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
                        DB::table('holiday_packages')->where('id', $p->id)->update(['cover_image_url' => $url, 'updated_at' => now()]);
                    });
                }
                $done++;
            }
        }
        $this->info(($commit ? 'Covers set: ' : 'Covers that would be set: ').$done.($commit ? '' : ' (dry run, add --commit to save)'));

        return self::SUCCESS;
    }

    /** A photo with no credit caption among the cover and the gallery. */
    private function hasShowablePhoto(HolidayPackage $p): bool
    {
        $rows = DB::table('holiday_package_media')->where('holiday_package_id', $p->id)->where('media_type', 'image')->get(['url', 'caption']);
        // the cover may be stored as a storage path and the gallery as a full URL, so compare paths
        $path = fn ($u) => ltrim((string) preg_replace('#^(https?://[^/]+)?/?(storage/)?#', '', (string) $u), '/');
        $credited = $rows->filter(fn ($m) => str_starts_with((string) $m->caption, 'Photo: '))->map(fn ($m) => $path($m->url))->all();
        $raw = DB::table('holiday_packages')->where('id', $p->id)->value('cover_image_url');

        return collect([$raw])->merge($rows->pluck('url'))->contains(fn ($u) => $u && ! in_array($path($u), $credited, true) && ! str_contains((string) $u, '/img/destinations/'));
    }

    private static function country(?string $cc): string
    {
        $cc = strtoupper((string) $cc);
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$cc, 'en') : '';

        return ['AE' => 'United Arab Emirates', 'US' => 'USA', 'GB' => 'United Kingdom', 'KR' => 'South Korea', 'HK' => 'Hong Kong'][$cc] ?? ($name ?: $cc);
    }

    /** Centre-crop to 16:10, at most 2048 px wide, JPEG. */
    private static function crop(string $body): string
    {
        $img = @imagecreatefromstring($body);
        if (! $img) {
            return $body;
        }
        $w = imagesx($img); $h = imagesy($img);
        [$cw, $ch] = $w / $h > 1.6 ? [(int) round($h * 1.6), $h] : [$w, (int) round($w / 1.6)];
        $ow = min(HolidayImageMirror::MAX_WIDTH, $cw); $oh = (int) round($ow / 1.6);
        $out = imagecreatetruecolor($ow, $oh);
        imagecopyresampled($out, $img, 0, 0, (int) (($w - $cw) / 2), (int) (($h - $ch) / 2), $ow, $oh, $cw, $ch);
        ob_start(); imageinterlace($out, true); imagejpeg($out, null, HolidayImageMirror::QUALITY);

        return (string) ob_get_clean();
    }
}
