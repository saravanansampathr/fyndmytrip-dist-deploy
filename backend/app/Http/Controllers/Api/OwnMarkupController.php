<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Booking\Models\Booking;
use App\Domains\Pricing\Models\OwnMarkupRule;
use App\Domains\Pricing\Services\OwnMarkupService;
use App\Domains\Pricing\Services\ProductMatch;
use App\Domains\Pricing\Services\RuleHistory;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "Individual own markup to their customers": each agent, sub-agent,
 * white-label or API partner sets what they add on top of FyndMyTrip's
 * price for their own customer, per service / airline / operator / hotel,
 * fixed or percentage, with start and end dates. A partner admin can set
 * it for the whole account or one login; an agent login can set its own.
 * It can also be typed in for one booking. Platform staff can read any
 * account's rules (?tenant_id=).
 */
class OwnMarkupController extends Controller
{
    use ListsRecords;

    public const PARTNER_ROLES = [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_API_USER];

    public function __construct(protected OwnMarkupService $service)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->isPlatformStaff() && $request->filled('tenant_id') ? $request->integer('tenant_id') : $user->tenant_id;
        abort_unless($user->isPlatformStaff() || in_array($user->role, self::PARTNER_ROLES, true), 403, 'Only partner accounts have their own markup.');

        $rules = OwnMarkupRule::withoutTenantScope()->where('tenant_id', $tenantId)
            ->when(! $this->isAccountAdmin($user), fn ($q) => $q->where(fn ($w) => $w->whereNull('user_id')->orWhere('user_id', $user->id)))
            ->when($request->filled('module'), fn ($q) => $q->where('module', $request->string('module')))
            ->orderByDesc('id');
        $this->applyListFilters($rules, $request, ['status' => 'is_active', 'active' => true, 'user' => 'user_id', 'search' => ['name', 'module']]);
        $users = User::query()->where('tenant_id', $tenantId)->whereIn('role', self::PARTNER_ROLES)->orderBy('name')->get(['id', 'name', 'email', 'role']);

        return $this->listResponse($rules, $request, null, ['users' => $users, 'types' => OwnMarkupRule::TYPES]);
    }

    public function store(Request $request)
    {
        $user = $this->authorizeManage($request);
        $rule = OwnMarkupRule::withoutTenantScope()->create($this->validated($request, $user) + ['tenant_id' => $user->tenant_id]);

        return response()->json(['data' => $rule], 201);
    }

    public function update(Request $request, int $ownMarkupRule)
    {
        $user = $this->authorizeManage($request);
        $rule = $this->find($user, $ownMarkupRule);
        $rule->update($this->validated($request, $user));

        return response()->json(['data' => $rule->fresh()]);
    }

    public function destroy(Request $request, int $ownMarkupRule)
    {
        $user = $this->authorizeManage($request);
        $this->find($user, $ownMarkupRule)->delete();

        return response()->json(null, 204);
    }

    public function history(Request $request, int $ownMarkupRule)
    {
        $user = $request->user();
        $rule = OwnMarkupRule::withoutTenantScope()->findOrFail($ownMarkupRule);
        abort_unless($user->isPlatformStaff() || (int) $rule->tenant_id === (int) $user->tenant_id, 403);

        return response()->json(['data' => RuleHistory::for($rule)]);
    }

    /** The customer price of one booking: FyndMyTrip's price, the partner's markup, and the total. */
    public function bookingPrice(Request $request, int $booking)
    {
        $b = $this->bookingFor($request->user(), $booking);

        return response()->json(['data' => $this->price($b)]);
    }

    /**
     * Type in (or clear, with null) the own markup and the customer discount
     * of one booking. Either key may be left out to keep what is there. The
     * discount comes out of the markup, so it can't be more than the markup.
     */
    public function setBookingMarkup(Request $request, int $booking)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, self::PARTNER_ROLES, true), 403, 'Only the partner who sold the booking can set its customer price.');
        $b = $this->bookingFor($user, $booking);
        abort_if($b->channel === Booking::CHANNEL_DIRECT, 422, 'Direct customer bookings have no partner markup.');
        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ]);
        abort_unless($request->exists('amount') || $request->exists('discount'), 422, 'Send a markup amount, a discount, or both.');

        $meta = (array) $b->metadata;
        $stamp = ['set_by' => $user->id, 'set_at' => now()->toIso8601String()];
        if ($request->exists('amount')) {
            if ($data['amount'] === null) {
                unset($meta['customer_markup']);
            } else {
                $meta['customer_markup'] = ['amount' => OwnMarkupService::money($data['amount'])] + $stamp;
            }
        }
        if ($request->exists('discount')) {
            if ($data['discount'] === null || (float) $data['discount'] == 0.0) {
                unset($meta['customer_discount']);
            } else {
                $meta['customer_discount'] = ['amount' => OwnMarkupService::money($data['discount'])] + $stamp;
            }
        }
        $b->metadata = $meta;
        if (isset($meta['customer_discount'])) {
            $markup = (float) $this->service->forBooking($b)['amount'];
            abort_if((float) $meta['customer_discount']['amount'] > $markup + 0.004, 422,
                'The discount comes out of your markup, so it can be at most ₹'.number_format($markup, 2).' on this booking.');
        }
        $b->save();

        return response()->json(['data' => $this->price($b->fresh())]);
    }

    protected function price(Booking $b): array
    {
        $own = $this->service->forBooking($b);

        return [
            'booking_id' => $b->id,
            'platform_price' => OwnMarkupService::money($b->total_amount),
            'own_markup' => $own['amount'],
            'own_markup_source' => $own['source'],
            'own_markup_rule' => $own['rule_name'],
            'customer_discount' => $this->service->discountFor($b),
            'customer_price' => $this->service->customerTotal($b),
            'currency' => $b->currency,
        ];
    }

    protected function bookingFor(User $user, int $id): Booking
    {
        $b = Booking::withoutTenantScope()->findOrFail($id);
        abort_unless($user->isPlatformStaff() || (int) $b->tenant_id === (int) $user->tenant_id, 403, 'That booking is outside your account.');
        abort_if($user->role === User::ROLE_CUSTOMER, 403);

        return $b;
    }

    protected function isAccountAdmin(User $user): bool
    {
        return in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_API_USER], true);
    }

    protected function authorizeManage(Request $request): User
    {
        $user = $request->user();
        abort_unless(in_array($user->role, self::PARTNER_ROLES, true), 403, 'Only partner accounts set their own markup.');

        return $user;
    }

    protected function find(User $user, int $id): OwnMarkupRule
    {
        $rule = OwnMarkupRule::withoutTenantScope()->where('tenant_id', $user->tenant_id)->findOrFail($id);
        abort_unless($this->isAccountAdmin($user) || (int) $rule->user_id === (int) $user->id, 403, 'You can only change your own markup.');

        return $rule;
    }

    protected function validated(Request $request, User $user): array
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:191'],
            'user_id' => ['nullable', 'integer'],
            'module' => ['nullable', 'in:'.implode(',', \App\Domains\Tenancy\Models\Tenant::ALL_MODULES)],
            'product_codes' => ['nullable', 'string', 'max:500'],
            'rule_type' => ['required', 'in:'.implode(',', OwnMarkupRule::TYPES)],
            'value' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        abort_if($data['rule_type'] === OwnMarkupRule::TYPE_PERCENTAGE && $data['value'] > 100, 422, 'A percentage markup cannot be more than 100%.');

        $userId = $data['user_id'] ?? null;
        if (! $this->isAccountAdmin($user)) {
            $userId = $user->id; // a sub-agent login only sets its own
        } elseif ($userId !== null) {
            abort_unless(User::query()->whereKey($userId)->where('tenant_id', $user->tenant_id)->exists(), 422, 'That login is not in your account.');
        }

        return [
            'name' => $data['name'] ?? null,
            'user_id' => $userId,
            'module' => $data['module'] ?? null,
            'product_codes' => ProductMatch::normalise($data['product_codes'] ?? null),
            'rule_type' => $data['rule_type'],
            'value' => $data['value'],
            'valid_from' => $data['valid_from'] ?? null,
            'valid_until' => isset($data['valid_until']) ? (strlen($data['valid_until']) <= 10 ? \Carbon\Carbon::parse($data['valid_until'])->endOfDay() : $data['valid_until']) : null,
            'is_active' => $data['is_active'] ?? true,
        ];
    }
}
