<?php

namespace App\Support\Search;

/**
 * Adults, children and infants on one search (holidays, cruises), as the
 * big OTAs ask for them (Saravanan, Dec 25 2026). Optional: a client that
 * sends only `travellers` keeps working, and when adults/children/infants
 * are sent, travellers is their sum.
 */
final class TravellerMix
{
    public static function rules(int $max): array
    {
        return [
            'adults' => ['nullable', 'integer', 'min:1', "max:{$max}"],
            'children' => ['nullable', 'integer', 'min:0', "max:{$max}"],
            'infants' => ['nullable', 'integer', 'min:0', "max:{$max}"],
            'child_ages' => ['nullable', 'array', "max:{$max}"],
            'child_ages.*' => ['integer', 'min:0', 'max:17'],
        ];
    }

    /** @return array{adults:int,children:int,infants:int}|null null when no split was sent */
    public static function from(array $data): ?array
    {
        if (! isset($data['adults']) && ! isset($data['children']) && ! isset($data['infants'])) {
            return null;
        }

        return [
            'adults' => max(1, (int) ($data['adults'] ?? 1)),
            'children' => (int) ($data['children'] ?? 0),
            'infants' => (int) ($data['infants'] ?? 0),
        ];
    }

    public static function total(?array $mix, int $fallback): int
    {
        return $mix ? $mix['adults'] + $mix['children'] + $mix['infants'] : $fallback;
    }
}
