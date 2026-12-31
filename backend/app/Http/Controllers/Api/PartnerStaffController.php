<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Domains\Auth\Support\PartnerStaffRoles;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff roles and limits, page /partner-staff (gaps-4).
 *   GET /partner-staff?tenant_id=…          the account's logins with their role, bookings scope, daily limit and today's use
 *   PUT /partner-staff/{user}               {sub_role, bookings_scope, daily_booking_limit}
 *
 * Who: a partner admin (agent, sub-agent, white-label admin) for its own account,
 * FyndMyTrip staff for any account; both need "Add and edit users". A role never
 * gives a right the acting admin doesn't have, and nobody changes their own.
 */
class PartnerStaffController extends Controller
{
    public function index(Request $request)
    {
        $acting = $request->user();
        $tenant = $this->tenant($request, $acting);
        $users = User::query()->where('tenant_id', $tenant->id)->where('role', '!=', User::ROLE_CUSTOMER)->orderBy('name')->get();
        $used = \App\Domains\Booking\Models\Booking::withoutTenantScope()->whereIn('created_by_user_id', $users->pluck('id'))
            ->whereDate('created_at', now()->toDateString())->whereNotIn('status', \App\Providers\PartnerStaffServiceProvider::NOT_COUNTED)
            ->selectRaw('created_by_user_id, SUM(gross_amount) as total')->groupBy('created_by_user_id')->pluck('total', 'created_by_user_id');

        return response()->json(['data' => $users->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'status' => $u->status,
            'sub_role' => $u->sub_role, 'bookings_scope' => $u->bookings_scope ?: 'all',
            'daily_booking_limit' => $u->daily_booking_limit !== null ? (string) $u->daily_booking_limit : null,
            'booked_today' => number_format((float) ($used[$u->id] ?? 0), 2, '.', ''), 'is_you' => $u->id === $acting->id,
        ]), 'meta' => ['account' => $tenant->name, 'tenant_id' => $tenant->id, 'roles' => PartnerStaffRoles::view()]]);
    }

    public function update(Request $request, User $user)
    {
        $acting = $request->user();
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $this->authorizeFor($acting, $tenant);
        abort_if($acting->id === $user->id, 403, 'You cannot change your own role or limits. Ask another admin.');
        abort_if($user->isPlatformStaff() || $user->role === User::ROLE_CUSTOMER, 422, 'Staff roles are for a partner\'s own logins.');
        $data = $request->validate([
            'sub_role' => ['nullable', Rule::in(array_keys(PartnerStaffRoles::ROLES))],
            'bookings_scope' => ['nullable', 'in:all,own'],
            'daily_booking_limit' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
        ]);

        $changes = [];
        if (array_key_exists('sub_role', $data)) {
            if ($data['sub_role']) {
                [, , $grant, $revoke, $scope] = PartnerStaffRoles::ROLES[$data['sub_role']];
                $grant = array_values(array_filter($grant, fn ($p) => $acting->hasPermission($p))); // never more than the admin has
                $user->permission_overrides = ['grant' => $grant, 'revoke' => array_values(array_diff($revoke, $grant))];
                $user->bookings_scope = $scope;
            }
            $user->sub_role = $data['sub_role'];
            $changes['sub_role'] = $data['sub_role'];
        }
        if (! empty($data['bookings_scope'])) {
            $user->bookings_scope = $data['bookings_scope'];
            $changes['bookings_scope'] = $data['bookings_scope'];
        }
        if (array_key_exists('daily_booking_limit', $data)) {
            $user->daily_booking_limit = $data['daily_booking_limit'] !== null && (float) $data['daily_booking_limit'] > 0 ? $data['daily_booking_limit'] : null;
            $changes['daily_booking_limit'] = $user->daily_booking_limit;
        }
        $user->save();
        SecurityEvents::record('partner_staff_changed', ['label' => $user->email, 'changes' => $changes, 'by' => $acting->email], $acting->id, $tenant->id);

        return response()->json(['message' => 'Saved.', 'data' => ['id' => $user->id, 'sub_role' => $user->sub_role, 'bookings_scope' => $user->bookings_scope,
            'daily_booking_limit' => $user->daily_booking_limit !== null ? (string) $user->daily_booking_limit : null, 'permission_overrides' => $user->permission_overrides]]);
    }

    protected function tenant(Request $request, User $acting): Tenant
    {
        $tenant = $acting->isPlatformStaff() && $request->filled('tenant_id') ? Tenant::query()->findOrFail($request->integer('tenant_id')) : $acting->tenant;
        abort_if(! $tenant || $tenant->type === Tenant::TYPE_MASTER, 422, 'Pick a partner account.');
        $this->authorizeFor($acting, $tenant);

        return $tenant;
    }

    protected function authorizeFor(User $acting, Tenant $tenant): void
    {
        abort_unless($acting->hasPermission('tenant.manage_users'), 403, 'Missing required permission: tenant.manage_users');
        abort_unless($acting->isPlatformStaff() || ((int) $acting->tenant_id === (int) $tenant->id
            && in_array($acting->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT], true)), 403, 'You can only manage your own account\'s logins.');
    }
}
