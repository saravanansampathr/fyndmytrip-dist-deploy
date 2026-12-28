<?php

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Stand-in codes for suppliers (see HideSupplierCodes): "sp_" and ten
 * characters of an HMAC of the real code with the app key, so the same
 * supplier always gets the same stand-in and nobody can work back to the code
 * without the key.
 */
class SupplierAlias
{
    /** Codes that reveal nothing (own stock, offline and old bookings); the website reads OWN_INVENTORY as it is. */
    public const PUBLIC_CODES = ['OWN_INVENTORY', 'OFFLINE', 'LEGACY', 'MANUAL'];

    public static function encode(string $code): string
    {
        return 'sp_'.substr(hash_hmac('sha256', strtoupper($code), (string) config('app.key')), 0, 10);
    }

    public static function isAlias(string $value): bool
    {
        return (bool) preg_match('/^sp_[0-9a-f]{10}$/', $value);
    }

    public static function isPublic(string $code): bool
    {
        return in_array(strtoupper($code), self::PUBLIC_CODES, true);
    }

    public static function decode(string $alias): ?string
    {
        $map = self::map();
        if (! isset($map[$alias])) {
            // A supplier added in the last few minutes: look again once.
            Cache::forget(self::cacheKey());
            $map = self::map();
        }

        return $map[$alias] ?? null;
    }

    /** @return array<string, string> stand-in => real code */
    protected static function map(): array
    {
        return Cache::remember(self::cacheKey(), 600, function () {
            $map = [];
            foreach (DB::table('suppliers')->pluck('code') as $code) {
                if (is_string($code) && $code !== '') {
                    $map[self::encode($code)] = $code;
                }
            }

            return $map;
        });
    }

    protected static function cacheKey(): string
    {
        return 'security:supplier-aliases:'.substr(hash('sha256', (string) config('app.key')), 0, 8);
    }
}
