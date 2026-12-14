<?php

namespace App\Domains\Hotels\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Everything a hotel page shows besides the rate itself: photos, property
 * type, locality and address, description, amenities, check-in/out times,
 * house rules, do's and don'ts (property level), and size, bed, view,
 * room amenities, inclusions/exclusions and the cancellation text (room
 * level).
 *
 * A supplier that sends its own content (SearchResultItem::hotelContent /
 * roomContent) wins field by field; anything it leaves out is filled from
 * defaults that depend on the star rating, room type and meal plan, so a
 * hotel from our own inventory (which only has a name, stars, room type and
 * meal plan) still gets a complete page. Nothing here invents guest ratings
 * or reviews: those only come from verified reviews (ReviewController).
 */
class HotelContentService
{
    /** code => [label, group] */
    public const AMENITIES = [
        'wifi' => ['Free Wi-Fi', 'Popular'],
        'ac' => ['Air conditioning', 'Popular'],
        'pool' => ['Swimming pool', 'Popular'],
        'parking' => ['Free parking', 'Popular'],
        'restaurant' => ['Restaurant', 'Food & drink'],
        'bar' => ['Bar / lounge', 'Food & drink'],
        'room_service' => ['24-hour room service', 'Food & drink'],
        'breakfast' => ['Breakfast available', 'Food & drink'],
        'cafe' => ['Coffee shop', 'Food & drink'],
        'spa' => ['Spa', 'Wellness'],
        'gym' => ['Fitness centre', 'Wellness'],
        'yoga' => ['Yoga deck', 'Wellness'],
        'front_desk' => ['24-hour front desk', 'Services'],
        'housekeeping' => ['Daily housekeeping', 'Services'],
        'laundry' => ['Laundry service', 'Services'],
        'concierge' => ['Concierge', 'Services'],
        'luggage' => ['Luggage storage', 'Services'],
        'elevator' => ['Lift', 'Services'],
        'power_backup' => ['Power backup', 'Services'],
        'doctor' => ['Doctor on call', 'Services'],
        'airport_transfer' => ['Airport transfer (paid)', 'Transport'],
        'valet' => ['Valet parking', 'Transport'],
        'ev_charging' => ['EV charging', 'Transport'],
        'business_centre' => ['Business centre', 'Business'],
        'meeting_rooms' => ['Meeting rooms', 'Business'],
        'banquet' => ['Banquet hall', 'Business'],
        'kids_club' => ['Kids club', 'Family'],
        'kids_pool' => ['Kids pool', 'Family'],
        'garden' => ['Garden', 'Outdoors'],
        'beach_access' => ['Beach access', 'Outdoors'],
        'cctv' => ['CCTV in common areas', 'Safety'],
        'fire_safety' => ['Fire extinguishers & alarms', 'Safety'],
        'security' => ['24-hour security', 'Safety'],
        'wheelchair' => ['Wheelchair accessible', 'Accessibility'],
    ];

    /** Defaults by star rating (each level adds to the one below). */
    private const AMENITIES_BY_STARS = [
        1 => ['wifi', 'front_desk', 'housekeeping', 'cctv', 'fire_safety', 'power_backup'],
        2 => ['ac', 'parking', 'luggage'],
        3 => ['restaurant', 'room_service', 'elevator', 'laundry', 'doctor', 'breakfast'],
        4 => ['pool', 'gym', 'bar', 'airport_transfer', 'meeting_rooms', 'security', 'wheelchair'],
        5 => ['spa', 'concierge', 'valet', 'cafe', 'banquet', 'kids_club', 'business_centre'],
    ];

    /** Room amenities: base for every room, extra by room grade. */
    private const ROOM_AMENITIES = [
        'base' => ['Air conditioning', 'Free Wi-Fi', 'LED TV', 'Attached bathroom', 'Toiletries', 'Towels & linen', 'Wardrobe'],
        'deluxe' => ['Tea / coffee maker', 'Mini fridge', 'Work desk', 'In-room safe'],
        'suite' => ['Separate living area', 'Bathtub', 'Minibar', 'Bathrobe & slippers', 'Sofa'],
    ];

    public static function key(string $name, string $city): string
    {
        return Str::slug($name.'-'.$city);
    }

    /**
     * Property content for an offer: the supplier's hotel_content layered
     * over defaults. $offer is the search offer array (carrier_or_provider =
     * property name, star_rating, segments[0] check-in/out times).
     */
    public function property(array $offer, string $city): array
    {
        $name = (string) ($offer['carrier_or_provider'] ?? 'Hotel');
        $stars = max(0, min(5, (int) ($offer['star_rating'] ?? 0)));
        $given = is_array($offer['hotel_content'] ?? null) ? $offer['hotel_content'] : [];
        $seg = $offer['segments'][0] ?? [];
        $in = $this->time($seg['departure_at'] ?? null) ?? '14:00';
        $out = $this->time($seg['arrival_at'] ?? null) ?? '11:00';

        $type = $given['property_type'] ?? ($stars >= 5 ? 'Luxury hotel' : ($stars === 4 ? 'Hotel' : ($stars === 3 ? 'Hotel' : 'Budget hotel')));
        $amenityCodes = $given['amenities'] ?? $this->defaultAmenities($stars);
        $locality = $given['locality'] ?? null;

        $content = [
            'key' => self::key($name, $city),
            'name' => $name,
            'city' => $city,
            'star_rating' => $stars ?: null,
            'property_type' => $type,
            'locality' => $locality,
            'address' => $given['address'] ?? trim(($locality ? $locality.', ' : '').$city),
            'latitude' => $given['latitude'] ?? null,
            'longitude' => $given['longitude'] ?? null,
            'description' => $given['description'] ?? $this->defaultDescription($name, $city, $stars, $type),
            'highlights' => array_values($given['highlights'] ?? []),
            'nearby' => array_values($given['nearby'] ?? []),
            'images' => $this->images($given['images'] ?? [], $stars),
            'amenities' => $this->amenities($amenityCodes),
            'check_in_time' => $given['check_in_time'] ?? $in,
            'check_out_time' => $given['check_out_time'] ?? $out,
            'couple_friendly' => (bool) ($given['couple_friendly'] ?? false),
            'house_rules' => array_values($given['house_rules'] ?? $this->defaultRules($given)),
            'dos' => array_values($given['dos'] ?? $this->defaultDos($amenityCodes)),
            'donts' => array_values($given['donts'] ?? $this->defaultDonts()),
        ];
        $content['tags'] = $this->tags($content, $amenityCodes);

        return $content;
    }

    /** Room content for one rate: supplier's room_content over defaults. */
    public function room(array $offer, int $guests = 2): array
    {
        $roomType = (string) ($offer['fare_basis'] ?? 'Room');
        $meal = (string) ($offer['meal_plan'] ?? '');
        $given = is_array($offer['room_content'] ?? null) ? $offer['room_content'] : [];
        $grade = $this->grade($roomType);
        [$size, $bed, $view, $maxAdults] = match ($grade) {
            'suite' => [480, '1 King bed + sofa', 'City / sea view', 3],
            'deluxe' => [300, '1 King or 2 Twin beds', 'Garden / pool view', 3],
            default => [220, '1 Queen or 2 Twin beds', 'City view', 2],
        };
        $amen = self::ROOM_AMENITIES['base'];
        if ($grade !== 'standard') {
            array_push($amen, ...self::ROOM_AMENITIES['deluxe']);
        }
        if ($grade === 'suite') {
            array_push($amen, ...self::ROOM_AMENITIES['suite']);
        }

        return [
            'name' => $roomType,
            'grade' => $grade,
            'size_sqft' => $given['size_sqft'] ?? $size,
            'bed' => $given['bed'] ?? $bed,
            'view' => $given['view'] ?? $view,
            'max_adults' => $given['max_adults'] ?? $maxAdults,
            'amenities' => array_values($given['amenities'] ?? $amen),
            'images' => $this->images($given['images'] ?? [], 0, 'room-'.$grade),
            'inclusions' => array_values($given['inclusions'] ?? $this->inclusions($meal, $guests)),
            'exclusions' => array_values($given['exclusions'] ?? $this->exclusions($meal)),
            'cancellation' => $given['cancellation'] ?? (($offer['is_refundable'] ?? false)
                ? 'Free cancellation until 24 hours before check-in. After that, one night\'s charge applies.'
                : 'Non-refundable: no refund on cancellation, change or no-show.'),
        ];
    }

    public function grade(string $roomType): string
    {
        $t = mb_strtolower($roomType);

        return match (true) {
            (bool) preg_match('/suite|villa|presidential|family room/', $t) => 'suite',
            (bool) preg_match('/deluxe|premium|superior|executive|club|luxury/', $t) => 'deluxe',
            default => 'standard',
        };
    }

    /**
     * Photos: absolute URLs pass through; a path ("hotel-media/sg/pool.jpg")
     * is served from the public disk only if the file is really there. With
     * no photo at all, category slots (url null) let the website draw its
     * own artwork instead of a broken image.
     */
    private function images(array $given, int $stars, string $only = ''): array
    {
        $out = [];
        $credits = [];
        $cats = [];
        foreach ($given as $img) {
            $img = is_string($img) ? ['url' => $img] : (array) $img;
            $url = (string) ($img['url'] ?? $img['path'] ?? '');
            $cat = (string) ($img['category'] ?? 'property');
            $cats[] = $cat;
            if ($url === '') {
                continue;
            }
            if (! preg_match('#^https?://#', $url)) {
                if (! Storage::disk('public')->exists($url)) {
                    continue;
                }
                $dir = dirname($url);
                $credits[$dir] ??= $this->credits($dir);
                $credit = $credits[$dir][basename($url)] ?? null;
                $card = preg_replace('/\.(jpe?g|png|webp)$/i', '-w800.$1', $url);
                $img['card_url'] = Storage::disk('public')->exists($card) ? Storage::disk('public')->url($card) : null;
                $url = Storage::disk('public')->url($url);
                $img['credit'] = $img['credit'] ?? $credit;
            }
            $out[] = ['url' => $url, 'card_url' => $img['card_url'] ?? null, 'category' => $cat, 'caption' => $img['caption'] ?? null, 'credit' => $img['credit'] ?? null];
        }
        if ($out !== []) {
            return $out;
        }
        $slots = $cats !== [] ? array_values(array_unique($cats)) : ($only !== '' ? [$only, 'bathroom'] : array_values(array_filter([
            'exterior', 'lobby', 'room-deluxe', $stars >= 4 ? 'pool' : null, $stars >= 3 ? 'restaurant' : null, 'bathroom', $stars >= 4 ? 'gym' : null,
        ])));

        return array_map(fn ($c) => ['url' => null, 'card_url' => null, 'category' => $c, 'caption' => null, 'credit' => null], $slots);
    }

    private function credits(string $dir): array
    {
        $file = $dir.'/credits.json';
        if (! Storage::disk('public')->exists($file)) {
            return [];
        }
        $j = json_decode((string) Storage::disk('public')->get($file), true);

        return is_array($j) ? $j : [];
    }

    private function amenities(array $codes): array
    {
        $out = [];
        foreach ($codes as $code) {
            if (is_array($code)) { // supplier gave {label, group}
                $out[] = ['code' => Str::slug($code['label'] ?? 'x', '_'), 'label' => $code['label'] ?? '', 'group' => $code['group'] ?? 'Other'];

                continue;
            }
            [$label, $group] = self::AMENITIES[$code] ?? [Str::of($code)->replace('_', ' ')->ucfirst()->toString(), 'Other'];
            $out[] = ['code' => $code, 'label' => $label, 'group' => $group];
        }

        return $out;
    }

    private function defaultAmenities(int $stars): array
    {
        $codes = [];
        for ($i = 1; $i <= max(1, $stars); $i++) {
            array_push($codes, ...self::AMENITIES_BY_STARS[$i]);
        }

        return array_values(array_unique($codes));
    }

    private function tags(array $c, array $codes): array
    {
        $codes = array_map(fn ($x) => is_array($x) ? Str::slug($x['label'] ?? '', '_') : $x, $codes);
        $tags = [];
        if ($c['couple_friendly']) {
            $tags[] = 'Couple friendly';
        }
        foreach (['pool' => 'Pool', 'beach_access' => 'Beachfront', 'spa' => 'Spa', 'parking' => 'Free parking', 'airport_transfer' => 'Airport transfer'] as $k => $t) {
            if (in_array($k, $codes, true)) {
                $tags[] = $t;
            }
        }

        return $tags;
    }

    private function defaultDescription(string $name, string $city, int $stars, string $type): string
    {
        $what = $stars >= 5 ? 'a luxury stay with fine dining, a spa and attentive service'
            : ($stars === 4 ? 'a comfortable upscale stay with a pool, restaurant and fitness centre'
            : ($stars === 3 ? 'a well-kept mid-range stay with an in-house restaurant and room service'
            : 'a clean, simple and affordable stay'));

        return "{$name} is a ".mb_strtolower($type)." in {$city} offering {$what}. Rooms are air-conditioned with free Wi-Fi, and the front desk is open around the clock.";
    }

    private function defaultRules(array $given): array
    {
        return array_values(array_filter([
            'Every adult must show a valid government photo ID at check-in (passport, Aadhaar, driving licence or voter ID). PAN card is not accepted.',
            'Foreign nationals must show their passport and a valid visa.',
            ($given['couple_friendly'] ?? false) ? 'Unmarried couples are welcome with valid ID.' : 'The hotel may refuse entry to unmarried couples or local-ID guests as per its own policy.',
            'Pets are not allowed.',
            'Smoking only in designated areas.',
            'Children up to 5 years stay free using existing bedding. Extra bed on request, paid at the hotel.',
            'Early check-in and late check-out depend on availability and may be charged.',
        ]));
    }

    private function defaultDos(array $codes): array
    {
        return array_values(array_filter([
            'Carry original photo ID for every guest; a copy may not be accepted.',
            'Tell the hotel your arrival time if you will check in late at night.',
            'Check the room on arrival and report any issue to the front desk within an hour.',
            'Keep cash, jewellery and passports in the in-room safe or at the front desk.',
            in_array('pool', $codes, true) ? 'Follow pool timings and wear proper swimwear.' : null,
            'Keep your booking ID handy (on screen or printed voucher).',
        ]));
    }

    private function defaultDonts(): array
    {
        return [
            "Don't smoke inside non-smoking rooms; the hotel charges a cleaning fee.",
            "Don't bring outside visitors to rooms without informing the front desk.",
            "Don't play loud music or disturb other guests after 10 pm.",
            "Don't bring pets, outside food deliveries to rooms or alcohol where the hotel does not allow it.",
            "Don't take hotel property (towels, linen, minibar items) without paying for it.",
        ];
    }

    private function inclusions(string $meal, int $guests): array
    {
        $m = mb_strtolower($meal);
        $out = ['Stay in the room you picked', 'Free Wi-Fi'];
        if (str_contains($m, 'breakfast')) {
            $out[] = 'Daily breakfast for up to '.max(1, $guests).' guest'.($guests === 1 ? '' : 's');
        }
        if (str_contains($m, 'dinner') || str_contains($m, 'half board')) {
            $out[] = 'Daily dinner (set menu or buffet)';
        }
        if (str_contains($m, 'lunch') || str_contains($m, 'all meals') || str_contains($m, 'full board')) {
            $out[] = 'Daily lunch';
        }
        $out[] = 'Taxes on the room charge';

        return $out;
    }

    private function exclusions(string $meal): array
    {
        $m = mb_strtolower($meal);
        $out = [];
        if (! str_contains($m, 'breakfast')) {
            $out[] = 'Breakfast';
        }
        if (! str_contains($m, 'dinner')) {
            $out[] = 'Lunch and dinner';
        }
        array_push($out,
            'Airport or station transfers',
            'Minibar, laundry, room service and phone charges',
            'Early check-in / late check-out charges',
            'Extra bed, and any city or tourism tax the hotel collects at check-in',
        );

        return $out;
    }

    private function time(?string $iso): ?string
    {
        if (! $iso || ! preg_match('/T(\d{2}:\d{2})/', $iso, $m)) {
            return null;
        }

        return $m[1] === '00:00' ? null : $m[1];
    }
}
