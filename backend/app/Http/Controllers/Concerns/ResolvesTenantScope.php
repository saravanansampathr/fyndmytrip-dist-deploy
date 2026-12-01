<?php

namespace App\Http\Controllers\Concerns;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Which accounts a signed-in user may report on: platform staff see every
 * account (or one they pick with ?tenant_id, plus everything under it);
 * everyone else sees their own account and the accounts below it.
 * Returns null for "every account". Same rules as ReportsController.
 */
trait ResolvesTenantScope
{
    protected function scopeTenantIds(Request $request, User $user): ?array
    {
        $svc = app(TenantService::class);
        $requested = $request->filled('tenant_id') ? $request->integer('tenant_id') : null;

        if ($user->isPlatformStaff()) {
            return $requested === null ? null : $svc->getDescendantIdsRobust(Tenant::query()->findOrFail($requested));
        }

        abort_if(! $user->tenant_id, 403, 'Your login is not linked to an account.');
        $own = $svc->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id));
        if ($requested === null) {
            return $own;
        }
        abort_unless(in_array($requested, $own, true), 403, 'That account is outside your own.');

        return $svc->getDescendantIdsRobust(Tenant::query()->findOrFail($requested));
    }
}
