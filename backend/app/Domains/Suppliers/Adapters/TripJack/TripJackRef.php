<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

/**
 * One TRIPJACK supplier sells five services, but the adapter contract only
 * passes an offer id or a booking reference. The service is therefore
 * written in front of TripJack's own id: "fl~<priceId>", "ht~<hid>~<optionId>",
 * "in~<...>", "bu~<bookingId>", "cb~<bookingId>". An id without a prefix
 * is a flight (the format used before Dec 26).
 */
final class TripJackRef
{
    public const SERVICES = ['fl' => 'flight', 'ht' => 'hotel', 'in' => 'insurance', 'bu' => 'bus', 'cb' => 'cab'];

    public static function make(string $service, string ...$parts): string
    {
        $prefix = array_search($service, self::SERVICES, true) ?: 'fl';

        return $prefix.'~'.implode('~', $parts);
    }

    /** @return array{0: string, 1: list<string>} service and the id parts */
    public static function parse(string $ref): array
    {
        $bits = explode('~', $ref);
        if (count($bits) > 1 && isset(self::SERVICES[$bits[0]])) {
            $prefix = array_shift($bits);

            return [self::SERVICES[$prefix], $bits];
        }

        return ['flight', [$ref]];
    }
}
