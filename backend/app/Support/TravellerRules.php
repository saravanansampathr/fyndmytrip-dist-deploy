<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * One set of traveller rules for every service, the way the big portals
 * apply them:
 *
 * - Date of birth can never be today or in the future.
 * - Flights: adult 12+ on the first travel date, child 2-11 on the first
 *   travel date, infant under 2 for the WHOLE journey (on the last travel
 *   date, so a baby who turns 2 before the return flight is a child).
 *   Children and infants must give a date of birth.
 * - Holidays: child (with/without bed) 2-11 and infant under 2 on the
 *   travel date, when a date of birth is given.
 * - Passport (international flights, visas, overseas insurance): issue
 *   date not in the future and after the date of birth, expiry at least
 *   6 months after the LAST travel date (return date for round trips, last
 *   leg for multi-city, trip end for insurance, travel date for visas).
 *
 * The portal, storefront and mobile app mirror these numbers; keep them
 * in step (tools/pax-rules/pax_rules.src.js, storefront/js/pax.js,
 * mobile/src/paxRules.ts).
 */
final class TravellerRules
{
    public const ADULT_MIN_AGE = 12;

    public const CHILD_MIN_AGE = 2;

    public const INFANT_MAX_AGE = 2; // under 2

    public const PASSPORT_VALID_MONTHS = 6;

    public const OLDEST_DOB = '1900-01-01';

    /** Laravel rules for any date-of-birth field. */
    public static function dobRule(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'date', 'before_or_equal:today', 'after:'.self::OLDEST_DOB];
    }

    /** Laravel rules for a passport issue date. */
    public static function issueRule(): array
    {
        return ['nullable', 'date', 'before_or_equal:today'];
    }

    public static function age(string $dob, string $on): int
    {
        $b = Carbon::parse($dob);
        $d = Carbon::parse($on);
        $age = $d->year - $b->year;
        if ($d->format('md') < $b->format('md')) {
            $age--;
        }

        return $age;
    }

    public static function minPassportExpiry(string $lastTravelDate): Carbon
    {
        return Carbon::parse($lastTravelDate)->startOfDay()->addMonthsNoOverflow(self::PASSPORT_VALID_MONTHS);
    }

    /**
     * Problem with a flight passenger's type vs date of birth, or null.
     */
    public static function flightTypeProblem(string $type, ?string $dob, string $firstDate, string $lastDate): ?string
    {
        if (! $dob) {
            return in_array($type, ['child', 'infant'], true) ? 'Date of birth is required for a '.$type.'.' : null;
        }
        $ageFirst = self::age($dob, $firstDate);
        $ageLast = self::age($dob, $lastDate);

        return match ($type) {
            'infant' => $ageLast >= self::INFANT_MAX_AGE
                ? 'An infant must be under 2 years old on every travel date (up to '.$lastDate.'). Book as a child instead.'
                : null,
            'child' => $ageFirst < self::CHILD_MIN_AGE
                ? 'A child must be at least 2 years old on the travel date. Book as an infant instead.'
                : ($ageFirst >= self::ADULT_MIN_AGE ? 'A child must be under 12 on the travel date. Book as an adult instead.' : null),
            default => $ageFirst < self::ADULT_MIN_AGE
                ? 'An adult must be 12 or older on the travel date. Book as a child or infant instead.'
                : null,
        };
    }

    /** Problem with a holiday traveller's occupancy vs date of birth, or null. */
    public static function holidayTypeProblem(string $occupancy, ?string $dob, string $travelDate): ?string
    {
        if (! $dob) {
            return null;
        }
        $age = self::age($dob, $travelDate);

        return match (true) {
            $occupancy === 'infant' && $age >= self::INFANT_MAX_AGE => 'An infant must be under 2 on the travel date.',
            str_starts_with($occupancy, 'child') && ($age < self::CHILD_MIN_AGE || $age >= self::ADULT_MIN_AGE) => 'A child must be 2 to 11 years old on the travel date.',
            str_starts_with($occupancy, 'adult') && $age < self::ADULT_MIN_AGE => 'An adult must be 12 or older on the travel date.',
            default => null,
        };
    }

    /**
     * Passport problems for one traveller, keyed by field, or [].
     *
     * @return array<string, string>
     */
    public static function passportProblems(?string $number, ?string $issue, ?string $expiry, ?string $dob, string $lastTravelDate, string $what = 'travel'): array
    {
        $out = [];
        if (! $number || strlen(trim($number)) < 5) {
            $out['number'] = 'Passport number is required.';
        }
        if (! $expiry) {
            $out['expiry'] = 'Passport expiry date is required.';
        } elseif (Carbon::parse($expiry)->lt(self::minPassportExpiry($lastTravelDate))) {
            $out['expiry'] = 'The passport must be valid for at least 6 months after the '.$what.' date ('.$lastTravelDate.'), i.e. until '
                .self::minPassportExpiry($lastTravelDate)->toDateString().' or later.';
        }
        if ($issue && $dob && Carbon::parse($issue)->lt(Carbon::parse($dob))) {
            $out['issue'] = 'The passport issue date cannot be before the date of birth.';
        }
        if ($issue && $expiry && Carbon::parse($expiry)->lte(Carbon::parse($issue))) {
            $out['expiry'] = 'The passport expiry date must be after the issue date.';
        }

        return $out;
    }

    /** True when an insurance destination is outside India. */
    public static function isOverseas(?string $destination): bool
    {
        $d = strtolower(trim((string) $destination));

        return $d !== '' && ! in_array($d, ['india', 'in', 'ind', 'domestic', 'within india', 'all india'], true);
    }

    /** @param array<string, string> $errors */
    public static function throwIf(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
