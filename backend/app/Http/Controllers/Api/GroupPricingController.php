<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Booking\Models\Booking;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Pricing\Models\GroupPriceSlab;
use App\Domains\Pricing\Services\GroupPricingService;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Visa\Models\VisaProduct;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin → Group pricing: group size slabs for every service (flights, buses,
 * hotels, holidays, visa, cabs, cruises, activities, insurance) — who may
 * manage them follows margin rules (markup.manage / markup.view): platform
 * staff any account's, everyone else their own account's.
 *
 * GET /group-pricing/offers is public: the group offers a visitor can get
 * for a service or product ("10–19 travellers: 5% off").
 */
class GroupPricingController extends Controller
{
    use ListsRecords;

    public function __construct(protected GroupPricingService $groups) {}

    public function index(Request $request)
    {
        $user = $this->authorizeView($request);
        $slabs = GroupPriceSlab::query()
            ->with('owner:id,name,type')
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->when($request->filled('module'), fn ($q) => $q->where('module', $request->string('module')))
            ->orderBy('module')->orderBy('product_id')->orderBy('min_pax');
        $this->applyListFilters($slabs, $request, ['status' => 'is_active', 'active' => true, 'search' => ['name', 'module']]);
        $slabs = $slabs->limit(5000)->get();

        $packages = HolidayPackage::query()->when(! $user->isPlatformStaff(), fn ($q) => $q->where(fn ($w) => $w->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id)))
            ->orderBy('name')->limit(500)->get(['id', 'name']);
        $visas = VisaProduct::query()->orderBy('destination_country_name')->limit(500)->get(['id', 'destination_country_name', 'visa_type']);

        return response()->json(['data' => $slabs->map(fn ($s) => $this->present($s, $packages, $visas))->values(), 'meta' => ['total' => $slabs->count()], 'options' => [
            'modules' => collect(MarkupRuleController::MODULE_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'price_types' => collect(GroupPriceSlab::TYPE_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'audiences' => collect(MarkupRule::ROLE_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'packages' => $packages,
            'visa_products' => $visas->map(fn ($v) => ['id' => $v->id, 'name' => "{$v->destination_country_name} {$v->visa_type}"]),
            'owner_tenants' => $user->isPlatformStaff()
                ? Tenant::query()->orderBy('name')->limit(300)->get(['id', 'name', 'type'])
                : collect([$user->tenant?->only(['id', 'name', 'type'])])->filter()->values(),
            'can_manage' => $user->hasPermission(MarkupRuleController::PERMISSION),
        ]]);
    }

    public function store(Request $request)
    {
        $user = $this->authorizeManage($request);
        $slab = GroupPriceSlab::query()->create($this->validated($request, $user));

        return response()->json(['data' => $slab->fresh('owner')], 201);
    }

    public function update(Request $request, GroupPriceSlab $groupPriceSlab)
    {
        $user = $this->authorizeManage($request);
        $this->authorizeAccess($user, $groupPriceSlab);
        $groupPriceSlab->update($this->validated($request, $user, $groupPriceSlab));

        return response()->json(['data' => $groupPriceSlab->fresh('owner')]);
    }

    public function destroy(Request $request, GroupPriceSlab $groupPriceSlab)
    {
        $user = $this->authorizeManage($request);
        $this->authorizeAccess($user, $groupPriceSlab);
        $groupPriceSlab->delete();

        return response()->json(null, 204);
    }

    /**
     * POST /group-pricing/preview — what a group would pay: service, group
     * size, a price (per person or total) and its supplier cost.
     */
    public function preview(Request $request)
    {
        $user = $this->authorizeView($request);
        $data = $request->validate([
            'module' => ['required', Rule::in(MarkupRuleController::MODULES)],
            'group_size' => ['required', 'integer', 'min:1', 'max:999'],
            'price_per_person' => ['required', 'numeric', 'gt:0'],
            'cost_per_person' => ['nullable', 'numeric', 'min:0'],
            'product_id' => ['nullable', 'integer'],
            'tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'audience' => ['nullable', Rule::in(MarkupRule::ROLES)],
            'travel_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $tenant = $user->isPlatformStaff() && ! empty($data['tenant_id']) ? Tenant::query()->findOrFail($data['tenant_id']) : $user->tenant;
        abort_unless($tenant, 422, 'Choose an account.');
        $role = in_array($data['audience'] ?? 'b2c', ['agent', 'sub_agent'], true) ? $data['audience'] : 'b2c';
        $slab = $this->groups->resolve($tenant, $data['module'], (int) $data['group_size'], [
            'user' => null, 'role' => $role, 'product_id' => $data['product_id'] ?? null, 'travel_date' => $data['travel_date'] ?? null,
        ]);
        $n = (int) $data['group_size'];
        $total = number_format($data['price_per_person'] * $n, 2, '.', '');
        $cost = number_format(($data['cost_per_person'] ?? 0) * $n, 2, '.', '');
        $saving = $slab ? $this->groups->discount($slab, $total, $cost, $n, $n) : '0.00';

        return response()->json(['data' => [
            'slab' => $slab ? $this->groups->describe($slab, $saving, $n) : null,
            'total_before' => $total,
            'saving' => $saving,
            'total_after' => number_format((float) $total - (float) $saving, 2, '.', ''),
            'per_person_after' => number_format(((float) $total - (float) $saving) / max(1, $n), 2, '.', ''),
            'capped_at_cost' => $slab && (float) $saving >= (float) $total - (float) $cost && (float) $cost > 0,
        ]]);
    }

    /** GET /group-pricing/offers?module=holiday&product_id=… (public). */
    public function offers(Request $request)
    {
        $data = $request->validate([
            'module' => ['required', Rule::in(MarkupRuleController::MODULES)],
            'product_id' => ['nullable', 'integer'],
            'travel_date' => ['nullable', 'date_format:Y-m-d'],
            'is_international' => ['nullable', 'boolean'],
        ]);
        $user = $request->user('sanctum');
        $tenant = $user?->tenant ?? $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        if (! $tenant) {
            return response()->json(['data' => []]);
        }
        $offers = $this->groups->offers($tenant, $data['module'], [
            'user' => $user, 'role' => app(MarkupService::class)->legacyRoleFor($user),
            'product_id' => $data['product_id'] ?? null, 'travel_date' => $data['travel_date'] ?? null,
            'is_international' => (bool) ($data['is_international'] ?? false),
        ]);

        return response()->json(['data' => $this->groups->present($offers)]);
    }

    protected function present(GroupPriceSlab $s, $packages, $visas): array
    {
        $product = null;
        if ($s->product_id) {
            $product = $s->module === Booking::MODULE_HOLIDAY
                ? $packages->firstWhere('id', $s->product_id)?->name
                : (($v = $visas->firstWhere('id', $s->product_id)) ? "{$v->destination_country_name} {$v->visa_type}" : null);
        }

        return $s->toArray() + ['product_name' => $product, 'size_label' => $s->sizeLabel(), 'offer' => $s->offerLabel()];
    }

    protected function validated(Request $request, User $user, ?GroupPriceSlab $existing = null): array
    {
        $data = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'name' => ['required', 'string', 'max:120'],
            'module' => ['required', Rule::in(array_merge([GroupPriceSlab::MODULE_ALL], MarkupRuleController::MODULES))],
            'product_id' => ['nullable', 'integer'],
            'min_pax' => ['required', 'integer', 'min:2', 'max:999'],
            'max_pax' => ['nullable', 'integer', 'gte:min_pax', 'max:999'],
            'price_type' => ['required', Rule::in(GroupPriceSlab::TYPES)],
            'value' => ['required', 'numeric', 'gt:0'],
            'applies_to_role' => ['nullable', Rule::in(MarkupRule::ROLES)],
            'booking_scope' => ['nullable', Rule::in(MarkupRule::BOOKING_SCOPES)],
            'travel_from' => ['nullable', 'date_format:Y-m-d'],
            'travel_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:travel_from'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if ($data['price_type'] === GroupPriceSlab::TYPE_PERCENT && $data['value'] > 100) {
            throw ValidationException::withMessages(['value' => 'A percentage cannot be more than 100.']);
        }
        if (in_array($data['price_type'], [GroupPriceSlab::TYPE_FIXED_PER_PAX, GroupPriceSlab::TYPE_FIXED_TOTAL], true)
            && ! in_array($data['module'], GroupPriceSlab::CATALOG_MODULES, true)) {
            throw ValidationException::withMessages(['price_type' => 'A set group price is only for holidays and visas. For other services use % off or an amount off.']);
        }
        if (! empty($data['product_id'])) {
            $exists = match ($data['module']) {
                Booking::MODULE_HOLIDAY => HolidayPackage::query()->whereKey($data['product_id'])->exists(),
                Booking::MODULE_VISA => VisaProduct::query()->whereKey($data['product_id'])->exists(),
                default => false,
            };
            if (! $exists) {
                throw ValidationException::withMessages(['product_id' => 'Pick a holiday package or visa product, or leave it empty for the whole service.']);
            }
        }

        $data['tenant_id'] = $user->isPlatformStaff()
            ? ($data['tenant_id'] ?? $existing?->tenant_id ?? $user->tenant_id ?? Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id'))
            : $user->tenant_id;
        abort_unless($data['tenant_id'], 422, 'Choose the account this group price belongs to.');
        $data['applies_to_role'] = $data['applies_to_role'] ?? MarkupRule::ROLE_ALL;
        $data['booking_scope'] = $data['booking_scope'] ?? MarkupRule::SCOPE_BOTH;
        $data['is_active'] = $data['is_active'] ?? true;
        $data['product_id'] = $data['product_id'] ?? null;
        if (! empty($data['valid_until']) && strlen($data['valid_until']) <= 10) {
            $data['valid_until'] = \Carbon\Carbon::parse($data['valid_until'])->endOfDay();
        }

        return $data;
    }

    protected function authorizeView(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->hasAnyPermission([MarkupRuleController::PERMISSION, MarkupRuleController::VIEW_PERMISSION]), 403, 'Missing required permission: markup.view');

        return $user;
    }

    protected function authorizeManage(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission(MarkupRuleController::PERMISSION), 403, 'Missing required permission: markup.manage');

        return $user;
    }

    protected function authorizeAccess(User $user, GroupPriceSlab $slab): void
    {
        abort_unless($user->isPlatformStaff() || (int) $slab->tenant_id === (int) $user->tenant_id, 403, 'You cannot change another account\'s group prices.');
    }
}
