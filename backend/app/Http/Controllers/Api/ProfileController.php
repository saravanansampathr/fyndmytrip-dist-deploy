<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\InventoryAccessService;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\SafeText;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Profile pages (Dec 28 2026). From Saravanan: "when I am clicking the name on the pax, agent,
 * tenant, whitelabel whoever it is need to open their profile view page and keep the edit option
 * there also and any services enable or disable or add/edit/delete too if needed".
 *
 * One read endpoint per kind of profile gathers everything the page shows, so the page needs one
 * call. Changes reuse the screens' own guarded endpoints where they exist:
 *   - account services and suspend/activate: PUT /admin/accounts/{tenant}
 *   - a login's name, email, phone, role, status: PUT /tenants/{tenant}/users/{user}
 *   - add a login to an account: POST /tenants/{tenant}/users
 * and this controller adds what was missing: edit an account's details, edit a traveller on a
 * booking that is not issued yet, and delete an account or login that has no bookings and no money.
 * Anything with bookings or money is suspended instead, so no money or history is lost.
 */
class ProfileController extends Controller
{
    /** Accounts whose details can be edited here. */
    protected const ACCOUNT_FIELDS = ['name', 'legal_name', 'support_email', 'support_phone', 'business_address', 'business_registration_no', 'pan'];

    /** A traveller's details can change only before the ticket or voucher is issued. */
    protected const PAX_EDITABLE = [Booking::STATUS_CART, Booking::STATUS_HELD];

    public function __construct(protected InventoryAccessService $access, protected TenantService $tenants) {}

    // ---------------------------------------------------------------- accounts

    public function account(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        $this->authorizeAccountView($user, $tenant);

        $wallets = DB::table('wallets')->where('tenant_id', $tenant->id)->where('owner_type', 'user');
        $bookings = fn () => DB::table('bookings')->whereNull('deleted_at')->whereNotIn('status', ['cart', 'failed'])
            ->where(fn ($w) => $w->where('tenant_id', $tenant->id)->orWhere('agent_tenant_id', $tenant->id));
        $users = User::query()->where('tenant_id', $tenant->id)->where('is_guest', false)->orderBy('name')->limit(100)
            ->get(['id', 'name', 'email', 'phone', 'role', 'status', 'last_login_at']);

        return response()->json(['data' => [
            'kind' => 'account',
            'id' => $tenant->id,
            'name' => $tenant->name,
            'type' => $tenant->type,
            'status' => $tenant->status,
            'details' => $tenant->only(self::ACCOUNT_FIELDS) + [
                'subdomain' => $tenant->subdomain,
                'custom_domain' => $tenant->custom_domain,
                'created_at' => $tenant->created_at?->toDateString(),
            ],
            'parent' => $tenant->parent ? ['id' => $tenant->parent->id, 'name' => $tenant->parent->name, 'type' => $tenant->parent->type] : null,
            'money' => [
                'balance' => (float) (clone $wallets)->sum('balance'),
                'credit_limit' => (float) (clone $wallets)->sum('credit_limit'),
                'credit_used' => (float) (clone $wallets)->where('balance', '<', 0)->sum(DB::raw('-balance')),
            ],
            'bookings' => [
                'count' => $bookings()->count(),
                'recent' => $bookings()->orderByDesc('id')->limit(5)->get(['id', 'booking_code', 'module', 'status', 'total_amount', 'currency', 'created_at']),
            ],
            'services' => [
                'all' => Tenant::ALL_MODULES,
                'on' => $tenant->enabled_modules ?: Tenant::ALL_MODULES,
            ],
            'users' => $users,
            'roles' => User::assignableRolesFor($tenant->type),
            'sub_accounts' => Tenant::query()->where('parent_tenant_id', $tenant->id)->orderBy('name')->get(['id', 'name', 'type', 'status']),
            'can' => [
                'edit' => $tenant->type !== Tenant::TYPE_MASTER && $this->access->canManage($user, $tenant),
                'manage_users' => $user->hasPermission('tenant.manage_users'),
                'delete' => $tenant->type !== Tenant::TYPE_MASTER && $this->access->canManage($user, $tenant) && $user->isPlatformStaff(),
            ],
        ]]);
    }

    public function updateAccount(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        abort_if($tenant->type === Tenant::TYPE_MASTER, 403, "FyndMyTrip's own details are changed in Admin settings > Company details.");
        abort_unless($this->access->canManage($user, $tenant), 403, 'You cannot change this account.');

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:191', SafeText::NAME],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255', SafeText::NAME],
            'support_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'support_phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+\-() ]*$/'],
            'business_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'business_registration_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'pan' => ['sometimes', 'nullable', 'string', 'size:10', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
        ]);
        if (isset($data['pan'])) {
            $data['pan'] = strtoupper($data['pan']);
        }
        // GSTIN, PAN and legal name (gaps-4, like TripJack): a GSTIN must be a real one and carry
        // the account's PAN; once the business is verified they are locked for the partner,
        // because invoices, TDS and GST claims are issued in those details.
        if (! empty($data['business_registration_no']) && strtoupper(preg_replace('/\s+/', '', (string) $data['business_registration_no'])) !== strtoupper((string) $tenant->business_registration_no)) {
            $gstin = \App\Domains\Booking\Services\GstService::gstin($data['business_registration_no']);
            abort_unless($gstin, 422, 'That GSTIN does not look right: 15 characters, like 33ABCDE1234F1Z5.');
            $data['business_registration_no'] = $gstin;
            $pan = $data['pan'] ?? $tenant->pan;
            abort_if($pan && substr($gstin, 2, 10) !== strtoupper((string) $pan), 422, 'The GSTIN must carry the account\'s PAN ('.strtoupper((string) $pan).').');
        }
        if (! $user->isPlatformStaff() && data_get($tenant->config, 'signup.kyc', 'verified') === 'verified') {
            foreach (['business_registration_no' => 'GSTIN', 'pan' => 'PAN', 'legal_name' => 'legal name'] as $field => $label) {
                if (array_key_exists($field, $data) && (string) $tenant->{$field} !== '' && strtoupper((string) $data[$field]) !== strtoupper((string) $tenant->{$field})) {
                    abort(422, "Your {$label} is locked after verification. Raise a support ticket with the new certificate to change it.");
                }
            }
        }

        $before = $tenant->only(array_keys($data));
        $tenant->fill($data)->save();
        SecurityEvents::record('account_details_changed', ['account' => $tenant->name, 'fields' => array_keys(array_diff_assoc(array_map('strval', $data), array_map('strval', $before))), 'by' => $user->email], $user->id, $tenant->id);

        return $this->account($request, $tenant->fresh());
    }

    /** Deletes an account that never booked, holds no money and has no accounts or logins in use below it. */
    public function deleteAccount(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        abort_if($tenant->type === Tenant::TYPE_MASTER, 403, 'FyndMyTrip itself cannot be deleted.');
        abort_unless($user->isPlatformStaff() && $this->access->canManage($user, $tenant), 403, 'Only FyndMyTrip admins can delete an account.');
        $request->validate(['confirm_name' => ['required', 'string']]);
        abort_unless(trim((string) $request->input('confirm_name')) === $tenant->name, 422, 'Type the account name exactly to delete it.');

        $why = $this->accountInUse($tenant);
        if ($why) {
            return response()->json(['message' => "This account can't be deleted because it $why. Suspend it instead, so its history and money stay safe."], 422);
        }

        DB::transaction(function () use ($tenant) {
            User::query()->where('tenant_id', $tenant->id)->get()->each->delete();
            $tenant->status = Tenant::STATUS_CLOSED;
            $tenant->save();
            $tenant->delete();
        });
        SecurityEvents::record('account_deleted', ['account' => $tenant->name, 'by' => $user->email], $user->id, $tenant->id);

        return response()->json(['data' => ['deleted' => true]]);
    }

    protected function accountInUse(Tenant $tenant): ?string
    {
        if (DB::table('bookings')->where(fn ($w) => $w->where('tenant_id', $tenant->id)->orWhere('agent_tenant_id', $tenant->id))->exists()) {
            return 'has bookings';
        }
        if (DB::table('wallets')->where('tenant_id', $tenant->id)->where(fn ($w) => $w->where('balance', '!=', 0)->orWhere('credit_limit', '>', 0))->exists()) {
            return 'has money or credit in its wallets';
        }
        if (Tenant::query()->where('parent_tenant_id', $tenant->id)->exists()) {
            return 'has accounts below it';
        }

        return null;
    }

    // ------------------------------------------------------------------ logins

    public function user(Request $request, User $target)
    {
        $acting = $request->user();
        $this->authorizeUserView($acting, $target);

        $wallet = DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $target->id)->first(['balance', 'credit_limit', 'currency']);
        $bookings = fn () => DB::table('bookings')->whereNull('deleted_at')->whereNotIn('status', ['cart', 'failed'])->where('created_by_user_id', $target->id);
        $tenant = $target->tenant;

        return response()->json(['data' => [
            'kind' => 'user',
            'id' => $target->id,
            'name' => $target->name,
            'role' => $target->role,
            'status' => $target->status,
            'details' => [
                'email' => $target->email,
                'phone' => $target->phone,
                'created_at' => $target->created_at?->toDateString(),
                'last_login_at' => $target->last_login_at?->toIso8601String(),
                'two_factor' => (bool) $target->two_factor_confirmed_at,
            ],
            'account' => $tenant ? ['id' => $tenant->id, 'name' => $tenant->name, 'type' => $tenant->type] : null,
            'money' => $wallet ? ['balance' => (float) $wallet->balance, 'credit_limit' => (float) $wallet->credit_limit, 'currency' => $wallet->currency] : null,
            'bookings' => [
                'count' => $bookings()->count(),
                'recent' => $bookings()->orderByDesc('id')->limit(5)->get(['id', 'booking_code', 'module', 'status', 'total_amount', 'currency', 'created_at']),
            ],
            'saved_travellers' => DB::table('saved_travellers')->where('user_id', $target->id)->count(),
            'roles' => $tenant ? User::assignableRolesFor($tenant->type) : [],
            'can' => [
                'edit' => $this->canManageUser($acting, $target),
                'delete' => $this->canManageUser($acting, $target) && $acting->id !== $target->id,
            ],
        ]]);
    }

    /** Deletes a login that never booked and holds no money; anything else is deactivated instead. */
    public function deleteUser(Request $request, User $target)
    {
        $acting = $request->user();
        abort_unless($this->canManageUser($acting, $target), 403, 'You cannot change this login.');
        abort_if($acting->id === $target->id, 403, 'You cannot delete your own login.');

        if (DB::table('bookings')->where('created_by_user_id', $target->id)->exists()) {
            return response()->json(['message' => "This login has bookings, so it can't be deleted. Set it to Deactivated instead, so the bookings keep their owner."], 422);
        }
        if (DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $target->id)->where(fn ($w) => $w->where('balance', '!=', 0)->orWhere('credit_limit', '>', 0))->exists()) {
            return response()->json(['message' => "This login has money or credit in its wallet, so it can't be deleted. Settle the wallet first, or deactivate the login."], 422);
        }

        $target->tokens()->delete();
        $target->delete();
        SecurityEvents::record('user_deleted', ['email' => $target->email, 'target_user_id' => $target->id, 'by' => $acting->email], $acting->id, $target->tenant_id);

        return response()->json(['data' => ['deleted' => true]]);
    }

    // -------------------------------------------------------------- travellers

    public function traveller(Request $request, BookingPassenger $passenger)
    {
        $user = $request->user();
        $booking = Booking::query()->withoutGlobalScopes()->findOrFail($passenger->booking_id);
        $this->authorizeBooking($user, $booking);

        $first = trim((string) ($passenger->first_name ?: $passenger->name));
        $last = trim((string) $passenger->last_name);
        // Other trips of the same person: same name and date of birth (passports are encrypted, so not compared).
        $others = collect();
        if ($first !== '' && $passenger->dob) {
            $others = DB::table('booking_passengers as p')->join('bookings as b', 'b.id', '=', 'p.booking_id')
                ->whereNull('b.deleted_at')->where('p.id', '!=', $passenger->id)
                ->where('p.first_name', $first)->where('p.last_name', $last)->whereDate('p.dob', $passenger->dob)
                ->when(! $user->isPlatformStaff(), fn ($q) => $q->where(fn ($w) => $w->whereIn('b.tenant_id', $this->branch($user))->orWhereIn('b.agent_tenant_id', $this->branch($user))))
                ->when($user->role === User::ROLE_CUSTOMER, fn ($q) => $q->where('b.created_by_user_id', $user->id))
                ->orderByDesc('b.id')->limit(10)
                ->get(['b.id as booking_id', 'b.booking_code', 'b.module', 'b.status', 'b.travel_date_start', 'b.created_at']);
        }
        $booker = $booking->created_by_user_id ? User::query()->withTrashed()->find($booking->created_by_user_id) : null;

        return response()->json(['data' => [
            'kind' => 'traveller',
            'id' => $passenger->id,
            'name' => trim($first.' '.$last) ?: 'Traveller',
            'details' => [
                'title' => $passenger->title,
                'first_name' => $passenger->first_name,
                'last_name' => $passenger->last_name,
                'passenger_type' => $passenger->passenger_type,
                'dob' => $passenger->dob?->toDateString(),
                'age' => $passenger->age,
                'gender' => $passenger->gender,
                'nationality' => $passenger->nationality,
                'passport_number' => $passenger->passport_number ? '••••'.substr((string) $passenger->passport_number, -4) : null,
                'passport_expiry_date' => $passenger->passport_expiry_date?->toDateString(),
                'passport_country' => $passenger->passport_country,
                'seat_number' => $passenger->seat_number,
            ],
            'booking' => ['id' => $booking->id, 'booking_code' => $booking->booking_code, 'module' => $booking->module, 'status' => $booking->status],
            'booked_by' => $booker ? ['id' => $booker->id, 'name' => $booker->name, 'role' => $booker->role] : null,
            'other_trips' => $others->values(),
            'can' => [
                'edit' => in_array($booking->status, self::PAX_EDITABLE, true),
                'edit_note' => in_array($booking->status, self::PAX_EDITABLE, true) ? null
                    : 'The ticket or voucher is already issued, so the name and documents change only through the supplier. Raise a support ticket for an amendment.',
            ],
        ]]);
    }

    public function updateTraveller(Request $request, BookingPassenger $passenger)
    {
        $user = $request->user();
        $booking = Booking::query()->withoutGlobalScopes()->findOrFail($passenger->booking_id);
        $this->authorizeBooking($user, $booking);
        abort_unless(in_array($booking->status, self::PAX_EDITABLE, true), 422, 'The ticket or voucher is already issued, so this traveller changes only through the supplier.');

        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:10'],
            'first_name' => ['sometimes', 'required', 'string', 'max:100', SafeText::NAME],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:100', SafeText::NAME],
            'dob' => ['sometimes', 'nullable', 'date', 'before:tomorrow'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:10'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:60'],
            'passport_number' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]*$/'],
            'passport_expiry_date' => ['sometimes', 'nullable', 'date', 'after:today'],
            'passport_country' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);
        $passenger->fill($data);
        if (array_key_exists('first_name', $data) || array_key_exists('last_name', $data)) {
            $passenger->name = trim(($passenger->first_name ?? '').' '.($passenger->last_name ?? ''));
        }
        $passenger->save();
        SecurityEvents::record('traveller_changed', ['booking' => $booking->booking_code, 'fields' => array_keys($data), 'by' => $user->email], $user->id, $booking->tenant_id);

        return $this->traveller($request, $passenger->fresh());
    }

    // ----------------------------------------------------------------- history

    /**
     * Full history behind a profile (owner's ask, 29 Dec 2026): ?section=
     * summary | bookings | ledger | payments | refunds | cancellations |
     * deposits | commission | api_keys, with &page= and optional &from= &to=
     * (YYYY-MM-DD). Same permission as opening the profile itself.
     */
    public function accountHistory(Request $request, Tenant $tenant)
    {
        $this->authorizeAccountView($request->user(), $tenant);
        $wallets = DB::table('wallets')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('owner_type', 'tenant')->where('owner_id', $tenant->id))
            ->orWhere(fn ($w) => $w->where('owner_type', 'user')->where('tenant_id', $tenant->id)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $this->history($request, [
            'bookings' => fn () => $this->bookingRows($request)->where(fn ($w) => $w->where('bookings.tenant_id', $tenant->id)->orWhere('bookings.agent_tenant_id', $tenant->id)),
            'wallets' => $wallets,
            'tenant' => (int) $tenant->id,
        ]);
    }

    public function userHistory(Request $request, User $target)
    {
        $this->authorizeUserView($request->user(), $target);
        $wallets = DB::table('wallets')->where('owner_type', 'user')->where('owner_id', $target->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $this->history($request, [
            'bookings' => fn () => $this->bookingRows($request)->where('bookings.created_by_user_id', $target->id),
            'wallets' => $wallets,
            'tenant' => null,
        ]);
    }

    /** A traveller's trips: this booking and others with the same name and date of birth. */
    public function travellerHistory(Request $request, BookingPassenger $passenger)
    {
        $user = $request->user();
        $booking = Booking::query()->withoutGlobalScopes()->findOrFail($passenger->booking_id);
        $this->authorizeBooking($user, $booking);
        $first = trim((string) ($passenger->first_name ?: $passenger->name));
        $last = trim((string) $passenger->last_name);
        $ids = [$booking->id];
        if ($first !== '' && $passenger->dob) {
            $ids = array_merge($ids, DB::table('booking_passengers')->where('first_name', $first)->where('last_name', $last)
                ->whereDate('dob', $passenger->dob)->pluck('booking_id')->map(fn ($id) => (int) $id)->all());
        }

        return $this->history($request, [
            'bookings' => fn () => $this->bookingRows($request)->whereIn('bookings.id', array_unique($ids))
                ->when(! $user->isPlatformStaff(), fn ($q) => $q->where(fn ($w) => $w->whereIn('bookings.tenant_id', $this->branch($user))->orWhereIn('bookings.agent_tenant_id', $this->branch($user))))
                ->when($user->role === User::ROLE_CUSTOMER, fn ($q) => $q->where('bookings.created_by_user_id', $user->id)),
            // A traveller has no wallet of their own: money sits with whoever booked.
            'wallets' => [],
            'tenant' => null,
        ]);
    }

    protected function history(Request $request, array $scope)
    {
        $data = $request->validate([
            'section' => ['sometimes', 'string', 'in:'.implode(',', \App\Domains\Reporting\Services\ProfileHistoryService::SECTIONS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $scope['from'] = $data['from'] ?? null;
        $scope['to'] = $data['to'] ?? null;

        return response()->json(['data' => app(\App\Domains\Reporting\Services\ProfileHistoryService::class)
            ->section($data['section'] ?? 'summary', $scope, $request->user(), (int) ($data['page'] ?? 1))]);
    }

    /** Bookings that took (or may take) money, within the optional date range. */
    protected function bookingRows(Request $request): \Illuminate\Database\Query\Builder
    {
        return DB::table('bookings')->whereNull('bookings.deleted_at')->whereNotIn('bookings.status', ['cart', 'failed'])
            ->when($request->query('from'), fn ($q, $d) => $q->where('bookings.created_at', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->where('bookings.created_at', '<', $d.' 23:59:59'));
    }

    // ------------------------------------------------------------ permissions

    protected function authorizeAccountView(User $user, Tenant $tenant): void
    {
        // FyndMyTrip itself: staff can look (its logins and bookings); its details live in Admin settings.
        abort_if($tenant->type === Tenant::TYPE_MASTER && ! $user->isPlatformStaff(), 404);
        abort_unless($user->hasPermission('tenant.view'), 403);
        abort_unless($user->isPlatformStaff() || ($user->role === User::ROLE_PARTNER_ADMIN && $this->access->isBelow($tenant, (int) $user->tenant_id)), 403, 'That account is outside your own.');
    }

    protected function authorizeUserView(User $acting, User $target): void
    {
        abort_unless($acting->hasPermission('tenant.manage_users'), 403);
        abort_if($target->isPlatformStaff() && ! $acting->isPlatformStaff(), 403);
        if ($acting->isPlatformStaff() || $acting->tenant_id === $target->tenant_id) {
            return;
        }
        abort_unless(in_array((int) $target->tenant_id, $this->branch($acting), true), 403, 'That login is outside your own account.');
    }

    /** Same rules as the Users screen (TenantUserController): higher role, own branch, super admin for staff. */
    protected function canManageUser(User $acting, User $target): bool
    {
        if (! $acting->hasPermission('tenant.manage_users')) {
            return false;
        }
        if ($target->isPlatformStaff() && ! $acting->isSuperAdmin()) {
            return false;
        }
        if ($target->role === User::ROLE_CUSTOMER && ! $acting->isPlatformStaff()) {
            return false;
        }
        if ($acting->isPlatformStaff()) {
            return true;
        }
        if ($acting->tenant_id === $target->tenant_id) {
            $rank = [User::ROLE_PARTNER_ADMIN => 50, User::ROLE_AGENT => 40, User::ROLE_API_USER => 30, User::ROLE_SUB_AGENT => 20, User::ROLE_STAFF_USER => 20];

            return ($rank[$acting->role] ?? 0) > ($rank[$target->role] ?? 0);
        }

        return in_array((int) $target->tenant_id, $this->branch($acting), true);
    }

    protected function authorizeBooking(User $user, Booking $booking): void
    {
        if ($user->isPlatformStaff()) {
            return;
        }
        if ($user->role === User::ROLE_CUSTOMER) {
            // A traveller signed in on the website sees only the trips they booked.
            abort_unless((int) $booking->created_by_user_id === (int) $user->id, 403);

            return;
        }
        $branch = $this->branch($user);
        abort_unless(in_array((int) $booking->tenant_id, $branch, true) || in_array((int) $booking->agent_tenant_id, $branch, true), 403, 'That booking is outside your own account.');
    }

    /** @return int[] the user's own account and every account below it */
    protected function branch(User $user): array
    {
        $own = $user->tenant_id ? Tenant::query()->find($user->tenant_id) : null;

        return $own ? array_map('intval', $this->tenants->getDescendantIdsRobust($own)) : [];
    }
}
