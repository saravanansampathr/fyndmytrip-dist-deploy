<?php

namespace App\Domains\Suppliers\Support;

/**
 * One clean list of the flights in an offer, whatever shape the supplier sent:
 * each flight with its airports, terminals, local departure and arrival times
 * (and each airport's UTC offset and time zone name), flight number, airline,
 * aircraft and flying time, plus the wait at each connection and the exact door
 * to door time worked out across time zones.
 *
 * Times stay in each airport's own local time ("2026-12-31T22:15:00"), the way
 * airlines print them, so a Chennai departure reads in IST and a Dubai arrival
 * reads in Dubai time. The offset next to each time ("+05:30", "+04:00") is what
 * makes the travel time exact when a trip crosses time zones or days.
 *
 * Understands our own segment shape (origin, destination, departure_at,
 * arrival_at, …), TBO (Origin.Airport.AirportCode, Origin.DepTime, …) and
 * TripJack (da.code, dt, aa.code, at, fD.aI, …).
 */
final class FlightItinerary
{
    private static ?array $zones = null;

    /** Names travellers know, where PHP only has a bare offset ("+04"). */
    private const ABBR = [
        'Asia/Calcutta' => 'IST', 'Asia/Kolkata' => 'IST', 'Asia/Dubai' => 'GST', 'Asia/Muscat' => 'GST',
        'Asia/Qatar' => 'AST', 'Asia/Riyadh' => 'AST', 'Asia/Bahrain' => 'AST', 'Asia/Kuwait' => 'AST', 'Asia/Baghdad' => 'AST',
        'Asia/Singapore' => 'SGT', 'Asia/Kuala_Lumpur' => 'MYT', 'Asia/Bangkok' => 'ICT', 'Asia/Ho_Chi_Minh' => 'ICT', 'Asia/Saigon' => 'ICT',
        'Asia/Colombo' => 'SLST', 'Asia/Kathmandu' => 'NPT', 'Asia/Dhaka' => 'BST', 'Asia/Karachi' => 'PKT', 'Indian/Maldives' => 'MVT',
        'Asia/Jakarta' => 'WIB', 'Asia/Makassar' => 'WITA', 'Asia/Hong_Kong' => 'HKT', 'Asia/Shanghai' => 'CST', 'Asia/Tokyo' => 'JST',
        'Asia/Seoul' => 'KST', 'Asia/Manila' => 'PHT', 'Europe/Istanbul' => 'TRT', 'Asia/Tashkent' => 'UZT', 'Asia/Almaty' => 'ALMT',
    ];

    /**
     * @param  array  $segments  the offer's segments as the supplier sent them
     * @param  array  $offer  offer fields used to fill gaps (carrier_or_provider, flight_number, aircraft_type, stops, layover_city, duration_minutes)
     * @return array{legs: list<array>, stops: int, layovers: list<array>, total_minutes: ?int}|null
     */
    public static function build(array $segments, array $offer = []): ?array
    {
        $legs = [];
        foreach (array_values($segments) as $seg) {
            if (! is_array($seg)) {
                continue;
            }
            $leg = self::leg($seg, $offer);
            if ($leg !== null) {
                $legs[] = $leg;
            }
        }
        if ($legs === []) {
            return null;
        }

        $layovers = [];
        for ($i = 0; $i < count($legs) - 1; $i++) {
            $a = $legs[$i];
            $b = $legs[$i + 1];
            $wait = self::minutesBetween($a['arrival_at'], $a['arrival_utc_offset'], $b['departure_at'], $b['departure_utc_offset']);
            $legs[$i]['layover_minutes_after'] = $wait;
            $layovers[] = [
                'airport' => $a['destination'],
                'minutes' => $wait,
                'arrival_terminal' => $a['destination_terminal'],
                'departure_terminal' => $b['origin_terminal'],
                'terminal_change' => $a['destination_terminal'] && $b['origin_terminal'] && $a['destination_terminal'] !== $b['origin_terminal'],
                'airport_change' => $a['destination'] !== $b['origin'],
                'next_airport' => $b['origin'],
            ];
        }

        $first = $legs[0];
        $last = $legs[count($legs) - 1];
        $total = self::minutesBetween($first['departure_at'], $first['departure_utc_offset'], $last['arrival_at'], $last['arrival_utc_offset']);
        if ($total === null || $total <= 0) {
            $total = isset($offer['duration_minutes']) ? (int) $offer['duration_minutes'] : null;
        }

        // A supplier that sends one segment for a one-stop flight still names the stop.
        $stops = max(count($legs) - 1, (int) ($offer['stops'] ?? $first['stops'] ?? 0));
        if ($layovers === [] && $stops > 0 && ! empty($offer['layover_city'] ?? $first['layover_city'] ?? null)) {
            $layovers[] = [
                'airport' => $offer['layover_city'] ?? $first['layover_city'],
                'minutes' => isset($first['layover_minutes']) ? (int) $first['layover_minutes'] : null,
                'arrival_terminal' => null, 'departure_terminal' => null,
                'terminal_change' => false, 'airport_change' => false, 'next_airport' => null,
            ];
        }

        return ['legs' => $legs, 'stops' => $stops, 'layovers' => $layovers, 'total_minutes' => $total];
    }

    private static function leg(array $s, array $offer): ?array
    {
        // TBO
        if (isset($s['Origin']['Airport']) || isset($s['Origin']['DepTime'])) {
            $o = $s['Origin'] ?? [];
            $d = $s['Destination'] ?? [];
            $air = $s['Airline'] ?? [];
            $leg = [
                'origin' => $o['Airport']['AirportCode'] ?? null,
                'origin_terminal' => $o['Airport']['Terminal'] ?? null,
                'destination' => $d['Airport']['AirportCode'] ?? null,
                'destination_terminal' => $d['Airport']['Terminal'] ?? null,
                'departure_at' => $o['DepTime'] ?? null,
                'arrival_at' => $d['ArrTime'] ?? null,
                'airline' => $air['AirlineName'] ?? null,
                'airline_code' => $air['AirlineCode'] ?? null,
                'flight_number' => trim(($air['AirlineCode'] ?? '').' '.($air['FlightNumber'] ?? '')) ?: null,
                'aircraft' => $s['Craft'] ?? null,
                'duration_minutes' => isset($s['Duration']) ? (int) $s['Duration'] : null,
            ];
        // TripJack
        } elseif (isset($s['da']) || isset($s['dt'])) {
            $ai = $s['fD']['aI'] ?? [];
            $leg = [
                'origin' => $s['da']['code'] ?? null,
                'origin_terminal' => $s['da']['terminal'] ?? null,
                'destination' => $s['aa']['code'] ?? null,
                'destination_terminal' => $s['aa']['terminal'] ?? null,
                'departure_at' => $s['dt'] ?? null,
                'arrival_at' => $s['at'] ?? null,
                'airline' => $ai['name'] ?? null,
                'airline_code' => $ai['code'] ?? null,
                'flight_number' => trim(($ai['code'] ?? '').' '.($s['fD']['fN'] ?? '')) ?: null,
                'aircraft' => $s['fD']['eT'] ?? null,
                'duration_minutes' => isset($s['duration']) ? (int) $s['duration'] : null,
            ];
        // ours
        } elseif (isset($s['origin'])) {
            $leg = [
                'origin' => $s['origin'],
                'origin_terminal' => $s['origin_terminal'] ?? null,
                'destination' => $s['destination'] ?? null,
                'destination_terminal' => $s['destination_terminal'] ?? null,
                'departure_at' => $s['departure_at'] ?? null,
                'arrival_at' => $s['arrival_at'] ?? null,
                'airline' => $s['carrier_or_provider'] ?? ($offer['carrier_or_provider'] ?? null),
                'airline_code' => $s['airline_code'] ?? null,
                'flight_number' => $s['flight_number'] ?? ($offer['flight_number'] ?? null),
                'aircraft' => $s['aircraft_type'] ?? ($offer['aircraft_type'] ?? null),
                'duration_minutes' => isset($s['duration_minutes']) ? (int) $s['duration_minutes'] : null,
                'stops' => $s['stops'] ?? null,
                'layover_city' => $s['layover_city'] ?? null,
                'layover_minutes' => $s['layover_minutes'] ?? null,
            ];
        } else {
            return null;
        }

        if (! $leg['origin'] || ! $leg['departure_at']) {
            return null;
        }
        $leg['departure_at'] = self::localIso($leg['departure_at']);
        $leg['arrival_at'] = $leg['arrival_at'] ? self::localIso($leg['arrival_at']) : null;
        foreach (['origin_terminal', 'destination_terminal'] as $k) {
            $t = trim((string) ($leg[$k] ?? ''));
            $leg[$k] = $t === '' ? null : (preg_match('/^\d+$/', $t) ? 'T'.$t : $t);
        }
        [$leg['departure_tz'], $leg['departure_utc_offset'], $leg['departure_tz_abbr']] = self::zoneAt($leg['origin'], $leg['departure_at']);
        [$leg['arrival_tz'], $leg['arrival_utc_offset'], $leg['arrival_tz_abbr']] = $leg['arrival_at']
            ? self::zoneAt((string) $leg['destination'], $leg['arrival_at']) : [null, null, null];

        $flown = self::minutesBetween($leg['departure_at'], $leg['departure_utc_offset'], $leg['arrival_at'], $leg['arrival_utc_offset']);
        if ($flown !== null && $flown > 0 && empty($leg['stops'])) {
            $leg['duration_minutes'] = $flown;
        }
        $leg['layover_minutes_after'] = null;

        return $leg;
    }

    /** "2026-12-31T22:15:00+04:00" or "2026-12-31 22:15" → "2026-12-31T22:15:00" (the airport's own clock). */
    private static function localIso(string $t): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/', $t, $m)) {
            return sprintf('%sT%s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00');
        }

        return $t;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} zone name, "+05:30", short name ("IST", "+04") */
    public static function zoneAt(string $airport, string $localIso): array
    {
        self::$zones ??= (array) config('airport_timezones', []);
        $name = self::$zones[strtoupper($airport)] ?? null;
        if (! $name) {
            return [null, null, null];
        }
        try {
            $tz = new \DateTimeZone($name);
            $dt = new \DateTimeImmutable($localIso, $tz);
        } catch (\Throwable) {
            return [null, null, null];
        }
        $abbr = self::ABBR[$name] ?? $dt->format('T');
        if (preg_match('/^[+-]\d+$/', $abbr)) {
            $off = $dt->getOffset();
            $abbr = $off === 0 ? 'GMT' : sprintf('GMT%s%d%s', $off < 0 ? '-' : '+', intdiv(abs($off), 3600), abs($off) % 3600 ? sprintf(':%02d', abs($off) % 3600 / 60) : '');
        }

        return [$name, $dt->format('P'), $abbr];
    }

    /** Minutes from one local time (with its offset) to another; null when either offset is unknown. */
    private static function minutesBetween(?string $a, ?string $aOff, ?string $b, ?string $bOff): ?int
    {
        if (! $a || ! $b) {
            return null;
        }
        if (! $aOff || ! $bOff) {
            // Same zone or unknown zones: plain clock difference is the best we have.
            if ($aOff !== $bOff) {
                return null;
            }
            $aOff = $bOff = '+00:00';
        }
        try {
            $x = new \DateTimeImmutable($a.$aOff);
            $y = new \DateTimeImmutable($b.$bOff);
        } catch (\Throwable) {
            return null;
        }

        return (int) round(($y->getTimestamp() - $x->getTimestamp()) / 60);
    }
}
