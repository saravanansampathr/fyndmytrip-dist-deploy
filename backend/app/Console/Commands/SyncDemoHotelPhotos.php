<?php

namespace App\Console\Commands;

use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Demo only: photos for the fictional MOCKHOTEL properties, so the demo
 * hotel pages look like real ones. Real hotel suppliers send their own
 * photos with every rate; this is never needed on the live site.
 *
 * For each property and photo slot (exterior, lobby, pool, rooms, ...) it
 * searches Wikimedia Commons, keeps only freely licensed (CC0, public
 * domain, CC BY, CC BY-SA), landscape photos at least 1600 px wide, and
 * stores a 1600 px copy plus an 800 px card copy under
 * storage/app/public/hotel-media/demo/<code>/, with the author and licence
 * in credits.json (shown under the photo). Dry run unless --commit.
 */
class SyncDemoHotelPhotos extends Command
{
    protected $signature = 'hotels:demo-photos
        {--commit : Download and save (otherwise only list what would be picked)}
        {--refresh : Replace photos that are already there}';

    protected $description = 'Demo hotels: fetch freely licensed HD photos from Wikimedia Commons';

    private const QUERIES = [
        'exterior' => ['hotel building facade', 'resort hotel exterior', 'hotel exterior night', 'heritage hotel India', 'business hotel building', 'boutique hotel facade'],
        'lobby' => ['hotel lobby interior', 'hotel reception lobby', 'hotel atrium lobby'],
        'pool' => ['hotel swimming pool', 'resort pool palm trees', 'infinity pool hotel', 'rooftop pool hotel'],
        'room-standard' => ['hotel room twin beds', 'hotel room double bed interior'],
        'room-deluxe' => ['hotel room king bed', 'deluxe hotel room', 'hotel bedroom interior'],
        'room-suite' => ['hotel suite living room', 'hotel suite bedroom', 'presidential suite hotel'],
        'restaurant' => ['hotel restaurant interior', 'hotel dining room', 'hotel buffet restaurant'],
        'bathroom' => ['hotel bathroom interior', 'hotel bathroom bathtub'],
        'gym' => ['hotel fitness room', 'hotel gym equipment'],
        'spa' => ['spa treatment room', 'hotel spa interior'],
        'garden' => ['hotel garden lawn', 'resort garden'],
    ];

    private const LICENCES = '/^(cc0|public domain|pd|cc by(-sa)? [1-4]\.0)/i';

    private const SKIP = '/\b(people|wedding|protest|crowd|portrait|selfie|man|woman|child|construction|fire|demolition|ruin|map|plan|logo|drawing|poster|haunted|museum|mus[ée]e|reservoir|historic|DPLA|written|signage|text)\b|\b1[5-9]\d\d\b/iu';

    /** Words the file title must contain for a slot (a hotel front must be a hotel, not any building). */
    private const MUST = [
        'exterior' => '/\b(hotel|resort|palace|haveli|inn|lodge)\b/i',
        'restaurant' => '/\b(hotel|resort|inn)\b/i',
        'spa' => '/\bspa\b/i',
        'gym' => '/\b(gym|fitness)\b/i',
    ];

    public function handle(): int
    {
        $commit = (bool) $this->option('commit');
        // Commons file used for each saved photo, so a partial re-run never
        // picks a photo another demo hotel already shows.
        $sourcesFile = 'hotel-media/demo/sources.json';
        $sources = $this->option('refresh') ? [] : (json_decode((string) (Storage::disk('public')->get($sourcesFile) ?? ''), true) ?: []);
        $sources = array_filter($sources, fn ($t, $path) => Storage::disk('public')->exists($path), ARRAY_FILTER_USE_BOTH);
        $used = array_fill_keys(array_values($sources), true);
        $codes = array_keys(MockHotelSupplierAdapter::CONTENT);
        foreach ($codes as $pi => $code) {
            $content = MockHotelSupplierAdapter::contentFor($code, 'Goa');
            $dir = 'hotel-media/demo/'.strtolower($code);
            $credits = $this->readCredits($dir);
            foreach ($content['images'] as $img) {
                $slot = $img['category'];
                $path = $img['path'];
                if (! $this->option('refresh') && Storage::disk('public')->exists($path)) {
                    $this->line("  {$code} {$slot}: already there");

                    continue;
                }
                $pick = $this->pick($slot, $pi, $used);
                if (! $pick) {
                    $this->warn("  {$code} {$slot}: nothing suitable found");

                    continue;
                }
                $used[$pick['title']] = true;
                $this->line("  {$code} {$slot}: {$pick['title']} ({$pick['licence']}, {$pick['width']}px)");
                if (! $commit) {
                    continue;
                }
                $bytes = $this->get($pick['url']);
                if ($bytes === null || ! $this->store($path, $bytes)) {
                    $this->warn('    download failed');

                    continue;
                }
                $sources[$path] = $pick['title'];
                $credits[basename($path)] = $pick['author'].' · '.$pick['licence'].' · Wikimedia Commons';
            }
            if ($commit) {
                Storage::disk('public')->put($dir.'/credits.json', json_encode($credits, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                Storage::disk('public')->put($sourcesFile, json_encode($sources, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            }
        }
        $this->info($commit ? 'Photos saved.' : 'Dry run: add --commit to download.');

        return self::SUCCESS;
    }

    private function pick(string $slot, int $offset, array $used): ?array
    {
        $queries = self::QUERIES[$slot] ?? ['hotel '.$slot];
        $cands = [];
        foreach ($queries as $q) {
            $res = $this->api([
                'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrnamespace' => 6,
                'gsrsearch' => $q.' filetype:bitmap', 'gsrlimit' => 30, 'prop' => 'imageinfo',
                'iiprop' => 'url|size|extmetadata|mime', 'iiurlwidth' => 1600,
            ]);
            foreach (($res['query']['pages'] ?? []) as $p) {
                $ii = $p['imageinfo'][0] ?? null;
                $title = (string) ($p['title'] ?? '');
                if (! $ii || isset($used[$title]) || preg_match(self::SKIP, $title)
                    || (isset(self::MUST[$slot]) && ! preg_match(self::MUST[$slot], $title))) {
                    continue;
                }
                $meta = $ii['extmetadata'] ?? [];
                $licence = trim(strip_tags($meta['LicenseShortName']['value'] ?? ''));
                $desc = strip_tags($meta['ImageDescription']['value'] ?? '');
                if (! preg_match(self::LICENCES, $licence) || preg_match(self::SKIP, $desc)
                    || ($ii['mime'] ?? '') !== 'image/jpeg' || ($ii['width'] ?? 0) < 1600
                    || ($ii['width'] ?? 0) < ($ii['height'] ?? 0) * 1.25) {
                    continue;
                }
                $cands[] = [
                    'title' => $title, 'url' => $ii['thumburl'] ?? $ii['url'], 'width' => $ii['width'],
                    'licence' => $licence, 'author' => trim(strip_tags($meta['Artist']['value'] ?? 'Unknown')) ?: 'Unknown',
                    'index' => $p['index'] ?? 99,
                ];
            }
            if (count($cands) > $offset + 2) {
                break;
            }
        }
        usort($cands, fn ($a, $b) => $a['index'] <=> $b['index']);

        return $cands[$offset % max(1, count($cands))] ?? null;
    }

    private function store(string $path, string $bytes): bool
    {
        $im = @imagecreatefromstring($bytes);
        if (! $im) {
            return false;
        }
        foreach ([[$path, 1600, 82], [preg_replace('/\.jpg$/', '-w800.jpg', $path), 800, 78]] as [$p, $w, $q]) {
            $scaled = imagesx($im) > $w ? imagescale($im, $w) : $im;
            ob_start();
            imagejpeg($scaled, null, $q);
            Storage::disk('public')->put($p, (string) ob_get_clean());
        }
        imagedestroy($im);

        return true;
    }

    private function readCredits(string $dir): array
    {
        $f = $dir.'/credits.json';

        return Storage::disk('public')->exists($f) ? (json_decode((string) Storage::disk('public')->get($f), true) ?: []) : [];
    }

    private function api(array $q): array
    {
        $r = $this->http()->get('https://commons.wikimedia.org/w/api.php', $q);

        return $r->ok() ? (array) $r->json() : [];
    }

    private function get(string $url): ?string
    {
        $r = $this->http()->get($url);

        return $r->ok() ? $r->body() : null;
    }

    private function http()
    {
        // Wikimedia refuses generic user agents; retry its 429s.
        return Http::withHeaders(['User-Agent' => 'FyndMyTrip catalog sync (https://fyndmytrip.com)'])
            ->timeout(60)->retry(3, 2000, throw: false);
    }
}
