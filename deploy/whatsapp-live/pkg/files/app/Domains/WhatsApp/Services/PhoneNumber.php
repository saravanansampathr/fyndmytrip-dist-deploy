<?php

namespace App\Domains\WhatsApp\Services;

/**
 * Phone numbers as WhatsApp writes them: digits only, with the country
 * code. A bare 10-digit number (or 0 + 10 digits) is taken as Indian, the
 * same rule ChannelSender uses for SMS.
 */
class PhoneNumber
{
    public static function digits(?string $raw): string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 10) {
            $digits = '91'.$digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = '91'.substr($digits, 1);
        }
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return substr($digits, 0, 20);
    }

    /** Same person's number, however each side wrote it. */
    public static function same(?string $a, ?string $b): bool
    {
        $x = self::digits($a);

        return $x !== '' && strlen($x) >= 8 && $x === self::digits($b);
    }

    /** SQL for a phone column with spaces, dashes, brackets, dots and + taken out (MySQL and SQLite). */
    public static function digitsSql(string $column): string
    {
        $col = preg_replace('/[^a-z_.]/', '', $column);

        return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$col}, ''), ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), '.', '')";
    }

    /**
     * Where-clause: the phone column (or, when it is empty, the phone of the
     * user in $userColumn) ends with this number's last 10 digits. A first
     * filter only: callers compare with same() before trusting a row.
     */
    public static function matchesColumn(string $column, string $number, ?string $userColumn = null): \Closure
    {
        $tail = self::tail($number);

        return function ($q) use ($column, $userColumn, $tail) {
            $q->whereRaw(self::digitsSql($column).' like ?', ['%'.$tail]);
            if ($userColumn) {
                $q->orWhereIn($userColumn, \App\Models\User::query()->whereRaw(self::digitsSql('phone').' like ?', ['%'.$tail])->select('id'));
            }
        };
    }

    /** Last 10 digits, for a first rough match in the database (then compared with same()). */
    public static function tail(?string $raw): string
    {
        return substr(self::digits($raw), -10);
    }
}
