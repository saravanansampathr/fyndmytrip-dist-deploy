<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Domains\PartnerFinance\Services\LowBalanceAlertService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Partner dashboard extras (gaps-1):
 *   GET /partner-dashboard/extras              low balance status + the partner's account manager
 *   PUT /wallet/low-balance-alert {below}      the partner's own alert level (null or 0 = off)
 *   PUT /tenants/{tenant}/account-manager      FyndMyTrip staff: who looks after this partner {user_id|null}
 *
 * The account manager is the nearest one set on the partner's account or an
 * account above it, so agents of a white-label see the white-label's manager.
 */
class PartnerDashboardController extends Controller
{
    use Concerns;

    public function __construct(protected LowBalanceAlertService $alerts) {}

    public function extras(Request $request)
    {
        $user = $request->user();
        abort_if($user->role === User::ROLE_CUSTOMER, 403);
        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $user->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);

        return response()->json(['data' => [
            'low_balance' => $user->isPlatformStaff() ? null : $this->alerts->status($wallet),
            'account_manager' => $user->isPlatformStaff() ? null : $this->managerFor($user->tenant),
        ]]);
    }

    public function setLowBalance(Request $request)
    {
        $user = $request->user();
        abort_if($user->isPlatformStaff() || $user->role === User::ROLE_CUSTOMER, 403, 'Low balance alerts are for partner wallets.');
        $data = $request->validate(['below' => ['nullable', 'numeric', 'min:0', 'max:100000000']]);
        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $user->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);
        $below = isset($data['below']) && (float) $data['below'] > 0 ? $data['below'] : null;
        $wallet->forceFill(['low_balance_alert_below' => $below, 'low_balance_alerted_at' => null])->save();

        return response()->json(['message' => $below ? 'Saved. We alert you when the money you can spend goes below this.' : 'Low balance alert switched off.',
            'data' => $this->alerts->status($wallet->fresh())]);
    }

    public function setAccountManager(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff(), 403, 'Only FyndMyTrip staff set account managers.');
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);
        if (! empty($data['user_id'])) {
            $manager = User::query()->findOrFail($data['user_id']);
            abort_unless($manager->isPlatformStaff() && ($manager->status ?? 'active') === 'active', 422, 'Pick an active FyndMyTrip staff login.');
        }
        $tenant->forceFill(['account_manager_user_id' => $data['user_id'] ?? null])->save();
        \App\Support\Security\SecurityEvents::record('account_manager_set', ['label' => $tenant->name, 'tenant_id' => $tenant->id, 'manager_id' => $data['user_id'] ?? null, 'by' => $user->email], $user->id, $tenant->id);

        return response()->json(['message' => 'Saved.', 'data' => $this->managerFor($tenant->fresh())]);
    }

    /** Staff who may be picked as an account manager. */
    public function managers(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);

        return response()->json([
            'data' => User::query()->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF])->where('status', User::STATUS_ACTIVE)
                ->orderBy('name')->get(['id', 'name', 'email']),
            'accounts' => Tenant::query()->where('type', '!=', Tenant::TYPE_MASTER)
                ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%'))
                ->orderBy('name')->limit(300)->get(['id', 'name', 'type', 'account_manager_user_id']),
        ]);
    }

    protected function managerFor(?Tenant $tenant): ?array
    {
        $seen = 0;
        while ($tenant && $seen++ < 10) {
            if ($tenant->account_manager_user_id && ($m = User::query()->find($tenant->account_manager_user_id))) {
                return ['name' => $m->name, 'email' => $m->email, 'phone' => $m->phone ?? null];
            }
            $tenant = $tenant->parent;
        }

        return null;
    }
}
