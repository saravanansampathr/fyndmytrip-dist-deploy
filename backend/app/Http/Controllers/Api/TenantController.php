<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\SafeText;
use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Tenancy\Exceptions\MaxHierarchyDepthExceededException;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Domains\WhatsApp\Services\WhatsAppAddon;
use App\Http\Resources\TenantResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantController extends Controller
{
    use ListsRecords;

    public function __construct(protected TenantService $tenantService) {}

    /**
     * Direct children of the acting user's own tenant — e.g. a White-Label
     * Partner listing the Agents it has onboarded. Super Admin/Staff (whose
     * TenantContext is bypassed) pass ?parent_id= to browse any node.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $parentId = $request->integer('parent_id') ?: $user->tenant_id;
        // Anyone but platform staff only browses their own branch.
        abort_unless($user->isPlatformStaff() || in_array((int) $parentId, $this->ownBranch($user), true), 403, 'That account is outside your own.');
        abort_if($user->role === \App\Models\User::ROLE_CUSTOMER, 403);

        // Tenant itself carries no BelongsToTenant/TenantScope (it's the
        // hierarchy root, not a scoped row), so there is no tenant scope to
        // lift here — a plain query() is correct, unlike scoped models.
        $children = Tenant::query()
            ->where('parent_tenant_id', $parentId)
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')));
        $this->applyListFilters($children, $request, ['search' => ['name', 'legal_name', 'subdomain', 'custom_domain', 'support_email']]);
        $children = $this->withMoneyColumns($children->select('tenants.*'))->orderBy('name')
            ->paginate($this->listPerPage($request));

        return TenantResource::collection($children);
    }

    /**
     * Money and activity for each account in the list (Tenants page, Dec 23 2026): what its
     * users hold in their wallets, the credit they have and use, the next due date of credit in
     * use, and its bookings (all time, this month, sales this month, last booking).
     * Agents' money sits in their users' own wallets (owner_type user); the account's
     * commission wallet (owner_type tenant) is not counted here.
     */
    protected function withMoneyColumns($query)
    {
        $wallets = fn (string $expr) => DB::table('wallets')->selectRaw($expr)
            ->whereColumn('wallets.tenant_id', 'tenants.id')->where('wallets.owner_type', 'user');
        $bookings = fn (string $expr) => DB::table('bookings')->selectRaw($expr)
            ->where(fn ($w) => $w->whereColumn('bookings.tenant_id', 'tenants.id')->orWhereColumn('bookings.agent_tenant_id', 'tenants.id'))
            ->whereNull('bookings.deleted_at')
            ->whereNotIn('bookings.status', ['cart', 'failed']);
        $monthStart = now()->startOfMonth();

        return $query
            ->selectSub($wallets('COALESCE(SUM(balance), 0)'), 'stat_balance')
            ->selectSub($wallets('COALESCE(SUM(credit_limit), 0)'), 'stat_credit_limit')
            ->selectSub($wallets('COALESCE(SUM(CASE WHEN balance < 0 THEN -balance ELSE 0 END), 0)'), 'stat_credit_used')
            ->selectSub($wallets('MIN(CASE WHEN balance < 0 THEN credit_next_due_at END)'), 'stat_credit_due_at')
            ->selectSub($bookings('COUNT(*)'), 'stat_bookings')
            ->selectSub($bookings('COUNT(*)')->where('bookings.created_at', '>=', $monthStart), 'stat_bookings_month')
            ->selectSub($bookings('COALESCE(SUM(total_amount), 0)')->where('bookings.created_at', '>=', $monthStart)
                ->whereIn('bookings.status', ['confirmed', 'ticketed']), 'stat_sales_month')
            ->selectSub($bookings('MAX(created_at)'), 'stat_last_booking_at');
    }

    public function show(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff() || in_array((int) $tenant->id, $this->ownBranch($user), true), 403, 'That account is outside your own.');
        abort_if($user->role === \App\Models\User::ROLE_CUSTOMER, 403);

        return new TenantResource($tenant);
    }

    /** @return int[] the user's own account and every account below it */
    protected function ownBranch($user): array
    {
        $own = $user->tenant_id ? Tenant::query()->find($user->tenant_id) : null;

        return $own ? array_map('intval', $this->tenantService->getDescendantIdsRobust($own)) : [];
    }

    /**
     * Create a sub-tenant beneath the acting user's own tenant — a
     * White-Label Partner onboarding an Agent (or Sub-Agent/API Partner),
     * or Super Admin/Staff onboarding a White-Label Partner/Agent/API
     * Partner under Master. See Master Brief §3. An Agent does NOT get
     * this: "Only Whitelabel users can have this privilege, Agent can
     * create sub users to book" — an Agent still creates additional LOGINS
     * under its own existing tenant via TenantUserController
     * (tenant.manage_users), just never a new tenant of its own; see
     * RolePermissionSeeder's grants map for the enforcement.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if (! $user->hasPermission('tenant.create')) {
            abort(403, 'Missing required permission: tenant.create');
        }

        $data = $request->validate([
            'type' => ['required', 'in:white_label,agent,sub_agent,api_partner'],
            'name' => ['required', 'string', 'max:191', SafeText::NAME],
            'legal_name' => ['nullable', 'string', 'max:255', SafeText::NAME],
            'subdomain' => ['nullable', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', 'unique:tenants,subdomain', \Illuminate\Validation\Rule::notIn(Tenant::RESERVED_SUBDOMAINS)],
            'max_sub_tenant_depth' => ['nullable', 'integer', 'min:0', 'max:20'],
            'whatsapp_addon' => ['sometimes', 'boolean'],
            'whatsapp_monthly_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'whatsapp_billing' => ['nullable', 'in:'.implode(',', WhatsAppAddon::BILLINGS)],
        ]);
        $addon = (bool) ($data['whatsapp_addon'] ?? false);
        $fee = isset($data['whatsapp_monthly_fee']) ? (float) $data['whatsapp_monthly_fee'] : null;
        $billing = $data['whatsapp_billing'] ?? null;
        unset($data['whatsapp_addon'], $data['whatsapp_monthly_fee'], $data['whatsapp_billing']);
        // Only the platform's super admin sells the WhatsApp add-on.
        abort_if(($addon || $fee !== null) && ! $user->isSuperAdmin(), 403, 'Only the platform super admin can switch on WhatsApp for an account.');

        // Tenant is the tenancy root and has no tenant scope to lift (Dec 23 2026: withoutTenantScope() here
        // made every "Create sub-tenant" fail with a server error).
        $parent = Tenant::query()->findOrFail($user->tenant_id);

        try {
            $tenant = $this->tenantService->createTenant($data, $parent);
        } catch (MaxHierarchyDepthExceededException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($addon) {
            app(WhatsAppAddon::class)->set($tenant, true, $fee, $user, $billing);
            $tenant->refresh();
        }

        return response()->json(['data' => new TenantResource($tenant)], 201);
    }

    /**
     * PUT /tenants/{tenant}/whatsapp-addon {enabled, monthly_fee?, billing?}: the platform's
     * super admin switches WhatsApp on or off for one account, records its price and
     * chooses how it is paid (wallet each month, or invoice).
     */
    public function whatsappAddon(Request $request, int $tenant)
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin(), 403, 'Only the platform super admin can switch WhatsApp on or off for an account.');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'monthly_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'billing' => ['nullable', 'in:'.implode(',', WhatsAppAddon::BILLINGS)],
        ]);
        $model = Tenant::query()->findOrFail($tenant);
        $info = app(WhatsAppAddon::class)->set($model, (bool) $data['enabled'], isset($data['monthly_fee']) ? (float) $data['monthly_fee'] : null, $user, $data['billing'] ?? null);

        return response()->json(['data' => $info]);
    }
}
