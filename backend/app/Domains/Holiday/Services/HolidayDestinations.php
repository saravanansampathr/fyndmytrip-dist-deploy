<?php

namespace App\Domains\Holiday\Services;

use App\Domains\Settings\Models\AppSetting;
use Illuminate\Database\Eloquent\Builder;

/**
 * The holiday "Explore by destination" tiles: well-known destinations, each
 * matched to packages by words (a state's cities, a country's code), with a
 * photo of the place itself picked by `holiday:destination-photos` (licensed,
 * credited, sharp) and kept in app_settings so pages need no lookups.
 *
 * Searching holidays for a destination name ("Kerala", "Thailand") also uses
 * these words, so the tile and the search box find the same packages.
 */
class HolidayDestinations
{
    public const SETTING = 'holiday_destination_photos';

    /**
     * key => [title, scope, words matched in package name / city / route, country codes, places whose photo stands for it]
     *
     * @return array<string, array{title: string, scope: string, words: list<string>, countries: list<string>, photo: list<string>}>
     */
    public static function all(): array
    {
        $d = fn (string $title, string $scope, array $words, array $countries, array $photo) => compact('title', 'scope', 'words', 'countries', 'photo');

        return [
            'kashmir' => $d('Kashmir', 'domestic', ['Kashmir', 'Srinagar', 'Gulmarg', 'Pahalgam', 'Sonamarg'], [], ['Dal Lake', 'Gulmarg', 'Srinagar']),
            'himachal' => $d('Himachal', 'domestic', ['Himachal', 'Manali', 'Shimla', 'Dalhousie', 'Dharamsala', 'Dharamshala', 'Narkanda', 'Kullu', 'Spiti'], [], ['Manali, Himachal Pradesh', 'Solang Valley', 'Shimla']),
            'kerala' => $d('Kerala', 'domestic', ['Kerala', 'Munnar', 'Kochi', 'Cochin', 'Alleppey', 'Alappuzha', 'Thekkady', 'Kovalam', 'Kumarakom', 'Wayanad', 'Palakkad'], [], ['Kerala backwaters', 'Munnar', 'Alappuzha']),
            'goa' => $d('Goa', 'domestic', ['Goa'], [], ['Palolem Beach', 'Goa']),
            'andaman' => $d('Andaman', 'domestic', ['Andaman', 'Port Blair', 'Havelock', 'Swaraj Dweep', 'Neil Island'], [], ['Radhanagar Beach', 'Swaraj Dweep', 'Port Blair']),
            'uttarakhand' => $d('Uttarakhand', 'domestic', ['Uttarakhand', 'Mussoorie', 'Nainital', 'Corbett', 'Rishikesh', 'Kedarnath', 'Guptkashi', 'Auli'], [], ['Nainital', 'Rishikesh', 'Mussoorie']),
            'northeast' => $d('North East', 'domestic', ['Sikkim', 'Gangtok', 'Darjeeling', 'Kalimpong', 'Shillong', 'Meghalaya', 'Cherrapunji', 'Kaziranga'], [], ['Darjeeling', 'Gangtok', 'Shillong']),
            'lakshadweep' => $d('Lakshadweep', 'domestic', ['Lakshadweep', 'Lakshdweep', 'Agatti', 'Bangaram'], [], ['Agatti Island', 'Lakshadweep']),
            'gujarat' => $d('Gujarat', 'domestic', ['Gujarat', 'Bhuj', 'Kutch', 'Jamnagar', 'Kevadia', 'Kevadiya', 'Dwarka', 'Ahmedabad'], [], ['Rann of Kutch', 'Statue of Unity']),
            'maldives' => $d('Maldives', 'international', ['Maldives'], ['MV'], ['Maldives']),
            'bali' => $d('Bali', 'international', ['Bali', 'Ubud', 'Seminyak', 'Nusa Penida'], ['ID'], ['Tanah Lot', 'Bali']),
            'thailand' => $d('Thailand', 'international', ['Thailand', 'Phuket', 'Krabi', 'Bangkok', 'Pattaya'], ['TH'], ['Phi Phi Islands', 'Phuket']),
            'dubai' => $d('Dubai', 'international', ['Dubai', 'Abu Dhabi', 'UAE'], ['AE'], ['Burj Khalifa', 'Dubai']),
            'singapore' => $d('Singapore', 'international', ['Singapore', 'Sentosa'], ['SG'], ['Marina Bay Sands', 'Singapore']),
            'vietnam' => $d('Vietnam', 'international', ['Vietnam', 'Hanoi', 'Ha Long', 'Halong', 'Phu Quoc', 'Da Nang', 'Ho Chi Minh'], ['VN'], ['Hạ Long Bay', 'Hoi An']),
            'malaysia' => $d('Malaysia', 'international', ['Malaysia', 'Kuala Lumpur', 'Langkawi', 'Penang'], ['MY'], ['Petronas Towers', 'Kuala Lumpur']),
            'egypt' => $d('Egypt', 'international', ['Egypt', 'Cairo', 'Luxor', 'Aswan'], ['EG'], ['Giza pyramid complex', 'Luxor']),
            'turkey' => $d('Turkey', 'international', ['Turkey', 'Turkiye', 'Istanbul', 'Cappadocia'], ['TR'], ['Cappadocia', 'Istanbul']),
            'mauritius' => $d('Mauritius', 'international', ['Mauritius', 'Port Louis'], ['MU'], ['Le Morne Brabant', 'Mauritius']),
            'srilanka' => $d('Sri Lanka', 'international', ['Sri Lanka', 'Colombo', 'Kandy', 'Bentota'], ['LK'], ['Sigiriya', 'Kandy']),
            'georgia' => $d('Georgia', 'international', ['Georgia', 'Tbilisi', 'Batumi'], ['GE'], ['Tbilisi']),
            'morocco' => $d('Morocco', 'international', ['Morocco', 'Marrakech', 'Casablanca', 'Chefchaouen'], ['MA'], ['Chefchaouen', 'Marrakesh']),
            'europe' => $d('Europe', 'international', ['Europe', 'Switzerland', 'Paris', 'Italy', 'Rome', 'Greece', 'Athens'], ['CH', 'FR', 'IT', 'GR', 'AT', 'ES', 'DE', 'BE'], ['Lauterbrunnen', 'Santorini']),
            'iceland' => $d('Iceland', 'international', ['Iceland', 'Reykjavik'], ['IS'], ['Skógafoss', 'Iceland']),
        ];
    }

    /** The destination a search text names ("kerala", "Thailand"), if any. */
    public static function forText(string $text): ?array
    {
        $t = mb_strtolower(trim($text));
        foreach (self::all() as $key => $d) {
            if ($t === $key || $t === mb_strtolower($d['title'])) {
                return $d + ['key' => $key];
            }
        }

        return null;
    }

    /** Limit a package query to one destination (any of its words, or its countries). */
    public static function constrain(Builder $q, array $d): Builder
    {
        return $q->where(function ($w) use ($d) {
            foreach ($d['words'] as $word) {
                $like = '%'.$word.'%';
                $w->orWhere('name', 'like', $like)->orWhere('destination_city', 'like', $like)->orWhere('route_summary', 'like', $like);
            }
            if ($d['countries']) {
                $w->orWhereIn('destination_country', $d['countries']);
            }
        });
    }

    /** @return array<string, array{url: string, card_url: ?string, caption: ?string}> */
    public static function photos(): array
    {
        $v = AppSetting::query()->where('key', self::SETTING)->value('value');

        return is_array($v) ? $v : [];
    }

    public static function savePhotos(array $photos): void
    {
        AppSetting::query()->updateOrCreate(['key' => self::SETTING], ['value' => $photos]);
    }

    /** Card-size copy address for one of our photos ("x.jpg" -> "x-w800.jpg"). */
    public static function cardUrl(string $url): string
    {
        return (string) preg_replace('/\.(jpg|png|webp)(\?.*)?$/', '-w'.HolidayImageMirror::CARD_WIDTH.'.$1', $url);
    }

    /** Destinations that have visible packages, most packages first within each scope. */
    public static function listFor(Builder $visible): array
    {
        $photos = self::photos();
        $out = [];
        foreach (self::all() as $key => $d) {
            $q = self::constrain(clone $visible, $d);
            $n = (clone $q)->count();
            if ($n === 0) {
                continue;
            }
            $photo = $photos[$key] ?? null;
            // A photo that asks for a credit (it has a caption naming the photographer) is not shown
            // on the site any more; the tile uses the cover photo of one of its own packages instead.
            if ($photo && ! empty($photo['caption'])) {
                $cover = (clone $q)->whereNotNull('cover_image_url')->where('cover_image_url', '!=', '')
                    ->whereNotExists(fn ($m) => $m->from('holiday_package_media')
                        ->whereColumn('holiday_package_media.holiday_package_id', 'holiday_packages.id')
                        ->whereColumn('holiday_package_media.url', 'holiday_packages.cover_image_url')
                        ->where('holiday_package_media.caption', 'like', 'Photo: %'))
                    ->orderBy('id')->value('cover_image_url');
                $photo = $cover ? ['url' => $cover, 'card_url' => null, 'caption' => null] : null;
            }
            $out[] = [
                'key' => $key,
                'title' => $d['title'],
                'scope' => $d['scope'],
                'packages' => $n,
                'image_url' => $photo['url'] ?? null,
                'card_image_url' => $photo['card_url'] ?? null,
                'image_credit' => $photo['caption'] ?? null,
            ];
        }
        // India first (as the tiles always were), then abroad; busiest first.
        usort($out, fn ($a, $b) => [$a['scope'] === 'international', -$a['packages']] <=> [$b['scope'] === 'international', -$b['packages']]);

        return $out;
    }
}
