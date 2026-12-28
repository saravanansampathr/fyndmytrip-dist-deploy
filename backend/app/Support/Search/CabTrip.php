<?php

namespace App\Support\Search;

use Illuminate\Validation\ValidationException;

/**
 * How a cab is booked (Saravanan, Dec 25 2026, like MakeMyTrip's cab card):
 * one way, round trip (back on a return date and time), multi-stop (drops on
 * the way, "drop-over") or an airport transfer, with a pickup time.
 *
 * Pricing for suppliers that quote one point-to-point leg (config/cab.php):
 * a round trip pays both legs, each stop on a multi-stop trip adds a share
 * of the fare and a waiting allowance. A supplier that prices whole trips
 * itself gets the trip in SearchRequest::$extra['trip'] and returns factor 1.
 */
final class CabTrip
{
    public const ONE_WAY = 'one_way';

    public const ROUND_TRIP = 'round_trip';

    public const MULTI_STOP = 'multi_stop';

    public const AIRPORT = 'airport_transfer';

    public const TYPES = [self::ONE_WAY, self::ROUND_TRIP, self::MULTI_STOP, self::AIRPORT];

    public const MAX_STOPS = 5;

    public static function rules(): array
    {
        return [
            'trip_type' => ['nullable', 'string', 'in:'.implode(',', self::TYPES)],
            'pickup_time' => ['nullable', 'date_format:H:i'],
            'return_date' => ['nullable', 'date_format:Y-m-d'],
            'return_time' => ['nullable', 'date_format:H:i'],
            'stops' => ['nullable', 'array', 'max:'.self::MAX_STOPS],
            'stops.*' => ['required', 'string', 'max:100'],
            // Airport transfers: to the airport (drop) or from it (pickup).
            'airport_direction' => ['nullable', 'string', 'in:to_airport,from_airport'],
        ];
    }

    /** The trip as sent, checked (round trips need a return after the pickup). */
    public static function from(array $data, string $travelDate): array
    {
        $type = $data['trip_type'] ?? self::ONE_WAY;
        $trip = [
            'trip_type' => $type,
            'pickup_time' => $data['pickup_time'] ?? null,
            'return_date' => null,
            'return_time' => null,
            'stops' => [],
            'airport_direction' => null,
        ];
        if ($type === self::ROUND_TRIP) {
            if (empty($data['return_date'])) {
                throw ValidationException::withMessages(['return_date' => ['Please choose the return date for a round trip.']]);
            }
            $back = $data['return_date'].' '.($data['return_time'] ?? '23:59');
            $out = $travelDate.' '.($data['pickup_time'] ?? '00:00');
            if ($back <= $out) {
                throw ValidationException::withMessages(['return_date' => ['The return must be after the pickup.']]);
            }
            $trip['return_date'] = $data['return_date'];
            $trip['return_time'] = $data['return_time'] ?? null;
        }
        if ($type === self::MULTI_STOP) {
            $stops = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $data['stops'] ?? []), 'strlen'));
            if (! $stops) {
                throw ValidationException::withMessages(['stops' => ['Please add at least one stop, or choose One way.']]);
            }
            $trip['stops'] = $stops;
        }
        if ($type === self::AIRPORT) {
            $trip['airport_direction'] = $data['airport_direction'] ?? 'to_airport';
        }

        return $trip;
    }

    /** Days the car is out (a round trip keeps it until the return date). */
    public static function days(array $trip, string $travelDate): int
    {
        if ($trip['trip_type'] !== self::ROUND_TRIP || ! $trip['return_date']) {
            return 1;
        }

        return max(1, (int) ((strtotime($trip['return_date']) - strtotime($travelDate)) / 86400) + 1);
    }

    /** What one leg's fare is multiplied by for this trip. */
    public static function factor(array $trip, string $travelDate): float
    {
        $cfg = config('cab.trip_pricing', []);

        return match ($trip['trip_type']) {
            self::ROUND_TRIP => (float) ($cfg['round_trip_legs'] ?? 2) + max(0, self::days($trip, $travelDate) - 1) * (float) ($cfg['round_trip_extra_day'] ?? 0.25),
            self::MULTI_STOP => 1 + count($trip['stops']) * (float) ($cfg['per_stop'] ?? 0.15),
            default => 1.0,
        };
    }

    /** Included kilometres follow the legs driven. */
    public static function kmFactor(array $trip): float
    {
        return match ($trip['trip_type']) {
            self::ROUND_TRIP => 2.0,
            self::MULTI_STOP => 1 + count($trip['stops']) * 0.15,
            default => 1.0,
        };
    }

    /** "Round trip · back Sat 12 Jan, 6:00 PM" for vouchers and lists. */
    public static function label(array $trip): string
    {
        $t = fn (?string $hm) => $hm ? date('g:i A', strtotime("2000-01-01 {$hm}")) : '';

        return match ($trip['trip_type']) {
            self::ROUND_TRIP => trim('Round trip · back '.date('D j M', strtotime($trip['return_date'])).($trip['return_time'] ? ', '.$t($trip['return_time']) : '')),
            self::MULTI_STOP => 'Multi-stop via '.implode(', ', $trip['stops']),
            self::AIRPORT => $trip['airport_direction'] === 'from_airport' ? 'Airport pickup' : 'Airport drop',
            default => 'One way',
        };
    }
}
