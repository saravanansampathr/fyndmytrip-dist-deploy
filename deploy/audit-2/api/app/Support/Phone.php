<?php

namespace App\Support;

/**
 * One format for mobile numbers (owner's rule, 29 Dec 2026): forms show a
 * country code dropdown and the number; we store and send E.164,
 * e.g. +919840594820.
 *
 * A number without "+" is read as Indian (old data, old app builds): ten
 * digits starting 6-9, with or without a leading 0 or 91. Anything we
 * can't read is returned unchanged, so validation can refuse it.
 */
final class Phone
{
    public static function normalise(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return $trimmed;
        }
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (str_starts_with($trimmed, '+') || str_starts_with($trimmed, '00')) {
            $digits = str_starts_with($trimmed, '00') ? substr($digits, 2) : $digits;

            return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : $trimmed;
        }
        if (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) ? '+91'.$digits : $trimmed;
    }

    /** Valid E.164: India +91 and ten digits from 6-9; elsewhere 8 to 15 digits in all. */
    public static function isValid(?string $e164): bool
    {
        if (! is_string($e164) || ! preg_match('/^\+\d{8,15}$/', $e164)) {
            return false;
        }

        return ! str_starts_with($e164, '+91') || preg_match('/^\+91[6-9]\d{9}$/', $e164) === 1;
    }

    /** Every spelling of one number that may already be stored (for lookups). */
    public static function variants(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $e164 = self::normalise($raw);
        $out = [trim($raw), $e164, ...\App\Domains\Tenancy\Services\BrandAccess::phoneVariants($raw)];

        return array_values(array_unique(array_filter($out, fn ($v) => is_string($v) && $v !== '')));
    }
}
