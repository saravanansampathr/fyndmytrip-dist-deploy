<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Booking\Models\Airport;

/**
 * Turns a search request into a link to the site's own results page (the
 * same links the home page builds), so the customer sees live fares and
 * books through the normal checkout. Nothing is booked or priced here.
 */
class SearchLinks
{
    public const SERVICES = [
        'search_flight' => ['path' => '/flights', 'label' => 'flights'],
        'search_hotel' => ['path' => '/hotels', 'label' => 'hotels'],
        'search_bus' => ['path' => '/buses', 'label' => 'buses'],
        'search_cab' => ['path' => '/cabs', 'label' => 'cabs'],
        'search_holiday' => ['path' => '/packages', 'label' => 'holiday packages'],
        'search_cruise' => ['path' => '/cruises', 'label' => 'cruises'],
        'search_activity' => ['path' => '/activities', 'label' => 'activities'],
        'insurance_info' => ['path' => '/insurance', 'label' => 'travel insurance'],
        'visa_info' => ['path' => '/visa', 'label' => 'visas'],
    ];

    public function __construct(protected ?Places $places = null)
    {
        $this->places ??= new Places;
    }

    /** Airport code for a city name or code: our Places list first, then the airports table. */
    public function airportCode(?string $name): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        $p = $this->places->find($name);
        if ($p && $p[1]) {
            return $p[1];
        }

        return $this->airport($name)?->code;
    }

    /** The city to show for an airport code ("MAA" → Chennai). */
    public function cityName(?string $code, ?string $fallback = null): string
    {
        foreach (Places::CITIES as $city => $c) {
            if ($c !== null && $c === $code) {
                return $city;
            }
        }

        return $fallback ? ucwords($fallback) : (string) $code;
    }

    /** The site's spelling of a place ("pondicherry" → Puducherry), or the words as typed. */
    public function placeName(?string $name): string
    {
        $name = trim((string) $name);

        return $this->places->find($name)[0] ?? ucwords($name);
    }

    /** Airport for a city name or IATA code, or null (airports table). */
    public function airport(?string $name): ?Airport
    {
        $name = trim((string) $name);
        if ($name === '' || mb_strlen($name) > 40) {
            return null;
        }
        $lookup = $this->places->find($name)[0] ?? $name;
        if (preg_match('/^[A-Za-z]{3}$/', $name)) {
            $byCode = Airport::query()->where('code', strtoupper($name))->first();
            if ($byCode) {
                return $byCode;
            }
        }

        return Airport::query()->where('city', $lookup)->orderBy('code')->first()
            ?? Airport::query()->where('city', 'like', $lookup.'%')->orderBy('code')->first();
    }

    /**
     * @return array{label: string, url: string, search?: array}
     *                                                           search: the full search (travellers, class, return date) for the
     *                                                           website, which fills the search form with it before showing results.
     */
    public function link(string $intent, array $slots, string $base = ''): array
    {
        $svc = self::SERVICES[$intent] ?? ['path' => '/', 'label' => 'trips'];
        $q = [];
        $search = null;
        if ($intent === 'search_flight') {
            $q = ['from' => $slots['from_code'] ?? null, 'to' => $slots['to_code'] ?? null, 'date' => $slots['date'] ?? null];
            $round = ($slots['trip_type'] ?? null) === 'round_trip' && ! empty($slots['return_date']);
            $search = array_filter([
                'trip_type' => $round ? 'round_trip' : 'one_way',
                'origin' => $slots['from_code'] ?? null,
                'destination' => $slots['to_code'] ?? null,
                'departure_date' => $slots['date'] ?? null,
                'return_date' => $round ? $slots['return_date'] : null,
                'adults' => (int) ($slots['adults'] ?? 1),
                'children' => (int) ($slots['children'] ?? 0),
                'infants' => (int) ($slots['infants'] ?? 0),
                'cabin_class' => $slots['cabin_class'] ?? 'economy',
                'fare_type' => 'regular',
                'include_nearby_airports' => false,
            ], fn ($v) => $v !== null);
        } elseif ($intent === 'search_bus') {
            $q = ['from' => $slots['from'] ?? null, 'to' => $slots['to'] ?? null, 'date' => $slots['date'] ?? null];
        } elseif ($intent === 'search_hotel') {
            $in = $slots['date'] ?? null;
            $outDate = $slots['check_out'] ?? ($in ? date('Y-m-d', strtotime($in.' +1 day')) : null);
            $q = ['city' => $slots['city'] ?? null, 'check_in' => $in, 'check_out' => $in ? $outDate : null];
        } elseif ($intent === 'search_holiday') {
            $q = ['q' => $slots['destination'] ?? null];
        } elseif ($intent === 'visa_info' && ! empty($slots['country_code'])) {
            $q = ['country' => strtolower($slots['country_code'])];
        }
        $qs = http_build_query(array_filter($q, fn ($v) => $v !== null && $v !== ''));
        $link = ['label' => 'View '.$svc['label'], 'url' => rtrim($base, '/').$svc['path'].($qs ? '?'.$qs : '')];
        if ($search && ! empty($search['origin']) && ! empty($search['destination'])) {
            $link['search'] = $search;
        }

        return $link;
    }
}
