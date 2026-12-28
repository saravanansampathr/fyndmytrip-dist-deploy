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

    /** Airport for a city name or IATA code, or null. */
    public function airport(?string $name): ?Airport
    {
        $name = trim((string) $name);
        if ($name === '' || mb_strlen($name) > 40) {
            return null;
        }
        $aliases = ['bangalore' => 'Bengaluru', 'bombay' => 'Mumbai', 'madras' => 'Chennai', 'calcutta' => 'Kolkata', 'new delhi' => 'Delhi', 'gurgaon' => 'Delhi', 'noida' => 'Delhi', 'trivandrum' => 'Thiruvananthapuram', 'cochin' => 'Kochi', 'dubai' => 'Dubai', 'goa' => 'Goa'];
        $lookup = $aliases[mb_strtolower($name)] ?? $name;
        if (preg_match('/^[A-Za-z]{3}$/', $name)) {
            $byCode = Airport::query()->where('code', strtoupper($name))->first();
            if ($byCode) {
                return $byCode;
            }
        }

        return Airport::query()->where('city', $lookup)->orderBy('code')->first()
            ?? Airport::query()->where('city', 'like', $lookup.'%')->orderBy('code')->first()
            ?? (mb_strtolower($lookup) !== mb_strtolower($name) ? Airport::query()->where('city', 'like', $name.'%')->first() : null);
    }

    /** @return array{label: string, url: string} */
    public function link(string $intent, array $slots, string $base = ''): array
    {
        $svc = self::SERVICES[$intent] ?? ['path' => '/', 'label' => 'trips'];
        $q = [];
        if ($intent === 'search_flight') {
            $q = ['from' => $slots['from_code'] ?? null, 'to' => $slots['to_code'] ?? null, 'date' => $slots['date'] ?? null];
        } elseif ($intent === 'search_bus') {
            $q = ['from' => $slots['from'] ?? null, 'to' => $slots['to'] ?? null, 'date' => $slots['date'] ?? null];
        } elseif ($intent === 'search_hotel') {
            $in = $slots['date'] ?? null;
            $q = ['city' => $slots['city'] ?? null, 'check_in' => $in, 'check_out' => $in ? date('Y-m-d', strtotime($in.' +1 day')) : null];
        } elseif ($intent === 'search_holiday') {
            $q = ['q' => $slots['destination'] ?? null];
        } elseif ($intent === 'visa_info' && ! empty($slots['country_code'])) {
            $q = ['country' => strtolower($slots['country_code'])];
        }
        $qs = http_build_query(array_filter($q, fn ($v) => $v !== null && $v !== ''));

        return ['label' => 'View '.$svc['label'], 'url' => rtrim($base, '/').$svc['path'].($qs ? '?'.$qs : '')];
    }
}
