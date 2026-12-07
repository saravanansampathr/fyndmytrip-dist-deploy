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
 * Each place on the route is first matched to its English Wikipedia article,
 * and only an article whose title is that place and which has map
 * coordinates counts (so "Novotel" or "Fun" never match). Photos come from
 * that article only: the photo heading it, then the other photos used in it.
 * A photo taken more than RADIUS_KM from the place (by its camera position)
 * is dropped, as are people, animals, plants, maps, flags and close-ups,
 * judged by the file name and its Commons categories.
 */
class HolidayStockPhotos
{
    public const MIN_WIDTH = 1600;

    /** How far from the place a photo may have been taken; a whole country gets more room. */
    public const RADIUS_KM = 150;

    public const COUNTRY_RADIUS_KM = 1500;

    private const UA = 'FyndMyTrip holiday photo picker (https://fyndmytrip.com)';

    private const SKIP = '/portrait|\bgirl|\bboy\b|\bwom[ae]n\b|\bm[ae]n\b|people|persons?\b|actor|actress|dancer|kathakali|selfie|bride|wedding|politician|president|minister|'
        .'bird|insect|butterfly|moth\b|beetle|spider|lizard|snake|frog|monkey|macaque|\bdog\b|\bcat\b|cattle|cow\b|iguana|reptil|odonata|dragonfl|lepidoptera|'
        .'fauna\b|animals?\b|mammal|\baves\b|fish\b|species|plants?\b|flowers?\b|flora\b|fungi|@|'
        .'interior|inside|abandoned|ruined hotel|\bmap\b|maps\b|locator|location|logo|flag|coat of arms|emblem|seal of|\bsign\b|signboard|plaque|'
        .'tomb|grave|coin|stamp|banknote|document|manuscript|menu|\bfood|\bdish|cuisine|thali|close-?up|detail|macro|'
        .'\bcar\b|\bbus\b|train|locomotive|aircraft|airplane|airport|\bship\b|tank|weapon|police|army|military|protest|election|accident|'
        .'diagram|chart|graph|poster|painting|drawing|engraving|sculpture|statue|idol|deity|'
        .'school|college|universit|faculty|campus|library|biblioteca|hospital|station\\b|stadium|rugby|football|cricket|lineout|match\\b|'
        .'parliament|ministry|embassy|office|headquarters|aeropuerto|aeroporto|helicopter|air base|\\btram\\b|terminal|m[eé]dic|sugar|industrial|factory|refinery|construction|\\bcase\\b|virgen|virgin|'
        .'^file:(thumbnail|image|photo|img|dsc|p\\d)|codice|codex|story|book|\\bp\\d+\\b|page|century|\\b1[0-9]{3}\\b|panoramio/i';

    /** Commons categories that mark a photo of a person, animal, plant or thing rather than a view. */
    private const CAT_SKIP = '/\\b(portraits?|people of|men of|women of|children|politicians|actors|musicians|selfies|weddings|'
        .'animals|fauna|mammals|birds|aves|reptiles|amphibians|insects|odonata|lepidoptera|butterflies|fish|species|'
        .'plants|flora|flowers|trees of|fungi|food|cuisine|dishes|maps|flags|coats of arms|logos|signs|'
        .'aircraft|airports|automobiles|cars|buses|trains|locomotives|ships|sculptures|statues|paintings|'
        .'schools|universities|colleges|libraries|hospitals|railway stations|metro stations|stadiums|sports|rugby|football|cricket|'
        .'books|manuscripts|historical images|old photographs|black and white photographs|\\d{2}th-century|events)\\b/i';

    /**
     * Candidate photos for a package, most fitting first.
     *
     * @return list<array{url: string, caption: string, width: int, height: int}>
     */
    public function forPackage(HolidayPackage $package, int $want = 4): array
    {
        $country = $this->countryName((string) $package->destination_country);
        $articles = [];
        // Places from the route, city and country may be regions without a map
        // position (Queensland); words taken from the package name must have one.
        $bare = clone $package;
        $bare->name = '';
        $known = array_map('mb_strtolower', $this->places($bare));
        foreach ($this->places($package) as $place) {
            $a = $this->article($place, $country, ! in_array(mb_strtolower($place), $known, true));
            if ($a && ! isset($articles[$a['title']])) {
                $articles[$a['title']] = $a;
            }
            if (count($articles) >= 4) {
                break;
            }
        }
        $out = [];
        $seen = [];
        // Lead photo of each place first, then the next best photo of each place in turn.
        $rounds = [array_map(fn ($a) => array_filter([$this->leadPhoto($a)]), $articles)];
        $more = array_map(fn ($a) => $this->articlePhotos($a), $articles);
        for ($k = 0; $k < 4; $k++) {
            $rounds[] = array_map(fn ($list) => isset($list[$k]) ? [$list[$k]] : [], $more);
        }
        foreach ($rounds as $round) {
            foreach ($round as $photos) {
                foreach ($photos as $photo) {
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
     * Place names to look up, in route order: "Kuta (4N) / Jimbaran (3N)" ->
     * Kuta, Jimbaran; then the destination city; then, when there is neither,
     * the words of the package name without words like "tour" (each word and
     * each pair of words, since only real places match an article); then the
     * country.
     *
     * @return list<string>
     */
    public function places(HolidayPackage $package): array
    {
        $list = [];
        foreach (preg_split('/\s*(?:\/|,|->|→|\+|\||&|–|—)\s*|\s+-\s+|\s+and\s+/iu', (string) $package->route_summary) ?: [] as $part) {
            $list[] = trim((string) preg_replace('/\(.*?\)|\b\d+\s*[ND]\b|\bnights?\b|\bdays?\b|\bcruise\b|\b(?:arrival|departure|arrive|depart)\b/i', '', $part));
        }
        $list[] = (string) $package->destination_city;
        $country = $this->countryName((string) $package->destination_country);
        if (! array_filter($list)) {
            $name = preg_replace('/\b(fixed?|departures?|flexi|tour|tours|trip|holidays?|package|getaway|escape|break|short|experience|ultimate|amazing|classic|fun|'
                .'magical|fantastic|pearls?|glimpses?|best|of|with|and|the|in|to|a|at|wonders?|delights?|exotic|splendid|enchanting|simply|special|group|honeymoon|family|'
                .'days?|nights?|stay|resort|hotel|novotel|hilton|marriott|hyatt|sheraton|radisson|holiday inn|ibis|accor|taj|oberoi|sightseeing|explore|discover|beautiful|'
                .'romantic|luxury|budget|deluxe|premium|super|saver|value|combo|land|only|\d+)\b/i', ' ', (string) preg_replace('/[^\p{L}\p{N}\s\'-]+/u', ' ', (string) $package->name));
            $words = array_values(array_filter(preg_split('/\s+/', trim((string) $name)) ?: [], fn ($w) => mb_strlen($w) >= 3 && mb_strtolower($w) !== mb_strtolower($country)));
            for ($i = 0; $i < count($words) - 1; $i++) {
                $list[] = $words[$i].' '.$words[$i + 1];
            }
            array_push($list, ...$words);
        }
        $list[] = $country;
        $clean = [];
        foreach ($list as $p) {
            $p = trim($p, " \t-–.");
            if (mb_strlen($p) >= 3 && ! in_array(mb_strtolower($p), array_map('mb_strtolower', $clean), true)) {
                $clean[] = $p;
            }
        }

        return array_slice($clean, 0, 8);
    }

    /**
     * The English Wikipedia article about a place: its title must be the
     * place ("Nadi", "Nadi, Fiji", "Munnar (town)"; "Hong Kong City" may
     * match "Hong Kong"). A place guessed from the package name must also
     * have map coordinates, so companies, hotels and ordinary words never
     * match; without coordinates, photos must name the place.
     *
     * @return array{title: string, lat: ?float, lon: ?float, image: ?string, radius: int}|null
     */
    public function article(string $place, string $country, bool $needCoords = true): ?array
    {
        $found = $this->findArticle($place, $country, $needCoords);
        $short = trim((string) preg_replace('/\s+(city|town|island|islands)$/i', '', $place));
        if (! $found && $short !== $place && mb_strlen($short) >= 3) {
            $found = $this->findArticle($short, $country, $needCoords);
        }

        return $found;
    }

    private function findArticle(string $place, string $country, bool $needCoords): ?array
    {
        return $this->remember('holiday-stock:article3:'.md5($place.'|'.$country.'|'.(int) $needCoords), function () use ($place, $country, $needCoords) {
            $isCountry = mb_strtolower($place) === mb_strtolower($country);
            $r = $this->get('https://en.wikipedia.org/w/api.php', [
                'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrlimit' => 5, 'redirects' => 1,
                'gsrsearch' => $isCountry ? $place : trim("{$place} {$country}"),
                'prop' => 'coordinates|pageimages', 'piprop' => 'name', 'pilicense' => 'free', 'coprimary' => 'primary',
            ]);
            $pages = array_values($r['query']['pages'] ?? []);
            usort($pages, fn ($a, $b) => ($a['index'] ?? 99) <=> ($b['index'] ?? 99));
            $want = self::norm($place);
            foreach ($pages as $p) {
                $title = (string) ($p['title'] ?? '');
                $base = self::norm((string) preg_replace('/\s*\(.*\)$|,.*$/', '', $title));
                $c = $p['coordinates'][0] ?? null;
                if ($base === $want && ($c || ! $needCoords)) {
                    return ['title' => $title, 'lat' => $c ? (float) $c['lat'] : null, 'lon' => $c ? (float) $c['lon'] : null, 'image' => $p['pageimage'] ?? null,
                        'radius' => $isCountry ? self::COUNTRY_RADIUS_KM : self::RADIUS_KM];
                }
            }

            return null;
        });
    }

    /** The free photo at the top of the place's article. */
    public function leadPhoto(array $article): ?array
    {
        if (! $article['image']) {
            return null;
        }

        return $this->remember('holiday-stock:lead4:'.md5($article['title']), fn () => $this->describe(['File:'.$article['image']], $article)[0] ?? null);
    }

    /**
     * Other photos used in the place's article. Only a photo whose name says
     * the place, or whose camera position is near it, counts (so a book
     * scan or a photo of something else in the article doesn't); photos that
     * name the place and photos Commons rates highly come first.
     */
    public function articlePhotos(array $article): array
    {
        return $this->remember('holiday-stock:art5:'.md5($article['title']), function () use ($article) {
            $r = $this->get('https://en.wikipedia.org/w/api.php', [
                'action' => 'query', 'format' => 'json', 'titles' => $article['title'], 'prop' => 'images', 'imlimit' => 60,
            ]);
            $titles = [];
            foreach ($r['query']['pages'] ?? [] as $p) {
                foreach ($p['images'] ?? [] as $im) {
                    if (preg_match('/\.jpe?g$/i', (string) $im['title'])) {
                        $titles[] = (string) $im['title'];
                    }
                }
            }

            $place = self::norm((string) preg_replace('/\s*\(.*\)$|,.*$/', '', $article['title']));
            $photos = [];
            foreach ($this->describe($titles, $article) as $i => $photo) {
                $named = $place !== '' && str_contains(' '.self::norm($photo['file']).' ', ' '.$place.' ');
                if ($named || $photo['located']) {
                    $photos[] = $photo + ['rank' => ($named ? 4 : 0) + ($photo['quality'] ? 2 : 0) + ($photo['located'] ? 1 : 0), 'i' => $i];
                }
            }
            usort($photos, fn ($a, $b) => [$b['rank'], $a['i']] <=> [$a['rank'], $b['i']]);

            return array_slice($photos, 0, 4);
        });
    }

    /**
     * Licence, credit and a 2048px link for Commons files, keeping only
     * usable wide landscape photos of the place: not taken far away, and not
     * of people, animals, plants or things (by name and Commons categories).
     *
     * @param  list<string>  $titles
     * @param  array{lat: float, lon: float, radius: int}|null  $near
     */
    public function describe(array $titles, ?array $near = null): array
    {
        $titles = array_values(array_filter($titles, fn ($t) => ! preg_match(self::SKIP, (string) $t)));
        if (! $titles) {
            return [];
        }
        $r = $this->get('https://commons.wikimedia.org/w/api.php', [
            'action' => 'query', 'format' => 'json', 'titles' => implode('|', array_slice($titles, 0, 40)),
            'prop' => 'imageinfo|coordinates', 'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => HolidayImageMirror::MAX_WIDTH,
            'iiextmetadatafilter' => 'LicenseShortName|Artist|Categories|GPSLatitude|GPSLongitude', 'colimit' => 'max',
        ]);
        $byTitle = [];
        foreach ($r['query']['pages'] ?? [] as $page) {
            $byTitle[$page['title'] ?? ''] = $page;
        }
        $norm = [];
        foreach ($r['query']['normalized'] ?? [] as $n) {
            $norm[$n['from']] = $n['to'];
        }
        $out = [];
        foreach ($titles as $t) {
            $page = $byTitle[$norm[$t] ?? str_replace('_', ' ', $t)] ?? null;
            $i = $page['imageinfo'][0] ?? null;
            if (! $i || ! in_array($i['mime'] ?? '', ['image/jpeg', 'image/png'], true)) {
                continue;
            }
            $w = (int) ($i['width'] ?? 0);
            $h = (int) ($i['height'] ?? 0);
            $meta = $i['extmetadata'] ?? [];
            $licence = trim(strip_tags((string) ($meta['LicenseShortName']['value'] ?? '')));
            if ($w < self::MIN_WIDTH || $h < 900 || $w / max($h, 1) < 1.25 || $w / max($h, 1) > 2.4 || ! self::licenceOk($licence)) {
                continue;
            }
            if (preg_match(self::CAT_SKIP, str_replace('|', ' ', (string) ($meta['Categories']['value'] ?? '')))) {
                continue;
            }
            $located = false;
            $lat = $page['coordinates'][0]['lat'] ?? ($meta['GPSLatitude']['value'] ?? null);
            $lon = $page['coordinates'][0]['lon'] ?? ($meta['GPSLongitude']['value'] ?? null);
            if ($near && isset($near['lat'], $near['lon']) && is_numeric($lat) && is_numeric($lon)) {
                if (self::km((float) $lat, (float) $lon, $near['lat'], $near['lon']) > $near['radius']) {
                    continue;
                }
                $located = true;
            }
            $artist = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) ($meta['Artist']['value'] ?? '')))));
            $artist = mb_substr($artist !== '' ? $artist : 'Unknown author', 0, 80);
            $out[] = [
                'url' => (string) ($i['thumburl'] ?? $i['url']),
                'caption' => "Photo: {$artist}, {$licence}, via Wikimedia Commons",
                'width' => $w,
                'height' => $h,
                'file' => (string) preg_replace('/^File:|\.\w+$/', '', (string) ($page['title'] ?? $t)),
                'located' => $located,
                'quality' => (bool) preg_match('/quality images|featured pictures|valued images/i', (string) ($meta['Categories']['value'] ?? '')),
            ];
        }

        return $out;
    }

    public static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = fn ($d) => $d * M_PI / 180;
        $a = sin($r($lat2 - $lat1) / 2) ** 2 + cos($r($lat1)) * cos($r($lat2)) * sin($r($lon2 - $lon1) / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $t = class_exists(\Normalizer::class) ? \Normalizer::normalize($s, \Normalizer::FORM_D) : $s;

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', (string) preg_replace('/\p{Mn}+/u', '', (string) $t)));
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
        // "Hong Kong SAR China" -> "Hong Kong", "Myanmar (Burma)" -> "Myanmar".
        $name = trim((string) preg_replace('/\s+SAR\s+China$|\s*\(.*\)$/', '', (string) $name));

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
