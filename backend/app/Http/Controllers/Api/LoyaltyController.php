<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Loyalty\Models\LoyaltyPoint;
use App\Domains\Loyalty\Services\LoyaltyService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Loyalty points.
 *  - Customers: My account → Rewards (balance, what is on its way, history,
 *    referral link) and "Use my points" at checkout.
 *  - Platform admins: the programme itself is in Admin settings → Rewards;
 *    here the overview (points out there, used, liability) and adjustments.
 *  - White-label partner admins: use FyndMyTrip's programme, run their
 *    own, or switch points off for their site.
 */
class LoyaltyController extends Controller
{
    public function __construct(protected LoyaltyService $loyalty)
    {
    }

    /** Validation for a programme (Admin settings → loyalty, and a partner's own). */
    public static function rules(bool $master = true): array
    {
        $svc = LoyaltyService::SERVICES;
        $r = [
            'enabled' => ['sometimes', 'boolean'],
            'point_value' => ['sometimes', 'numeric', 'min:0.01', 'max:100'],
            'min_redeem_points' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'expiry_months' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'earn_when' => ['sometimes', Rule::in(['trip_completed', 'booking_confirmed'])],
            'earn_delay_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'redeem_at_checkout' => ['sometimes', 'boolean'],
            'wallet_transfer' => ['sometimes', 'boolean'],
            'services' => ['sometimes', 'array'],
            'services.*' => ['array'],
            'services.*.enabled' => ['sometimes', 'boolean'],
            'services.*.earn_percent' => ['sometimes', 'numeric', 'min:0', 'max:25'],
            'services.*.max_redeem_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'campaigns' => ['sometimes', 'array', 'max:20'],
            'campaigns.*.name' => ['required', 'string', 'max:60'],
            'campaigns.*.multiplier' => ['required', 'numeric', 'min:1', 'max:10'],
            'campaigns.*.services' => ['sometimes', 'array'],
            'campaigns.*.services.*' => [Rule::in($svc)],
            'campaigns.*.starts_on' => ['nullable', 'date'],
            'campaigns.*.ends_on' => ['nullable', 'date'],
            'campaigns.*.enabled' => ['sometimes', 'boolean'],
            'referral' => ['sometimes', 'array'],
            'referral.enabled' => ['sometimes', 'boolean'],
            'referral.referrer_points' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'referral.referee_points' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'referral.min_booking_amount' => ['sometimes', 'numeric', 'min:0'],
        ];
        if ($master) {
            $r['partners_may_run_own'] = ['sometimes', 'boolean'];
        } else {
            $r['mode'] = ['required', Rule::in([LoyaltyService::MODE_MASTER, LoyaltyService::MODE_OWN, LoyaltyService::MODE_OFF])];
        }

        return $r;
    }

    /** Keep only known services, numbers as numbers, campaigns as a clean list. */
    public static function normalise(array $d): array
    {
        if (isset($d['services'])) {
            $d['services'] = collect($d['services'])->only(LoyaltyService::SERVICES)->map(function ($row) {
                $out = [];
                if (array_key_exists('enabled', $row)) {
                    $out['enabled'] = (bool) $row['enabled'];
                }
                foreach (['earn_percent', 'max_redeem_percent'] as $k) {
                    if (array_key_exists($k, $row)) {
                        $out[$k] = round((float) $row[$k], 3);
                    }
                }

                return $out;
            })->all();
        }
        if (isset($d['campaigns'])) {
            foreach ($d['campaigns'] as $i => $c) {
                if (! empty($c['starts_on']) && ! empty($c['ends_on']) && substr($c['ends_on'], 0, 10) < substr($c['starts_on'], 0, 10)) {
                    abort(422, 'Campaign "'.$c['name'].'" ends before it starts.');
                }
            }
            $d['campaigns'] = array_values(array_map(fn ($c) => [
                'name' => trim((string) $c['name']),
                'multiplier' => round((float) $c['multiplier'], 2),
                'services' => array_values(array_unique((array) ($c['services'] ?? []))),
                'starts_on' => ! empty($c['starts_on']) ? substr((string) $c['starts_on'], 0, 10) : null,
                'ends_on' => ! empty($c['ends_on']) ? substr((string) $c['ends_on'], 0, 10) : null,
                'enabled' => (bool) ($c['enabled'] ?? true),
            ], $d['campaigns']));
        }

        return $d;
    }

    // ------------------------------------------------------------ customers

    public function show(Request $request)
    {
        $u = $request->user();
        $p = $this->loyalty->programmeForUser($u);
        $enabled = (bool) $p;
        $c = $p['config'] ?? $this->loyalty->settings();
        $balance = $this->loyalty->balance($u);
        $site = rtrim((string) ($u->tenant?->custom_domain ? 'https://'.$u->tenant->custom_domain : config('app.frontend_url')), '/');
        $refOn = $enabled && ! empty($c['referral']['enabled']);
        $value = (float) ($c['point_value'] ?? 0);
        $rates = [];
        foreach (LoyaltyService::SERVICES as $s) {
            $row = (array) ($c['services'][$s] ?? []);
            if (! empty($row['enabled']) && ((float) ($row['earn_percent'] ?? 0) > 0 || (float) ($row['max_redeem_percent'] ?? 0) > 0)) {
                $rates[] = [
                    'service' => $s,
                    'earn_percent' => (float) $row['earn_percent'],
                    'points_per_100' => $value > 0 ? round(100 * (float) $row['earn_percent'] / 100 / $value, 2) : 0,
                    'max_redeem_percent' => (float) ($row['max_redeem_percent'] ?? 0),
                    'bonus' => LoyaltyService::multiplier($c, $s, now()),
                ];
            }
        }
        $flight = collect($rates)->firstWhere('service', 'flight');

        return response()->json(['data' => [
            'enabled' => $enabled,
            'programme' => $p ? ($p['owner'] === 'partner' ? 'partner' : 'master') : null,
            'points' => $balance,
            'worth' => round($balance * $value, 2),
            'point_value' => $value,
            // Kept for older app versions: flight points per ₹100.
            'points_per_100' => $flight['points_per_100'] ?? 0,
            'min_redeem_points' => (int) ($c['min_redeem_points'] ?? 0),
            'expiry_months' => (int) ($c['expiry_months'] ?? 12),
            'earn_when' => $c['earn_when'] ?? 'trip_completed',
            'earn_delay_days' => (int) ($c['earn_delay_days'] ?? 1),
            'redeem_at_checkout' => (bool) ($c['redeem_at_checkout'] ?? true),
            'wallet_transfer' => (bool) ($c['wallet_transfer'] ?? false),
            'services' => $enabled ? $rates : [],
            'campaigns' => $enabled ? array_values(array_filter((array) ($c['campaigns'] ?? []), fn ($x) => ($x['enabled'] ?? true) && (empty($x['ends_on']) || $x['ends_on'] >= now()->toDateString()))) : [],
            'pending' => $enabled ? $this->loyalty->pending($u) : ['points' => 0, 'bookings' => []],
            'expiring' => $enabled ? $this->loyalty->expiringSoon($u, 30) : ['points' => 0, 'first_date' => null],
            'referral' => $refOn ? [
                'code' => $this->loyalty->referralCode($u),
                'link' => $site.'/#/register?ref='.$this->loyalty->referralCode($u),
                'you_get' => (int) ($c['referral']['referrer_points'] ?? 0),
                'friend_gets' => (int) ($c['referral']['referee_points'] ?? 0),
                'min_booking_amount' => (float) ($c['referral']['min_booking_amount'] ?? 0),
                'friends_joined' => User::query()->where('referred_by_user_id', $u->id)->count(),
            ] : null,
            'history' => LoyaltyPoint::query()->where('user_id', $u->id)->orderByDesc('id')->limit(100)->get(['points', 'reason', 'note', 'booking_id', 'expires_at', 'created_at']),
        ]]);
    }

    /** Move points into the wallet (only if the programme allows it). */
    public function redeem(Request $request)
    {
        $d = $request->validate(['points' => ['required', 'integer', 'min:1']]);
        abort_unless(LoyaltyService::eligible($request->user()), 403);
        $amount = $this->loyalty->redeem($request->user(), (int) $d['points']);

        return response()->json(['data' => ['credited' => $amount, 'points' => $this->loyalty->balance($request->user())], 'message' => "{$amount} added to your wallet."]);
    }

    /** At checkout: how many points this booking can use, and what it will earn. */
    public function bookingOptions(Request $request, int $booking)
    {
        $b = $this->ownBooking($request, $booking);

        return response()->json(['data' => $this->optionsPayload($b, $request->user())]);
    }

    /** At checkout: use points on this held booking (0 or DELETE takes them off). */
    public function applyToBooking(Request $request, int $booking)
    {
        $b = $this->ownBooking($request, $booking);
        $points = $request->isMethod('delete') ? 0 : (int) $request->validate(['points' => ['required', 'integer', 'min:0', 'max:10000000']])['points'];
        $b = $this->loyalty->applyToBooking($b, $request->user(), $points);
        $b->load(['passengers', 'segments', 'ancillaries']);

        return response()->json([
            'data' => (new BookingResource($b))->toArray($request),
            'loyalty' => $this->optionsPayload($b, $request->user()),
            'message' => $points > 0 ? number_format($points).' points used: '.$b->currency.' '.number_format((float) $b->loyalty_discount, 2).' off.' : 'Points removed.',
        ]);
    }

    protected function optionsPayload(Booking $b, User $u): array
    {
        $o = $this->loyalty->optionsFor($b, $u);
        $o['max_amount'] = round($o['max_points'] * $o['point_value'], 2);
        $o['earn'] = $this->loyalty->quote($b, $u);
        $o['total_amount'] = (string) $b->recalculateTotal();

        return $o;
    }

    protected function ownBooking(Request $request, int $id): Booking
    {
        $b = Booking::withoutTenantScope()->find($id);
        abort_unless($b && (int) $b->created_by_user_id === (int) $request->user()->id, 404, 'Booking not found.');

        return $b;
    }

    // ------------------------------------------------------------ partners

    /** A white-label partner's choice: FyndMyTrip's programme, its own, or no points. */
    public function programme(Request $request)
    {
        $t = $this->partnerTenant($request);
        $master = $this->loyalty->settings();
        $own = (array) (($t->config ?? [])['loyalty'] ?? []);
        $own['mode'] ??= LoyaltyService::MODE_MASTER;

        return response()->json(['data' => [
            'tenant' => ['id' => $t->id, 'name' => $t->name],
            'mode' => $own['mode'],
            'may_run_own' => (bool) ($master['partners_may_run_own'] ?? false),
            'own' => LoyaltyService::mergeOwn($master, $own),
            'master' => array_intersect_key($master, array_flip(['enabled', 'point_value', 'min_redeem_points', 'expiry_months', 'earn_when', 'earn_delay_days', 'redeem_at_checkout', 'services', 'campaigns'])),
            'effective' => $this->loyalty->programmeFor($t)['owner'],
            'stats' => $this->stats([$t->id]),
            'services' => LoyaltyService::SERVICES,
        ]]);
    }

    public function updateProgramme(Request $request)
    {
        $t = $this->partnerTenant($request);
        $d = self::normalise($request->validate(self::rules(false)));
        if ($d['mode'] === LoyaltyService::MODE_OWN) {
            abort_unless($this->loyalty->settings()['partners_may_run_own'] ?? false, 422, 'FyndMyTrip has not allowed partners to run their own points programme.');
        }
        $config = $t->config ?? [];
        $current = (array) ($config['loyalty'] ?? []);
        // Services merge (a partial save keeps the rest); campaigns replace.
        if (isset($d['services'])) {
            $d['services'] = array_replace_recursive((array) ($current['services'] ?? []), $d['services']);
        }
        $config['loyalty'] = array_merge($current, $d);
        $t->forceFill(['config' => $config])->save();

        return $this->programme($request)->setStatusCode(200);
    }

    protected function partnerTenant(Request $request): Tenant
    {
        $u = $request->user();
        if ($u->isPlatformStaff() && $request->input('tenant_id')) {
            $t = Tenant::query()->findOrFail((int) $request->input('tenant_id'));
        } else {
            abort_unless($u->role === User::ROLE_PARTNER_ADMIN, 403, 'Only a white-label partner admin can change the partner points programme.');
            $t = $u->tenant;
        }
        abort_unless($t && $t->type === Tenant::TYPE_WHITE_LABEL, 422, 'Points programmes are set per white-label website.');

        return $t;
    }

    // ------------------------------------------------------------ platform admins

    /** Overview: points out there, used, expired, liability; by service; recent activity. */
    public function adminOverview(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);
        $c = $this->loyalty->settings();
        $partners = Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->get(['id', 'name', 'config'])
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'mode' => (($t->config ?? [])['loyalty']['mode'] ?? LoyaltyService::MODE_MASTER)])->values();

        return response()->json(['data' => [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'point_value' => (float) ($c['point_value'] ?? 0),
            'stats' => $this->stats(null),
            'by_service' => DB::table('loyalty_points')->join('bookings', 'bookings.id', '=', 'loyalty_points.booking_id')
                ->whereIn('loyalty_points.reason', ['earn', 'checkout', 'return', 'reverse'])
                ->groupBy('bookings.module')
                ->selectRaw("bookings.module as service,
                    SUM(CASE WHEN loyalty_points.reason = 'earn' THEN loyalty_points.points WHEN loyalty_points.reason = 'reverse' THEN loyalty_points.points ELSE 0 END) as earned,
                    -SUM(CASE WHEN loyalty_points.reason IN ('checkout','return') THEN loyalty_points.points ELSE 0 END) as used")
                ->get(),
            'partners' => $partners,
            'recent' => LoyaltyPoint::query()->orderByDesc('id')->limit(30)->get()->map(fn ($r) => [
                'id' => $r->id, 'points' => $r->points, 'reason' => $r->reason, 'note' => $r->note, 'created_at' => $r->created_at,
                'customer' => User::query()->whereKey($r->user_id)->value('email'),
            ]),
        ]]);
    }

    /** Find customers and their balances (by email, phone or name). */
    public function adminCustomers(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);
        $q = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($q) < 2, 422, 'Type at least 2 letters.');
        $users = User::query()->where('role', User::ROLE_CUSTOMER)->where('is_guest', false)
            ->where(fn ($w) => $w->where('email', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%"))
            ->limit(20)->get(['id', 'name', 'email', 'tenant_id']);

        return response()->json(['data' => $users->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email,
            'site' => Tenant::query()->whereKey($u->tenant_id)->value('name'),
            'points' => $this->loyalty->balance($u),
        ])]);
    }

    public function adminAdjust(Request $request)
    {
        $by = $request->user();
        abort_unless($by->isPlatformStaff(), 403);
        $d = $request->validate(['user_id' => ['required', 'integer'], 'points' => ['required', 'integer', 'between:-1000000,1000000'], 'note' => ['required', 'string', 'max:150']]);
        $u = User::query()->findOrFail($d['user_id']);
        $label = ((int) $d['points'] > 0 ? 'Add ' : 'Remove ').abs((int) $d['points']).' loyalty points for '.$u->email;
        if ($pending = app(\App\Domains\Approvals\Services\MoneyApprovalService::class)->intercept($by, 'loyalty_points', 'user', $u->id, $u->tenant_id,
            (string) (int) $d['points'], $label, ['points' => (int) $d['points'], 'note' => $d['note']], $d['note'])) {
            return $pending;
        }
        $row = $this->loyalty->adjust($u, (int) $d['points'], $d['note'], $by->id);

        return response()->json(['data' => ['id' => $row->id, 'points' => $this->loyalty->balance($u)], 'message' => 'Points updated.'], 201);
    }

    /** @param  int[]|null  $tenantIds */
    protected function stats(?array $tenantIds): array
    {
        $q = fn () => LoyaltyPoint::query()->when($tenantIds, fn ($w) => $w->whereIn('tenant_id', $tenantIds));
        $sum = fn (array $reasons) => (int) $q()->whereIn('reason', $reasons)->sum('points');
        $outstanding = (int) $q()->sum('points');
        $value = (float) ($this->loyalty->settings()['point_value'] ?? 0);

        return [
            'issued' => (int) $q()->whereIn('reason', ['earn', 'referral', 'adjust'])->where('points', '>', 0)->sum('points'),
            'earned' => $sum(['earn']) + $sum(['reverse']),
            'referral' => $sum(['referral']),
            'used_at_checkout' => -($sum(['checkout']) + $sum(['return'])),
            'moved_to_wallet' => -$sum(['redeem']),
            'expired' => -$sum(['expire']),
            'outstanding' => $outstanding,
            'liability' => round(max(0, $outstanding) * $value, 2),
            'members' => (int) $q()->distinct()->count('user_id'),
        ];
    }
}
