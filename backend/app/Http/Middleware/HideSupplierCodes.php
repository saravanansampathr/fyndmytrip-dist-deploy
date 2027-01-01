<?php

namespace App\Http\Middleware;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\Security\SupplierAlias;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which suppliers FyndMyTrip buys from is business information, so guests,
 * travellers, agents and partner API users never see a supplier's real code or
 * name (TBO, TRIPJACK, AKBAR...). They see a stand-in code instead. The stand-in
 * comes back on hold, price check and seat map requests and is turned back into
 * the real code here, before any controller reads it, so bookings work exactly
 * as before.
 *
 * What is swapped in a response:
 *  - supplier codes under the keys supplier_code, supplier, supplier_name and
 *    any key ending in _supplier_code;
 *  - a supplier's name from the suppliers table, wherever it is the whole value
 *    of one of those keys;
 *  - supplier brand words inside any text (config security.supplier_brand_words),
 *    for example a routing note or an error, which read "our supplier" instead.
 *
 * Only FyndMyTrip's own back office (super admin, staff, and staff logins of the
 * master account) sees the real codes. A white-label owner sees the real code
 * only for the suppliers it connected with its own keys. OWN_INVENTORY and the
 * other public codes stay as they are: they say nothing about suppliers and the
 * website shows a badge for OWN_INVENTORY. The partner API is covered too (Jan
 * 2027); payment webhooks are left alone.
 */
class HideSupplierCodes
{
    /** @var array<int, string[]> user id => codes that user may see as they are */
    protected array $ownCodes = [];

    public function handle(Request $request, Closure $next)
    {
        if ($request->is('api/payments/webhooks/*')) {
            return $next($request);
        }

        foreach ([$request->query, $request->request] as $bag) {
            $all = $bag->all();
            if ($this->decode($all)) {
                $bag->replace($all);
            }
        }
        if ($request->isJson()) {
            $json = $request->json()->all();
            if ($this->decode($json)) {
                $request->json()->replace($json);
            }
        }

        $response = $next($request);

        $user = $request->user('sanctum');
        if ($response instanceof JsonResponse && ! self::seesRealCodes($user)) {
            $data = $response->getData(true);
            if (is_array($data)) {
                $visible = $this->codesVisibleTo($user);
                if ($this->encode($data, $visible)) {
                    $response->setData($data);
                }
            }
        }

        return $response;
    }

    /** FyndMyTrip's own back office: every real code and name. */
    public static function seesRealCodes(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF], true)) {
            return true;
        }
        if ($user->tenant?->type !== Tenant::TYPE_MASTER) {
            return false;
        }

        return $user->role === User::ROLE_STAFF_USER || $user->hasPermission('pricing.view_margin');
    }

    /**
     * Codes a user outside the back office may still see: a white-label owner's
     * (or its staff's, or anyone there allowed to see margins) own connections.
     *
     * @return string[] upper case
     */
    protected function codesVisibleTo(?User $user): array
    {
        if (! $user || $user->tenant?->type !== Tenant::TYPE_WHITE_LABEL) {
            return [];
        }
        if (! in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER], true) && ! $user->hasPermission('pricing.view_margin')) {
            return [];
        }

        return $this->ownCodes[$user->id] ??= DB::table('tenant_supplier_configs')
            ->join('suppliers', 'suppliers.id', '=', 'tenant_supplier_configs.supplier_id')
            ->where('tenant_supplier_configs.tenant_id', $user->tenant_id)
            ->whereNotNull('tenant_supplier_configs.credentials_encrypted')
            ->pluck('suppliers.code')
            ->map(fn ($c) => strtoupper((string) $c))
            ->all();
    }

    /** Stand-in codes in a request back to real codes. Returns whether anything changed. */
    protected function decode(array &$data): bool
    {
        $changed = false;
        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $changed = $this->decode($value) || $changed;
            } elseif (self::isCodeKey($key) && is_string($value) && SupplierAlias::isAlias($value)) {
                $real = SupplierAlias::decode($value);
                if ($real !== null) {
                    $value = $real;
                    $changed = true;
                }
            }
        }

        return $changed;
    }

    /**
     * Real codes, names and brand words in a response to stand-ins.
     * Returns whether anything changed.
     *
     * @param  string[]  $visible  codes this user may see as they are
     */
    protected function encode(array &$data, array $visible): bool
    {
        $changed = false;
        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $changed = $this->encode($value, $visible) || $changed;

                continue;
            }
            if (! is_string($value) || $value === '') {
                continue;
            }
            if (self::isCodeKey($key)) {
                $swap = $this->standIn((string) $key, $value, $visible);
                if ($swap !== null) {
                    $value = $swap;
                    $changed = true;

                    continue;
                }
            }
            $clean = self::scrubText($value);
            if ($clean !== $value) {
                $value = $clean;
                $changed = true;
            }
        }

        return $changed;
    }

    /** The stand-in for a value that is a supplier's code or name, or null to leave it. */
    protected function standIn(string $key, string $value, array $visible): ?string
    {
        if (SupplierAlias::isPublic($value) || SupplierAlias::isAlias($value)) {
            return null;
        }
        $upper = strtoupper($value);
        if (in_array($upper, $visible, true)) {
            return null;
        }
        $codes = SupplierAlias::knownCodes();
        if (isset($codes[$upper])) {
            return $codes[$upper];
        }
        $names = SupplierAlias::knownNames();
        $lower = mb_strtolower(trim($value));
        if (isset($names[$lower])) {
            return $names[$lower];
        }
        // Under supplier_code every value is a code, on file or not (as before Jan 2027).
        // Under supplier / supplier_name only a value that looks like a code.
        if ($key === 'supplier_code' || str_ends_with($key, '_supplier_code') || preg_match('/^[A-Z][A-Z0-9_]{1,39}$/', $value)) {
            return SupplierAlias::encode($value);
        }

        return null;
    }

    public static function isCodeKey(int|string $key): bool
    {
        if (! is_string($key)) {
            return false;
        }

        return in_array($key, ['supplier_code', 'supplier', 'supplier_name'], true) || str_ends_with($key, '_supplier_code');
    }

    /** Supplier brand words in free text become "our supplier". */
    public static function scrubText(string $text): string
    {
        $patterns = (array) config('security.supplier_brand_words', []);
        if (! $patterns) {
            return $text;
        }

        return (string) preg_replace($patterns, 'our supplier', $text);
    }
}
