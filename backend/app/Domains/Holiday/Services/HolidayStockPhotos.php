<?php

namespace App\Domains\Holiday\Services;

use App\Domains\Holiday\Models\HolidayPackage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * High-resolution destination photos for a package whose supplier photos are
 * too small to show sharply. Taken from Wikimedia Commons, only under licences
 * that allow commercial use (public domain, CC0, CC BY, CC BY-SA), and each
 * one keeps its credit line ("Photo: author, licence, via Wikimedia
 * Commons"), which the package page shows under the photo.
 *
 * For every place on the route it takes the photo that heads the place's
 * Wikipedia article (the most typical view of it), then landscape photos
 * Commons rates as "Quality images". People, animals, maps, signs and
 * close-ups are skipped by name, and only wide landscape photos are used.
 */
class HolidayStockPhotos
{
    public const MIN_WIDTH = 1600;

    private const UA = 'FyndMyTrip holiday photo picker (https://fyndmytrip.com)';

    private const SKIP = '/portrait|\bgirl|\bboy\b|\bwom[ae]n\b|\bm[ae]n\b|people|actor|actress|dancer|kathakali|selfie|bride|wedding|'
        .'bird|insect|butterfly|moth\b|beetle|spider|lizard|snake|frog|monkey|macaque|\bdog\b|\bcat\b|cattle|cow\b|@|'
        .'interior|inside|abandoned|ruined hotel|\bmap\b|locator|location|logo|flag|coat of arms|emblem|seal of|\bsign\b|signboard|plaque|'
        .'tomb|grave|coin|stamp|document|manuscript|menu|\bfood|\bdish|thali|close-?up|detail|macro|'
        .'\bcar\b|\bbus\b|train|locomotive|aircraft|airplane|airport|\bship\b|tank|weapon|police|army|protest|election|accident|'
        .'diagram|chart|graph|poster|painting|drawing|engraving|sculpture|statue|idol|deity/i';

    /**
     * Candidate photos for a package, most fitting first.
     *
     * @return list<array{url: string, caption: string, width: int, height: int}>
     */
    public function forPackage(HolidayPackage $package, int $want = 4): array
    {
        $country = $this->countryName((string) $package->destination_country);
        $out = [];
        $seen = [];
        $places = $this->places($package);
        // Lead photo of each place first, then extra views of the first places.
        foreach ([fn ($pl) => array_filter([$this->leadPhoto($pl, $country)]), fn ($pl) => $this->qualityPhotos($pl, $country)] as $round) {
            foreach ($places as $place) {
                foreach ($round($place) as $photo) {
                    if ($photo && ! isset($seen[$photo['url']])) {
                        $seen[$photo['url']] = true;
                        $out[] = $photo;
                    }
                    if (count($out) >= $want) {
                        return $out;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Places to look up, in route order: "Kuta (4N) / Jimbaran (3N)" ->
     * Kuta, Jimbaran; else the destination city; else the package name
     * without words like "tour" or "fixed departure"; else the country.
     *
     * @return list<string>
     */
    public function places(HolidayPackage $package): array
    {
        $list = [];
        foreach (preg_split('/\s*(?:\/|,|->|→|\+|\|)\s*|\s+-\s+/', (string) $package->route_summary) ?: [] as $part) {
            $list[] = trim((string) preg_replace('/\(.*?\)|\b\d+\s*[ND]\b|\bnights?\b|\bdays?\b|\bcruise\b/i', '', $part));
        }
        $list[] = (string) $package->destination_city;
        if (! array_filter($list)) {
            $name = preg_replace('/\b(fixed?|departures?|flexi|tour|tours|trip|holidays?|package|getaway|escape|break|short|experience|ultimate|amazing|classic|'
                .'magical|fantastic|pearls?|glimpses?|best|of|with|and|the|in|to|a|wonders?|delights?|exotic|splendid|enchanting|simply|special|group|honeymoon|family|days?|nights?|\d+)\b/i', ' ', (string) $package->name);
            $list[] = trim((string) preg_replace('/\s+/', ' ', (string) $name));
        }
        $list[] = $this->countryName((string) $package->destination_country);
        $clean = [];
        foreach ($list as $p) {
            $p = trim($p, " \t-–.");
            if (mb_strlen($p) >= 3 && ! in_array(mb_strtolower($p), array_map('mb_strtolower', $clean), true)) {
                $clean[] = $p;
            }
        }

        return array_slice($clean, 0, 5);
    }

    /** The free photo at the top of the place's English Wikipedia article. */
    public function leadPhoto(string $place, string $country): ?array
    {
        return $this->remember('holiday-stock:lead:'.md5($place.'|'.$country), function () use ($place, $country) {
            $r = $this->get('https://en.wikipedia.org/w/api.php', [
                'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrlimit' => 1,
                'gsrsearch' => trim("{$place} {$country}"), 'prop' => 'pageimages', 'piprop' => 'name', 'pilicense' => 'free',
            ]);
            $file = collect($r['query']['pages'] ?? [])->pluck('pageimage')->filter()->first();

            return $file ? ($this->describe(['File:'.$file])[0] ?? null) : null;
        });
    }

    /** Landscape "Quality images" on Commons that name the place. */
    public function qualityPhotos(string $place, string $country): array
    {
        return $this->remember('holiday-stock:qi:'.md5($place.'|'.$country), function () use ($place) {
            $r = $this->get('https://commons.wikimedia.org/w/api.php', [
                'action' => 'query', 'format' => 'json', 'list' => 'search', 'srnamespace' => 6, 'srlimit' => 20,
                'srsearch' => '"'.$place.'" incategory:Quality_images filetype:bitmap',
            ]);
            $titles = array_column($r['query']['search'] ?? [], 'title');

            return array_slice($this->describe($titles), 0, 3);
        });
    }

    /**
     * Licence, credit and a 2048px link for Commons files, keeping only
     * usable wide landscape photos.
     *
     * @param  list<string>  $titles
     */
    public function describe(array $titles): array
    {
        $titles = array_values(array_filter($titles, fn ($t) => ! preg_match(self::SKIP, (string) $t)));
        if (! $titles) {
            return [];
        }
        $r = $this->get('https://commons.wikimedia.org/w/api.php', [
            'action' => 'query', 'format' => 'json', 'titles' => implode('|', array_slice($titles, 0, 20)),
            'prop' => 'imageinfo', 'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => HolidayImageMirror::MAX_WIDTH,
            'iiextmetadatafilter' => 'LicenseShortName|Artist|UsageTerms',
        ]);
        $byTitle = [];
        foreach ($r['query']['pages'] ?? [] as $page) {
            $byTitle[$page['title'] ?? ''] = $page;
        }
        $out = [];
        foreach ($titles as $t) {
            $page = $byTitle[str_replace('_', ' ', $t)] ?? null;
            $i = $page['imageinfo'][0] ?? null;
            if (! $i || ! in_array($i['mime'] ?? '', ['image/jpeg', 'image/png'], true)) {
                continue;
            }
            $w = (int) ($i['width'] ?? 0);
            $h = (int) ($i['height'] ?? 0);
            $licence = trim(strip_tags((string) ($i['extmetadata']['LicenseShortName']['value'] ?? '')));
            if ($w < self::MIN_WIDTH || $h < 900 || $w / max($h, 1) < 1.25 || $w / max($h, 1) > 2.4 || ! self::licenceOk($licence)) {
                continue;
            }
            $artist = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) ($i['extmetadata']['Artist']['value'] ?? '')))));
            $artist = mb_substr($artist !== '' ? $artist : 'Unknown author', 0, 80);
            $out[] = [
                'url' => (string) ($i['thumburl'] ?? $i['url']),
                'caption' => "Photo: {$artist}, {$licence}, via Wikimedia Commons",
                'width' => $w,
                'height' => $h,
            ];
        }

        return $out;
    }

    public static function licenceOk(string $licence): bool
    {
        return (bool) preg_match('/^(public domain|pd\b|cc0|cc[ -]by(-sa)?[ -]\d(\.\d)?)/i', trim($licence))
            && ! preg_match('/\bnc\b|\bnd\b|non-?commercial|no ?deriv/i', $licence);
    }

    /** Cache a found answer for 30 days; an empty one (or a failed lookup) is asked again next time. */
    private function remember(string $key, \Closure $fn): mixed
    {
        if (Cache::has($key)) {
            return Cache::get($key);
        }
        $value = $fn();
        if ($value) {
            Cache::put($key, $value, now()->addDays(30));
        }

        return $value;
    }

    private function countryName(string $code): string
    {
        $code = strtoupper(trim($code));
        if (strlen($code) !== 2) {
            return $code;
        }
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : '';

        return $name && $name !== $code ? $name : $code;
    }

    private function get(string $url, array $query): array
    {
        try {
            $res = Http::timeout(30)->retry(2, 1500, throw: false)->withHeaders(['User-Agent' => self::UA])->get($url, $query);

            return $res->successful() ? (array) $res->json() : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
