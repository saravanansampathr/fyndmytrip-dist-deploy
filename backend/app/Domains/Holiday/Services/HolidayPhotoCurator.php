<?php

namespace App\Domains\Holiday\Services;

use App\Domains\Holiday\Models\HolidayPackage;

/**
 * Picks the photos a package shows so none look blurry or stretched: keeps
 * only photos big enough for the package page (at least 1200 x 600 and not a
 * thin banner strip), best first, and when fewer than MIN are left tops up
 * with high-resolution licensed destination photos (HolidayStockPhotos).
 * Every kept photo also gets its 800px card copy.
 */
class HolidayPhotoCurator
{
    /** Every package shows at least this many sharp photos (Saravanan: 5 to 6). */
    public const MIN = 6;

    public const MAX = 10;

    public const STOCK_SUPPLIER = 'commons';

    /** @var array<string, int> photo address -> packages showing it (to spread photos across packages) */
    private array $used = [];

    /** @var array<string, int> photo address -> packages opening with it */
    private array $covers = [];

    public function __construct(private HolidayImageMirror $mirror, private HolidayStockPhotos $stock) {}

    /**
     * How many packages already show each photo, so destination photos are
     * shared out rather than every package to a place opening with the
     * same one. Counts grow as packages are curated.
     *
     * @param  array<string, int>  $counts
     */
    public function useCounts(array $counts, array $covers = []): void
    {
        $this->used = $counts;
        $this->covers = $covers;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->used;
    }

    /** Big enough to fill the package page photo sharply. */
    public static function sharp(int $w, int $h): bool
    {
        $ratio = $w / max($h, 1);

        return $w >= 1200 && $h >= 600 && $ratio >= 1.2 && $ratio <= 2.4;
    }

    /**
     * @param  list<string|array{url: string, caption?: ?string}>  $photos  our own photo addresses (supplier copies or earlier picks)
     * @return array{photos: list<array{url: string, caption: ?string}>, kept: int, dropped: int, added: int}
     */
    public function curate(HolidayPackage $package, array $photos, bool $topUp = true): array
    {
        $kept = [];
        $dropped = 0;
        foreach ($photos as $p) {
            $url = is_array($p) ? $p['url'] : $p;
            if (isset($kept[$url])) {
                continue;
            }
            $size = $this->mirror->size($url);
            if (! $size || ! self::sharp(...$size)) {
                $dropped++;

                continue;
            }
            $this->mirror->ensureCardCopy($url);
            $kept[$url] = ['url' => $url, 'caption' => is_array($p) ? ($p['caption'] ?? null) : null, 'score' => $this->score(...$size)];
        }
        // Best first, keeping the supplier's order among equally good photos.
        $kept = array_values($kept);
        usort($kept, fn ($a, $b) => $b['score'] <=> $a['score']);
        $added = 0;
        if ($topUp && count($kept) < self::MIN) {
            $have = array_column($kept, 'url');
            // Use counts are kept by our own address: look a source photo up by the copy we made of it.
            $usage = fn (string $src) => $this->used[$this->mirror->existingUrl(self::STOCK_SUPPLIER, $src) ?? ''] ?? 0;
            foreach ($this->stock->forPackage($package, self::MIN + 4, $usage) as $c) {
                if (count($kept) >= self::MIN) {
                    break;
                }
                $url = $this->mirror->mirror(self::STOCK_SUPPLIER, $c['url']);
                $size = $url ? $this->mirror->size($url) : null;
                if (! $url || in_array($url, $have, true) || ! $size || ! self::sharp(...$size)) {
                    continue;
                }
                $have[] = $url;
                // Stock photos follow the package's own sharp photos.
                $kept[] = ['url' => $url, 'caption' => $c['caption'], 'score' => 0];
                $added++;
            }
        }

        // A package without a sharp photo of its own opens with the
        // destination photo the fewest other packages open with.
        if ($added > 0 && count($kept) === $added) {
            $best = 0;
            foreach ($kept as $i => $k) {
                if (($this->covers[$k['url']] ?? 0) < ($this->covers[$kept[$best]['url']] ?? 0)) {
                    $best = $i;
                }
            }
            array_unshift($kept, ...array_splice($kept, $best, 1));
        }
        if ($kept) {
            $this->covers[$kept[0]['url']] = ($this->covers[$kept[0]['url']] ?? 0) + 1;
        }
        foreach (array_slice($kept, 0, self::MAX) as $k) {
            $this->used[$k['url']] = ($this->used[$k['url']] ?? 0) + 1;
        }

        return [
            'photos' => array_map(fn ($k) => ['url' => $k['url'], 'caption' => $k['caption']], array_slice($kept, 0, self::MAX)),
            'kept' => count($kept) - $added,
            'dropped' => $dropped,
            'added' => $added,
        ];
    }

    /**
     * Re-pick the photos of a saved package from what it shows now (cover +
     * gallery, our own copies only), and save the result when $commit.
     * $refreshStock drops the destination photos picked earlier and picks
     * them again (after the picker got stricter).
     *
     * @return array{photos: list<array{url: string, caption: ?string}>, kept: int, dropped: int, added: int, changed: bool}
     */
    public function applyTo(HolidayPackage $package, bool $commit = true, bool $topUp = true, bool $refreshStock = false): array
    {
        $package->loadMissing('media');
        $current = [];
        if ($package->cover_image_url) {
            $current[] = ['url' => $package->cover_image_url, 'caption' => null];
        }
        foreach ($package->media->where('media_type', 'image') as $m) {
            $current[] = ['url' => $m->url, 'caption' => $m->caption];
        }
        // Keep each photo's credit even when the cover entry came first.
        $captions = [];
        foreach ($current as $c) {
            $captions[$c['url']] = $captions[$c['url']] ?? $c['caption'];
        }
        $ours = array_values(array_filter(array_map(fn ($c) => ['url' => $c['url'], 'caption' => $captions[$c['url']]], $current), fn ($c) => HolidayImageMirror::pathFor($c['url']) !== null));
        if ($refreshStock) {
            $stockDir = 'holiday-media/'.HolidayImageMirror::folder(self::STOCK_SUPPLIER).'/';
            $ours = array_values(array_filter($ours, fn ($c) => ! str_starts_with((string) HolidayImageMirror::pathFor($c['url']), $stockDir)));
        }
        // This package's own photos are counted again as it is curated.
        foreach (array_unique(array_column($current, 'url')) as $u) {
            if (($this->used[$u] ?? 0) > 0) {
                $this->used[$u]--;
            }
        }
        if ($package->cover_image_url && ($this->covers[$package->cover_image_url] ?? 0) > 0) {
            $this->covers[$package->cover_image_url]--;
        }
        $result = $this->curate($package, $ours, $topUp);
        $photos = $result['photos'];
        $before = [$package->cover_image_url, $package->media->where('media_type', 'image')->map(fn ($m) => [$m->url, $m->caption])->values()->all()];
        $after = [$photos[0]['url'] ?? $package->cover_image_url, array_map(fn ($p) => [$p['url'], $p['caption']], $photos)];
        // Nothing usable found: leave the package as it is rather than empty it.
        $result['changed'] = $photos !== [] && $before !== $after;
        if ($commit && $result['changed']) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($package, $photos) {
                $package->forceFill(['cover_image_url' => $photos[0]['url']])->save();
                $package->media()->where('media_type', 'image')->delete();
                foreach ($photos as $i => $p) {
                    $package->media()->create(['media_type' => 'image', 'url' => $p['url'], 'caption' => $p['caption'], 'sort_order' => $i]);
                }
            });
            $package->unsetRelation('media');
        }

        return $result;
    }

    /** Wide photos near 16:9 first, then bigger ones. */
    private function score(int $w, int $h): float
    {
        $ratio = $w / max($h, 1);

        return min($w, 2048) * min($h, 1152) / 1e6 - abs($ratio - 1.7) * 0.8;
    }
}
