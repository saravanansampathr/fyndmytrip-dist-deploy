<?php

namespace App\Domains\Suppliers\Support;

/**
 * The fare rules a traveller sees on a flight result: baggage, cancellation
 * and date-change charges, per passenger and per journey.
 *
 * Shape (also what the website reads from `fare_rules` on each offer):
 *
 *   [
 *     'cabin_baggage_kg'   => 7,
 *     'checkin_baggage_kg' => 15,           // 0 = no check-in bag
 *     'cancellation'       => [ ['window' => 'More than 72 hours before departure', 'fee' => 3500], ... ],
 *     'date_change'        => [ ['window' => ..., 'fee' => 3000, 'plus_fare_difference' => true], ... ],
 *     'source'             => 'supplier' | 'policy',
 *     'note'               => 'Airline charges per passenger. ...',
 *   ]
 *
 * A window with 'fee' => null is not allowed (no refund, or no change).
 * Supplier adapters (Akbar Travels, Tripjack) should map the airline's mini
 * fare rules into this shape; `basic()` is the fallback when a supplier or our
 * own inventory sends only "refundable" and the check-in allowance.
 */
final class FlightFareRules
{
    public const CABIN_BAGGAGE_KG = 7;

    /** Windows used by Indian carriers' mini fare rules. */
    private const WINDOWS = [
        'more_72h' => 'More than 72 hours before departure',
        '4_72h' => '4 to 72 hours before departure',
        'under_4h' => 'Less than 4 hours before departure',
    ];

    /**
     * Rules for a published fare. SAVER fares cost more to cancel or change
     * than FLEX; international fares cost 1.5x a domestic one.
     */
    public static function forFare(string $fareBasis, bool $refundable, bool $international, int $checkinKg): array
    {
        $flex = strtoupper($fareBasis) === 'FLEX';
        $scale = $international ? 1.5 : 1.0;
        $fee = fn (int $inr) => (int) (round($inr * $scale / 50) * 50);

        $cancellation = $refundable
            ? [
                ['window' => self::WINDOWS['more_72h'], 'fee' => $fee($flex ? 1500 : 3500)],
                ['window' => self::WINDOWS['4_72h'], 'fee' => $fee($flex ? 2500 : 4500)],
                ['window' => self::WINDOWS['under_4h'], 'fee' => $flex ? $fee(3500) : null],
            ]
            : [['window' => 'Any time', 'fee' => null]];

        $dateChange = [
            ['window' => self::WINDOWS['more_72h'], 'fee' => $fee($flex ? 0 : 2250), 'plus_fare_difference' => true],
            ['window' => self::WINDOWS['4_72h'], 'fee' => $fee($flex ? 1000 : 3000), 'plus_fare_difference' => true],
            ['window' => self::WINDOWS['under_4h'], 'fee' => null, 'plus_fare_difference' => true],
        ];

        return [
            'cabin_baggage_kg' => self::CABIN_BAGGAGE_KG,
            'checkin_baggage_kg' => max(0, $checkinKg),
            'cancellation' => $cancellation,
            'date_change' => $dateChange,
            'source' => 'supplier',
            'note' => $refundable
                ? 'Airline charges per passenger, per journey. Airport taxes are refunded when a fare is non-refundable.'
                : 'Non-refundable fare: only airport taxes are refunded on cancellation.',
        ];
    }

    /**
     * Fallback when only "refundable" and the check-in allowance are known:
     * no amounts, the team confirms the airline's charges.
     */
    public static function basic(?bool $refundable, ?int $checkinKg): array
    {
        return [
            'cabin_baggage_kg' => self::CABIN_BAGGAGE_KG,
            'checkin_baggage_kg' => max(0, (int) $checkinKg),
            'cancellation' => [['window' => 'Any time', 'fee' => $refundable ? 'airline' : null]],
            'date_change' => [['window' => 'Any time', 'fee' => 'airline', 'plus_fare_difference' => true]],
            'source' => 'policy',
            'note' => 'Charges follow the airline\'s policy; our team confirms the exact amount before any change.',
        ];
    }
}
