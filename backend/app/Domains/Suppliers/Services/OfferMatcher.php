<?php

namespace App\Domains\Suppliers\Services;

/**
 * Decides when two search results from different suppliers are the same
 * product, so the results page lists it once (at the best price) instead
 * of twice. Suppliers spell the same thing differently ("6E-2341",
 * "6E 2341", "6E2341"; "The Grand Palace Hotel" vs "Grand Palace"), so
 * every part of the key is normalised first.
 *
 * - Flight: every segment's airline + flight number + departure minute,
 *   plus cabin, refundability and checked baggage — the same flight sold
 *   with different fare conditions stays a separate choice.
 * - Hotel: the supplier's shared property id when it sends one
 *   (raw.match_key, e.g. a GIATA id), otherwise city + hotel name + stars,
 *   then room type, meal plan and nights.
 * - Bus: operator + departure minute + route + bus type.
 * - Everything else: provider + product/plan + start time + vehicle/ship.
 */
class OfferMatcher
{
    /** Words that do not tell two hotels apart. */
    private const HOTEL_NOISE = ['the', 'hotel', 'hotels', 'resort', 'and', 'by', 'a', 'an', 'inn', 'suites', 'suite'];

    public static function key(string $module, array $offer): string
    {
        $parts = match ($module) {
            'flight' => self::flightParts($offer),
            'hotel' => self::hotelParts($offer),
            'bus' => [
                self::norm($offer['carrier_or_provider'] ?? ''),
                self::minute($offer['segments'][0]['departure_at'] ?? null),
                self::norm($offer['segments'][0]['origin'] ?? ''),
                self::norm($offer['segments'][0]['destination'] ?? ''),
                self::norm($offer['bus_type'] ?? $offer['fare_basis'] ?? ''),
            ],
            default => [
                self::norm($offer['carrier_or_provider'] ?? ''),
                self::norm($offer['fare_basis'] ?? ''),
                self::minute($offer['segments'][0]['departure_at'] ?? null),
                self::norm($offer['car_type'] ?? $offer['ship_name'] ?? ''),
                (string) ($offer['policy_term_days'] ?? ''),
            ],
        };

        return $module.'|'.implode('|', $parts);
    }

    /**
     * The two-letter airline code of an offer (from its first flight
     * number), or its airline name when the number carries no code.
     */
    public static function carrierCode(array $offer): string
    {
        $number = $offer['flight_number'] ?? ($offer['segments'][0]['flight_number'] ?? '');
        if (preg_match('/^\s*([A-Z0-9]{2})(?=[\s\-]?\d)/i', (string) $number, $m)) {
            return strtoupper($m[1]);
        }

        return strtoupper(trim((string) ($offer['carrier_or_provider'] ?? '')));
    }

    /** Whether an offer is for one of these airlines (codes or names). */
    public static function carrierMatches(array $offer, array $carriers): bool
    {
        $code = self::carrierCode($offer);
        $name = self::norm($offer['carrier_or_provider'] ?? '');
        foreach ($carriers as $carrier) {
            $c = trim((string) $carrier);
            if ($c === '') {
                continue;
            }
            if (strtoupper($c) === $code || ($name !== '' && self::norm($c) === $name)) {
                return true;
            }
        }

        return false;
    }

    /** "6E-0234" / "6e 234" / "6E234" → "6E234". */
    public static function flightNumber(?string $number): string
    {
        $n = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $number));
        if (preg_match('/^([A-Z0-9]{2})0*(\d+)([A-Z]?)$/', $n, $m)) {
            return $m[1].$m[2].$m[3];
        }

        return $n;
    }

    private static function flightParts(array $offer): array
    {
        $segments = $offer['segments'] ?? [];
        if ($segments === []) {
            $segments = [['flight_number' => $offer['flight_number'] ?? '', 'departure_at' => null]];
        }
        $legs = array_map(
            fn ($s) => self::flightNumber($s['flight_number'] ?? ($offer['flight_number'] ?? '')).'@'.self::minute($s['departure_at'] ?? null),
            $segments,
        );

        return [
            implode('>', $legs),
            self::norm($offer['cabin_class'] ?? 'economy'),
            match ($offer['is_refundable'] ?? null) {
                true => 'R',
                false => 'N',
                default => '?',
            },
            (string) ($offer['baggage_allowance_kg'] ?? ''),
        ];
    }

    private static function hotelParts(array $offer): array
    {
        $shared = $offer['raw']['match_key'] ?? $offer['match_key'] ?? null;
        $property = $shared !== null && $shared !== ''
            ? 'id:'.self::norm((string) $shared)
            : implode(':', [
                self::norm($offer['segments'][0]['origin'] ?? ''),
                self::hotelName($offer['carrier_or_provider'] ?? '', $offer['segments'][0]['origin'] ?? ''),
                (string) ($offer['star_rating'] ?? ''),
            ]);

        return [
            $property,
            self::norm($offer['fare_basis'] ?? ''),
            self::norm($offer['meal_plan'] ?? ''),
            (string) ($offer['nights'] ?? ''),
        ];
    }

    private static function hotelName(string $name, string $city): string
    {
        $words = preg_split('/\s+/', self::norm($name, ' '));
        $cityWords = preg_split('/\s+/', self::norm($city, ' '));
        $words = array_filter($words, fn ($w) => $w !== '' && ! in_array($w, self::HOTEL_NOISE, true) && ! in_array($w, $cityWords, true));

        return implode('', $words);
    }

    /** Lower case, letters and digits only (or words joined by $glue). */
    public static function norm(?string $value, string $glue = ''): string
    {
        $v = mb_strtolower(trim((string) $value));
        $v = preg_replace('/[^\p{L}\p{N}]+/u', $glue === '' ? '' : ' ', $v);

        return trim((string) $v);
    }

    /** "2026-12-01T06:30:00+05:30" → "2026-12-01 06:30". */
    private static function minute(?string $at): string
    {
        if (! $at) {
            return '';
        }

        return preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $at, $m) ? $m[1].' '.$m[2] : $at;
    }
}
