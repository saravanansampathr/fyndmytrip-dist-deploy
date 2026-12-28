<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\SupplierAlias;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Which suppliers FyndMyTrip buys from is business information, so guests,
 * travellers and agents see a stand-in code instead of the supplier's real
 * code (TBO, TRIPJACK, AKBAR...). The stand-in comes back on hold, price check
 * and seat map requests and is turned back into the real code here, before any
 * controller reads it, so bookings work exactly as before.
 *
 * The platform's own staff, white-label owners (who run their own suppliers)
 * and anyone allowed to see margins keep the real codes. OWN_INVENTORY stays
 * as it is: it says nothing about suppliers and the website shows a badge for it.
 * The partner API (its own contract) and payment webhooks are left alone.
 */
class HideSupplierCodes
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('api/partner/v1/*') || $request->is('api/payments/webhooks/*')) {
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

        if ($response instanceof JsonResponse && ! $this->seesRealCodes($request->user('sanctum'))) {
            $data = $response->getData(true);
            if (is_array($data) && $this->encode($data)) {
                $response->setData($data);
            }
        }

        return $response;
    }

    public static function seesRealCodes(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN], true)) {
            return true;
        }
        if ($user->role === User::ROLE_STAFF_USER && in_array($user->tenant?->type, [\App\Domains\Tenancy\Models\Tenant::TYPE_MASTER, \App\Domains\Tenancy\Models\Tenant::TYPE_WHITE_LABEL], true)) {
            return true;
        }

        return $user->hasPermission('pricing.view_margin');
    }

    /** Stand-in codes in a request back to real codes. Returns whether anything changed. */
    protected function decode(array &$data): bool
    {
        $changed = false;
        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $changed = $this->decode($value) || $changed;
            } elseif ($key === 'supplier_code' && is_string($value) && SupplierAlias::isAlias($value)) {
                $real = SupplierAlias::decode($value);
                if ($real !== null) {
                    $value = $real;
                    $changed = true;
                }
            }
        }

        return $changed;
    }

    /** Real codes in a response to stand-ins. Returns whether anything changed. */
    protected function encode(array &$data): bool
    {
        $changed = false;
        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                $changed = $this->encode($value) || $changed;
            } elseif ($key === 'supplier_code' && is_string($value) && $value !== '' && ! SupplierAlias::isPublic($value) && ! SupplierAlias::isAlias($value)) {
                $value = SupplierAlias::encode($value);
                $changed = true;
            }
        }

        return $changed;
    }
}
