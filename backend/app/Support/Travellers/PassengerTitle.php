<?php

namespace App\Support\Travellers;

/**
 * Prefix instead of gender (owner's rule, 29 Dec 2026): booking forms ask
 * only for the prefix, and gender, which some suppliers and ladies-only bus
 * seats need, is worked out from it here.
 *
 *   Adults:              Mr, Mrs, Ms
 *   Children, infants:   Master, Miss
 *   Dr is still accepted (old data and API users); it gives no gender, so
 *   the sender must send one where the service needs it.
 */
final class PassengerTitle
{
    public const ADULT = ['Mr', 'Mrs', 'Ms'];

    public const CHILD = ['Master', 'Miss'];

    public const GENDER = [
        'mr' => 'male', 'master' => 'male', 'mstr' => 'male',
        'mrs' => 'female', 'ms' => 'female', 'miss' => 'female',
    ];

    public static function genderFor(?string $title): ?string
    {
        $key = strtolower(rtrim(trim((string) $title), '.'));

        return self::GENDER[$key] ?? null;
    }

    /**
     * Fill in each traveller's gender from their prefix where no gender was
     * sent. A gender that was sent is kept.
     *
     * @param array<int, mixed> $people
     * @return array<int, mixed>
     */
    public static function fillGenders(array $people): array
    {
        foreach ($people as $i => $p) {
            if (! is_array($p) || ! empty($p['gender'])) {
                continue;
            }
            $title = $p['title'] ?? $p['salutation'] ?? null;
            $gender = is_string($title) ? self::genderFor($title) : null;
            if ($gender !== null) {
                $people[$i]['gender'] = $gender;
            }
        }

        return $people;
    }
}
