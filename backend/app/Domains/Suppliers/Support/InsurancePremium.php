<?php

namespace App\Domains\Suppliers\Support;

/**
 * Travel insurance premium factors: destination region, trip length and
 * each traveller's age. A plan's base price is per traveller per day; the
 * premium is the sum over travellers of base × age factor × region factor.
 * Bands follow the common Indian retail travel policies (age bands at 40,
 * 60, 70 and 80; USA/Canada priced highest, then Europe/UK, then Asia).
 */
class InsurancePremium
{
    private const USA_CANADA = ['united states', 'usa', 'us', 'america', 'canada', 'mexico'];

    private const EUROPE = ['schengen', 'europe', 'united kingdom', 'uk', 'england', 'scotland', 'ireland', 'france', 'germany', 'italy', 'spain',
        'switzerland', 'netherlands', 'belgium', 'austria', 'portugal', 'greece', 'czech', 'poland', 'hungary', 'sweden', 'norway', 'denmark',
        'finland', 'iceland', 'croatia', 'turkey', 'russia', 'australia', 'new zealand', 'japan', 'south korea', 'korea'];

    private const INDIA = ['india', 'domestic', 'goa', 'kerala', 'kashmir', 'delhi', 'mumbai', 'chennai', 'bengaluru', 'bangalore', 'rajasthan', 'himachal', 'andaman'];

    /** [region key, label, factor] for a destination typed by the traveller. */
    public static function region(string $destination): array
    {
        $d = mb_strtolower(trim($destination));
        foreach ([[self::USA_CANADA, ['americas', 'USA & Canada', 1.6]], [self::EUROPE, ['europe', 'Europe, UK & long-haul', 1.3]], [self::INDIA, ['india', 'Within India', 0.4]]] as [$names, $out]) {
            foreach ($names as $n) {
                if ($d === $n || str_contains($d, $n)) {
                    return $out;
                }
            }
        }

        return ['asia', 'Asia & rest of world', 1.0];
    }

    public static function ageFactor(int $age): float
    {
        return match (true) {
            $age < 18 => 0.8,
            $age <= 40 => 1.0,
            $age <= 60 => 1.5,
            $age <= 70 => 2.2,
            $age <= 80 => 3.0,
            default => 4.0,
        };
    }

    /** Age on the trip start date, from a Y-m-d date of birth. */
    public static function ageOn(string $dob, string $onDate): int
    {
        return (new \DateTimeImmutable($dob))->diff(new \DateTimeImmutable($onDate))->y;
    }

    /**
     * Multiplier over a "per traveller, standard rate" price for this
     * group: (sum of age factors × region factor) / traveller count. With
     * no ages known every traveller counts as an adult under 40.
     */
    public static function multiplier(string $destination, array $ages, int $travellers): float
    {
        $travellers = max(1, $travellers);
        $sum = $ages ? array_sum(array_map(fn ($a) => self::ageFactor((int) $a), $ages)) : $travellers;

        return round($sum * self::region($destination)[2] / $travellers, 4);
    }
}
