<?php

namespace App\Domains\Pricing\Services;

/**
 * "Airline / bus operator / hotel" targeting shared by margin, commission
 * and own-markup rules. A rule's product_codes is a comma separated list
 * such as "6E, AI, IndiGo" or "Taj, Lemon Tree". It matches a booking when
 * any entry equals the carrier/operator/hotel name (any case), or is the
 * airline code a flight number starts with (6E-2134, AI 101). An empty list
 * matches everything.
 */
class ProductMatch
{
    /** @return array<int, string> */
    public static function codes(?string $list): array
    {
        return array_values(array_filter(array_map(
            fn ($c) => strtoupper(trim($c)),
            preg_split('/[,;\n]+/', (string) $list) ?: []
        ), fn ($c) => $c !== ''));
    }

    public static function normalise(?string $list): ?string
    {
        $codes = array_values(array_unique(array_map('trim', preg_split('/[,;\n]+/', (string) $list) ?: [])));
        $codes = array_filter($codes, fn ($c) => $c !== '');

        return $codes === [] ? null : implode(', ', $codes);
    }

    /** @param array{carrier?: ?string, flight_number?: ?string} $context */
    public static function matches(?string $list, array $context): bool
    {
        $codes = self::codes($list);
        if ($codes === []) {
            return true;
        }
        $carrier = strtoupper(trim((string) ($context['carrier'] ?? '')));
        $flight = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) ($context['flight_number'] ?? '')));
        foreach ($codes as $code) {
            if ($carrier !== '' && $code === $carrier) {
                return true;
            }
            $plain = preg_replace('/[^A-Z0-9]/', '', $code);
            if ($flight !== '' && strlen($plain) === 2 && str_starts_with($flight, $plain) && ctype_digit(substr($flight, 2, 1) ?: 'x')) {
                return true;
            }
        }

        return false;
    }

    /** Carrier context for a stored booking (first segment's airline / operator / hotel). */
    public static function forBooking(\App\Domains\Booking\Models\Booking $booking): array
    {
        $segment = $booking->relationLoaded('segments') ? $booking->segments->sortBy('sequence')->first() : $booking->segments()->orderBy('sequence')->first();
        $meta = (array) ($booking->metadata ?? []);

        return [
            'carrier' => $segment?->carrier_or_provider ?? ($meta['carrier'] ?? $meta['hotel_name'] ?? $meta['operator_name'] ?? null),
            'flight_number' => $segment?->raw_supplier_payload['flight_number'] ?? ($meta['flight_number'] ?? null),
        ];
    }
}
