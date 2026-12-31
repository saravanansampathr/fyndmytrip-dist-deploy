<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Services\BrandedMail;
use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The missing piece flagged in the backlog: TenantController::store()
 * creates a Tenant row, but nothing ever created the login user(s) for it
 * — before this controller, the only way was an `artisan tinker` one-off
 * (see AuthController::register()'s docblock, which claims "Agent/Sub-Agent/
 * Staff accounts are created via TenantController's nested user endpoints" —
 * that comment was aspirational until now). No email/SMS gateway is wired
 * up yet (NotificationGatewayConfigController exists but nothing sends
 * through it), so a newly created or reset password is returned once in
 * the API response for the admin to hand to the new user directly, rather
 * than emailed.
 */
class TenantUserController extends Controller
{
    use ListsRecords;

    public function __construct(protected TenantService $tenantService) {}

    public function index(Request $request, Tenant $tenant)
    {
        $this->authorizeManage($request->user(), $tenant);

        $users = User::query()
            ->where('tenant_id', $tenant->id)
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')));
        $this->applyListFilters($users, $request, ['search' => ['name', 'email', 'phone']]);
        $users = $users->orderBy('name')
            ->paginate($this->listPerPage($request));

        return UserResource::collection($users);
    }

    public function store(Request $request, Tenant $tenant)
    {
        $this->authorizeManage($request->user(), $tenant);

        $allowedRoles = User::assignableRolesFor($tenant->type);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'email' => [
                'required', 'email', 'max:191',
                Rule::unique('users')->where('tenant_id', $tenant->id),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'role' => ['required', 'in:'.implode(',', $allowedRoles)],
        ]);
        $this->guardPlatformRole($request->user(), $data['role']);
        // A partner admin confirms a new login with a code sent to its own email (gaps-4, like TripJack).
        if ($pending = $this->confirmAddWithCode($request)) {
            return $pending;
        }

        $temporaryPassword = Str::password(12);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password_hash' => Hash::make($temporaryPassword),
            'role' => $data['role'],
            'status' => User::STATUS_ACTIVE,
        ]);

        return response()->json([
            'data' => new UserResource($user),
            // Shown once — never re-derivable, not stored anywhere in
            // plaintext. The frontend surfaces this in a one-time "copy
            // this and share it with the user" banner.
            'temporary_password' => $temporaryPassword,
        ], 201);
    }

    public function update(Request $request, Tenant $tenant, User $user)
    {
        $acting = $request->user();
        $this->authorizeManage($acting, $tenant);
        abort_if($user->tenant_id !== $tenant->id, 404);
        $this->guardTarget($acting, $user);

        $allowedRoles = User::assignableRolesFor($tenant->type);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'email' => [
                'sometimes', 'nullable', 'email', 'max:191',
                Rule::unique('users')->where('tenant_id', $tenant->id)->ignore($user->id),
            ],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'role' => ['sometimes', 'required', 'in:'.implode(',', $allowedRoles)],
            'status' => ['sometimes', 'required', 'in:'.implode(',', [
                User::STATUS_INVITED, User::STATUS_ACTIVE, User::STATUS_SUSPENDED, User::STATUS_DEACTIVATED,
            ])],
        ]);
        if (isset($data['role'])) {
            $this->guardPlatformRole($acting, $data['role']);
            // No promoting someone to your own level or above.
            abort_if(! $acting->isPlatformStaff() && $data['role'] !== $user->role && self::rank($data['role']) >= self::rank($acting->role), 403, 'You can only give roles lower than your own.');
        }
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            $this->guardCredentials($acting, $user);
        }
        // Nobody changes their own role or status here: no promoting yourself,
        // and no locking yourself out by accident.
        abort_if($acting->id === $user->id && (
            (isset($data['role']) && $data['role'] !== $user->role)
            || (isset($data['status']) && $data['status'] !== $user->status)
        ), 403, 'You cannot change your own role or status. Ask another admin.');

        $before = $user->only(['role', 'status', 'email']);
        $user->update($data);
        $this->recordChange($acting, $user, 'admin_user_changed', ['before' => $before, 'after' => $user->only(['role', 'status', 'email'])]);

        return response()->json(['data' => new UserResource($user->fresh())]);
    }

    /**
     * Admin-triggered reset — sets a fresh temporary password immediately
     * rather than emailing a code (mirrors why store() returns one too).
     */
    public function resetPassword(Request $request, Tenant $tenant, User $user)
    {
        $acting = $request->user();
        $this->authorizeManage($acting, $tenant);
        abort_if($user->tenant_id !== $tenant->id, 404);
        $this->guardTarget($acting, $user);
        $this->guardCredentials($acting, $user);

        $temporaryPassword = Str::password(12);
        $user->forceFill(['password_hash' => Hash::make($temporaryPassword)])->save();
        $user->tokens()->delete();
        $this->recordChange($acting, $user, 'admin_reset_password');
        if ($acting->id !== $user->id) {
            $this->tellUser($user, 'Your password was reset', $acting);
        }

        return response()->json([
            'message' => 'Password reset.',
            'temporary_password' => $temporaryPassword,
        ]);
    }

    /**
     * Extra rights for one user on top of their role, or rights taken
     * away (e.g. an "accounts only" staff user: no booking.create, plus
     * wallet.view). You can only hand out rights you hold yourself.
     */
    public function rights(Request $request, Tenant $tenant, User $user)
    {
        $acting = $request->user();
        $this->authorizeManage($acting, $tenant);
        abort_if($user->tenant_id !== $tenant->id, 404);
        $this->guardTarget($acting, $user);
        $all = \App\Http\Controllers\Api\RolesController::allKeys();
        $data = $request->validate([
            'grant' => ['present', 'array'], 'grant.*' => ['string', \Illuminate\Validation\Rule::in($all)],
            'revoke' => ['present', 'array'], 'revoke.*' => ['string', \Illuminate\Validation\Rule::in($all)],
        ]);
        foreach ($data['grant'] as $p) {
            abort_unless($acting->hasPermission($p), 422, "You can't give a right you don't have yourself ({$p}).");
        }
        abort_if($acting->id === $user->id && $data['grant'] !== [], 403, 'You cannot give yourself extra rights. Ask another admin.');
        $user->forceFill(['permission_overrides' => (array_filter($data) ?: null) ? ['grant' => array_values(array_unique($data['grant'])), 'revoke' => array_values(array_unique($data['revoke']))] : null])->save();
        $this->recordChange($acting, $user, 'admin_user_rights', ['grant' => $data['grant'], 'revoke' => $data['revoke']]);

        return response()->json(['data' => ['id' => $user->id, 'permission_overrides' => $user->permission_overrides, 'catalogue' => config('permissions')]]);
    }

    /** Turn off two-factor login for a user who lost their phone. */
    public function resetTwoFactor(Request $request, Tenant $tenant, User $user)
    {
        $acting = $request->user();
        $this->authorizeManage($acting, $tenant);
        abort_if($user->tenant_id !== $tenant->id, 404);
        $this->guardTarget($acting, $user);
        $this->guardCredentials($acting, $user);

        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $user->tokens()->delete();
        $this->recordChange($acting, $user, 'admin_reset_2fa');
        if ($acting->id !== $user->id) {
            $this->tellUser($user, 'Two-factor login was turned off on your account', $acting);
        }

        return response()->json(['message' => 'Two-factor login turned off. The user can set it up again after signing in.']);
    }

    /**
     * Super admin and staff logins control every account and all the money,
     * so only a super admin may create one, change one, reset its password or
     * two-factor login, or give it rights. Without this a staff login could
     * reset a super admin's password, read the new one from the answer and
     * sign in as them, or simply make itself a super admin.
     */
    protected function guardTarget(User $acting, User $target): void
    {
        abort_if($target->isPlatformStaff() && ! $acting->isSuperAdmin(), 403, 'Only a super admin can change a super admin or staff login.');
        // Inside one account, only a higher role changes another login: an agent
        // cannot reset a fellow agent's password and sign in as them.
        if (! $acting->isPlatformStaff() && $acting->id !== $target->id && $acting->tenant_id === $target->tenant_id) {
            abort_unless(self::rank($acting->role) > self::rank($target->role), 403, 'You can only change logins with a lower role than yours. Ask your account\'s main admin.');
        }
    }

    /**
     * Passwords, two-factor and sign-in email of travellers (customer logins)
     * belong to the traveller: a partner resetting them could sign in as the
     * traveller and use their wallet, saved passports and bookings. Travellers
     * use Forgot password; FyndMyTrip staff can still help.
     */
    protected function guardCredentials(User $acting, User $target): void
    {
        abort_if($target->role === User::ROLE_CUSTOMER && ! $acting->isPlatformStaff() && $acting->id !== $target->id, 403,
            'Travellers reset their own password with Forgot password. FyndMyTrip support can help if they are locked out.');
    }

    protected static function rank(string $role): int
    {
        return [
            User::ROLE_SUPER_ADMIN => 100, User::ROLE_STAFF => 90, User::ROLE_PARTNER_ADMIN => 50, User::ROLE_AGENT => 40,
            User::ROLE_API_USER => 30, User::ROLE_SUB_AGENT => 20, User::ROLE_STAFF_USER => 20, User::ROLE_CUSTOMER => 10,
        ][$role] ?? 0;
    }

    /** The login hears about an admin change to its password or two-factor (a takeover can't stay silent). */
    protected function tellUser(User $target, string $what, User $acting): void
    {
        if (! $target->email) {
            return;
        }
        try {
            $brandName = \App\Support\TenantMailBranding::brandName($target->tenant);
            BrandedMail::send($target->email, 'Your login was changed',
                "Hello {$target->name},\n\n{$what} by an administrator of your account ({$acting->name}) on ".now()->format('j M Y, g:i A')." (server time).\n\nIf you did not ask for this, contact your account administrator or {$brandName} support straight away.",
                $target->tenant, ['event' => 'login_changed']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Could not email login change notice', ['user_id' => $target->id, 'error' => $e->getMessage()]);
        }
    }

    protected function guardPlatformRole(User $acting, string $role): void
    {
        abort_if(in_array($role, [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF], true) && ! $acting->isSuperAdmin(), 403, 'Only a super admin can create or promote super admin and staff logins.');
    }

    /** Admin changes to logins go to the security trail (Change history). */
    protected function recordChange(User $acting, User $target, string $event, array $extra = []): void
    {
        \App\Support\Security\SecurityEvents::record($event, ['email' => $target->email, 'target_user_id' => $target->id, 'by' => $acting->email] + $extra, $acting->id, $target->tenant_id);
    }

    /**
     * Gate: the acting user must hold tenant.manage_users. Platform staff
     * (Super Admin/Staff) may manage any tenant's users, same as every
     * other admin screen in this codebase (e.g.
     * PaymentMethodRouteController::authorizeAccess()) — TenantsPage lists
     * every tenant to them via ?parent_id=, so they must be able to act on
     * whichever one they're looking at. Everyone else may manage their own
     * tenant, or a tenant in the subtree below it.
     */
    /**
     * Partner admins (not FyndMyTrip staff) add a login only with the 6-digit code emailed
     * to their own address. First call: the code is sent and the answer is 422 with
     * verification_code_required. Second call: the same request with verification_code.
     * Admin settings → security.partner_user_add_code switches it off.
     */
    protected function confirmAddWithCode(Request $request): ?\Illuminate\Http\JsonResponse
    {
        $acting = $request->user();
        if ($acting->isPlatformStaff() || ! app(\App\Domains\Settings\Services\SettingsService::class)->value('security', 'partner_user_add_code', true)) {
            return null;
        }
        $key = 'add-user-code:'.$acting->id;
        $code = trim((string) $request->input('verification_code', ''));
        $saved = \Illuminate\Support\Facades\Cache::get($key);
        if ($code !== '' && is_array($saved)) {
            if (($saved['tries'] ?? 0) >= 5) {
                \Illuminate\Support\Facades\Cache::forget($key);

                return response()->json(['message' => 'Too many wrong codes. Ask for a new one.', 'verification_code_required' => true], 422);
            }
            if (hash_equals((string) $saved['hash'], hash('sha256', $code.'|'.$acting->id))) {
                \Illuminate\Support\Facades\Cache::forget($key);

                return null;
            }
            \Illuminate\Support\Facades\Cache::put($key, ['hash' => $saved['hash'], 'tries' => ($saved['tries'] ?? 0) + 1], now()->addMinutes(10));

            return response()->json(['message' => 'That code is not right. Check the latest email and try again.', 'verification_code_required' => true], 422);
        }
        $new = (string) random_int(100000, 999999);
        \Illuminate\Support\Facades\Cache::put($key, ['hash' => hash('sha256', $new.'|'.$acting->id), 'tries' => 0], now()->addMinutes(10));
        try {
            \App\Domains\Notifications\Services\BrandedMail::send($acting->email, "{$new} is your code to add a login",
                "Hello {$acting->name},\n\nUse {$new} to add {$request->input('email')} as a login on your account. The code works for 10 minutes.\n\nIf you did not try to add a login, change your password now.",
                $acting->tenant?->parent ?? $acting->tenant);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'We emailed a 6-digit code to '.$acting->email.'. Enter it to add this login.', 'verification_code_required' => true], 422);
    }

    protected function authorizeManage(User $actingUser, Tenant $tenant): void
    {
        if (! $actingUser->hasPermission('tenant.manage_users')) {
            abort(403, 'Missing required permission: tenant.manage_users');
        }

        if ($actingUser->isPlatformStaff() || $actingUser->tenant_id === $tenant->id) {
            return;
        }

        $ownTenant = Tenant::query()->findOrFail($actingUser->tenant_id);

        abort_unless(
            $this->isWithinHierarchy($ownTenant, $tenant),
            403,
            'You cannot manage users for a tenant outside your own hierarchy.',
        );
    }

    /**
     * Whether $tenant sits at or below $ownTenant in the hierarchy.
     * TenantHierarchyClosure rows only exist for tenants created through
     * TenantService::createTenant() — a tenant seeded directly (as every
     * demo tenant in this environment was) has none, so getDescendantIds()
     * alone under-reports. Walking parent_tenant_id directly is the
     * fallback that works regardless of how the tenant was created.
     */
    protected function isWithinHierarchy(Tenant $ownTenant, Tenant $tenant): bool
    {
        if (in_array($tenant->id, $this->tenantService->getDescendantIds($ownTenant), true)) {
            return true;
        }

        $node = $tenant;

        for ($i = 0; $i < 25 && $node->parent_tenant_id; $i++) {
            if ($node->parent_tenant_id === $ownTenant->id) {
                return true;
            }

            $node = Tenant::query()->find($node->parent_tenant_id);

            if (! $node) {
                break;
            }
        }

        return false;
    }
}
