<?php

namespace App\Domains\Loyalty\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Loyalty\Models\LoyaltyPoint;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loyalty points for customers (Admin settings → Rewards & alerts).
 *
 * Every number comes from admin: per service, the % of the amount paid
 * given back as points and the most of a booking points may pay; the
 * value of a point, the smallest number of points to use, expiry, bonus
 * campaigns, and when points arrive (after the trip, by default).
 *
 * A white-label partner's customers are in FyndMyTrip's programme unless
 * the partner runs its own (its settings, kept in the partner's config) or
 * turns points off. Agents and other B2B logins never earn points: they
 * earn commission.
 *
 * Ledger (loyalty_points), one row per change:
 *   earn +      points for a completed booking
 *   referral +  refer-a-friend bonus
 *   checkout -  points used to pay part of a booking (booking_id set)
 *   return +    those points given back (booking cancelled, failed, refunded or points removed)
 *   reverse -   earned points taken back (booking cancelled or refunded)
 *   redeem -    points moved to the wallet (only if wallet_transfer is on)
 *   expire -    points past the expiry period
 *   adjust ±    by an admin
 */
class LoyaltyService
{
    public const REF_LOYALTY = 'loyalty';

    public const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'insurance', 'visa', 'cruise', 'activity'];

    /** Partner programme modes (tenant config loyalty.mode). */
    public const MODE_MASTER = 'master';

    public const MODE_OWN = 'own';

    public const MODE_OFF = 'off';

    /** FyndMyTrip's own programme (the master settings). */
    public function settings(): array
    {
        return app(SettingsService::class)->get('loyalty');
    }

    /** The white-label partner a tenant belongs to (itself, or the nearest one above it). */
    public function partnerOf(?Tenant $tenant): ?Tenant
    {
        $t = $tenant;
        for ($i = 0; $t && $i < 6; $i++) {
            if ($t->type === Tenant::TYPE_WHITE_LABEL) {
                return $t;
            }
            if ($t->type === Tenant::TYPE_MASTER || ! $t->parent_tenant_id) {
                return null;
            }
            $t = Tenant::query()->find($t->parent_tenant_id);
        }

        return null;
    }

    /**
     * The programme that applies on a tenant's site: FyndMyTrip's, the
     * partner's own, or none.
     *
     * @return array{owner: string, partner_id: ?int, mode: string, config: array}
     */
    public function programmeFor(?Tenant $tenant): array
    {
        $master = $this->settings();
        $partner = $this->partnerOf($tenant);
        if (! $partner) {
            return ['owner' => 'master', 'partner_id' => null, 'mode' => self::MODE_MASTER, 'config' => $master];
        }
        $own = (array) (($partner->config ?? [])['loyalty'] ?? []);
        $mode = $own['mode'] ?? self::MODE_MASTER;
        if ($mode === self::MODE_OFF) {
            return ['owner' => 'partner', 'partner_id' => $partner->id, 'mode' => self::MODE_OFF, 'config' => ['enabled' => false] + $master];
        }
        if ($mode === self::MODE_OWN && ! empty($master['partners_may_run_own'])) {
            return ['owner' => 'partner', 'partner_id' => $partner->id, 'mode' => self::MODE_OWN, 'config' => self::mergeOwn($master, $own)];
        }

        return ['owner' => 'master', 'partner_id' => $partner->id, 'mode' => self::MODE_MASTER, 'config' => $master];
    }

    /** A partner's own settings over the programme defaults (never the master's switches like partners_may_run_own). */
    public static function mergeOwn(array $master, array $own): array
    {
        $base = SettingsService::defaults()['loyalty'];
        $base['enabled'] = true;
        foreach (['enabled', 'point_value', 'min_redeem_points', 'expiry_months', 'earn_when', 'earn_delay_days', 'redeem_at_checkout', 'wallet_transfer', 'campaigns'] as $k) {
            if (array_key_exists($k, $own)) {
                $base[$k] = $own[$k];
            }
        }
        foreach ((array) ($own['services'] ?? []) as $svc => $row) {
            if (isset($base['services'][$svc]) && is_array($row)) {
                $base['services'][$svc] = array_merge($base['services'][$svc], array_intersect_key($row, $base['services'][$svc]));
            }
        }
        if (is_array($own['referral'] ?? null)) {
            $base['referral'] = array_merge($base['referral'], array_intersect_key($own['referral'], $base['referral']));
        } else {
            $base['referral']['enabled'] = false;
        }
        $base['partners_may_run_own'] = false;

        return $base;
    }

    /** Programme for a customer (their own site), or null if they cannot have points. */
    public function programmeForUser(?User $user): ?array
    {
        if (! self::eligible($user)) {
            return null;
        }
        $p = $this->programmeFor($user->tenant);

        return ! empty($p['config']['enabled']) ? $p : null;
    }

    /** Only signed-up customers (not guests, agents, staff or erased accounts) collect points. */
    public static function eligible(?User $user): bool
    {
        return $user && $user->role === User::ROLE_CUSTOMER && ! $user->is_guest && ! $user->erased_at;
    }

    public function balance(User $user): int
    {
        return (int) LoyaltyPoint::query()->where('user_id', $user->id)->sum('points');
    }

    public function referralCode(User $user): string
    {
        if (! $user->referral_code) {
            do {
                $code = strtoupper(Str::random(8));
            } while (User::query()->where('referral_code', $code)->exists());
            $user->forceFill(['referral_code' => $code])->save();
        }

        return $user->referral_code;
    }

    // ------------------------------------------------------------ earning

    /** The campaign multiplier for a service on a date (the best running campaign, 1 if none). */
    public static function multiplier(array $c, string $module, CarbonInterface $on): array
    {
        $best = ['multiplier' => 1.0, 'name' => null];
        $day = $on->toDateString();
        foreach ((array) ($c['campaigns'] ?? []) as $camp) {
            if (! is_array($camp) || array_key_exists('enabled', $camp) && ! $camp['enabled']) {
                continue;
            }
            $svcs = array_values(array_filter((array) ($camp['services'] ?? [])));
            if ($svcs && ! in_array($module, $svcs, true)) {
                continue;
            }
            if (! empty($camp['starts_on']) && $day < substr((string) $camp['starts_on'], 0, 10)) {
                continue;
            }
            if (! empty($camp['ends_on']) && $day > substr((string) $camp['ends_on'], 0, 10)) {
                continue;
            }
            $m = (float) ($camp['multiplier'] ?? 1);
            if ($m > $best['multiplier']) {
                $best = ['multiplier' => $m, 'name' => (string) ($camp['name'] ?? 'Bonus points')];
            }
        }

        return $best;
    }

    /** The amount points are earned on: what was actually paid, without TCS (a tax). */
    public static function earnBase(Booking $booking): float
    {
        return max(0.0, (float) $booking->total_amount - (float) (($booking->metadata ?? [])['tcs_amount'] ?? 0));
    }

    /**
     * Points a booking earns (or will earn) for the customer who made it.
     *
     * @return array{points: int, percent: float, multiplier: float, campaign: ?string, when: string, delay_days: int}|null
     */
    public function quote(Booking $booking, ?User $user = null): ?array
    {
        $user ??= $booking->createdBy;
        $p = $this->programmeForUser($user);
        if (! $p) {
            return null;
        }
        $c = $p['config'];
        $svc = (array) ($c['services'][$booking->module] ?? []);
        if (empty($svc['enabled'])) {
            return null;
        }
        $value = (float) ($c['point_value'] ?? 0);
        $pct = (float) ($svc['earn_percent'] ?? 0);
        $bonus = self::multiplier($c, $booking->module, $booking->created_at ?? now());
        $points = $value > 0 ? (int) floor(self::earnBase($booking) * $pct / 100 * $bonus['multiplier'] / $value + 1e-9) : 0;

        return [
            'points' => max(0, $points),
            'percent' => $pct,
            'multiplier' => $bonus['multiplier'],
            'campaign' => $bonus['name'],
            'when' => ($c['earn_when'] ?? 'trip_completed') === 'booking_confirmed' ? 'booking_confirmed' : 'trip_completed',
            'delay_days' => (int) ($c['earn_delay_days'] ?? 1),
        ];
    }

    /** Whether points arrive when the booking is confirmed (instead of after the trip). */
    public function earnsOnConfirm(Booking $booking): bool
    {
        $p = $this->programmeForUser($booking->createdBy);

        return $p && ($p['config']['earn_when'] ?? 'trip_completed') === 'booking_confirmed';
    }

    public function earn(Booking $booking): ?LoyaltyPoint
    {
        $user = $booking->createdBy;
        $q = $this->quote($booking, $user);
        if (! $q || ! in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true)) {
            return null;
        }
        if (LoyaltyPoint::query()->where('booking_id', $booking->id)->where('reason', 'earn')->exists()) {
            return null;
        }
        $c = $this->programmeForUser($user)['config'];
        $row = $q['points'] > 0 ? LoyaltyPoint::query()->create([
            'user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'points' => $q['points'], 'reason' => 'earn', 'booking_id' => $booking->id,
            'note' => 'Booking '.$booking->booking_code.($q['campaign'] ? ' ('.$q['campaign'].', '.rtrim(rtrim(number_format($q['multiplier'], 2, '.', ''), '0'), '.').'x)' : ''),
            'expires_at' => now()->addMonths((int) ($c['expiry_months'] ?? 12)),
        ]) : null;
        $this->rewardReferral($user, $booking, $c);

        return $row;
    }

    /**
     * Daily: credit points for trips that ended earn_delay_days ago (or
     * more, within the last $lookbackDays so switching points on does not
     * pay out years of old trips). Returns how many bookings earned.
     */
    public function creditCompletedTrips(int $lookbackDays = 45, int $limit = 2000): int
    {
        $n = 0;
        $today = now()->startOfDay();
        Booking::withoutTenantScope()->notImported()->with(['createdBy.tenant'])
            ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])
            ->whereNotNull('created_by_user_id')
            ->whereIn('created_by_user_id', User::query()->select('id')->where('role', User::ROLE_CUSTOMER)->where(fn ($q) => $q->where('is_guest', false)->orWhereNull('is_guest')))
            ->whereRaw('COALESCE(travel_date_end, travel_date_start, DATE(created_at)) <= ?', [$today->toDateString()])
            ->whereRaw('COALESCE(travel_date_end, travel_date_start, DATE(created_at)) >= ?', [$today->copy()->subDays($lookbackDays)->toDateString()])
            ->whereNotIn('id', LoyaltyPoint::query()->select('booking_id')->where('reason', 'earn')->whereNotNull('booking_id'))
            ->orderBy('id')->limit($limit)->get()
            ->each(function (Booking $b) use (&$n, $today) {
                $q = $this->quote($b);
                if (! $q || $q['when'] !== 'trip_completed') {
                    return;
                }
                $ended = $b->travel_date_end ?? $b->travel_date_start ?? $b->created_at;
                if ($ended && $ended->copy()->startOfDay()->addDays(max(0, $q['delay_days']))->gt($today)) {
                    return;
                }
                if ($this->earn($b)) {
                    $n++;
                }
            });

        return $n;
    }

    /** A cancelled or refunded booking takes back its earned points (and any referral bonus it triggered). */
    public function reverse(Booking $booking): void
    {
        LoyaltyPoint::query()->where('booking_id', $booking->id)->whereIn('reason', ['earn', 'referral'])->get()
            ->groupBy('user_id')->each(function ($rows, $uid) use ($booking) {
                if (LoyaltyPoint::query()->where('booking_id', $booking->id)->where('user_id', $uid)->where('reason', 'reverse')->exists()) {
                    return;
                }
                LoyaltyPoint::query()->create([
                    'user_id' => $uid, 'tenant_id' => $rows->first()->tenant_id, 'points' => -$rows->sum('points'), 'reason' => 'reverse',
                    'booking_id' => $booking->id, 'note' => 'Booking '.$booking->booking_code.' cancelled',
                ]);
            });
    }

    /** First completed booking of a referred customer rewards both people once. */
    protected function rewardReferral(User $user, Booking $booking, array $c): void
    {
        $r = $c['referral'] ?? [];
        if (empty($r['enabled']) || ! $user->referred_by_user_id || (float) $booking->total_amount < (float) ($r['min_booking_amount'] ?? 0)) {
            return;
        }
        if (LoyaltyPoint::query()->where('user_id', $user->id)->where('reason', 'referral')->exists()) {
            return;
        }
        $referrer = User::query()->find($user->referred_by_user_id);
        $expires = now()->addMonths((int) ($c['expiry_months'] ?? 12));
        if ((int) ($r['referee_points'] ?? 0) > 0) {
            LoyaltyPoint::query()->create(['user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'points' => (int) $r['referee_points'], 'reason' => 'referral', 'booking_id' => $booking->id, 'note' => 'Welcome bonus for joining with a referral', 'expires_at' => $expires]);
        }
        if ($referrer && ! $referrer->erased_at && (int) ($r['referrer_points'] ?? 0) > 0) {
            LoyaltyPoint::query()->create(['user_id' => $referrer->id, 'tenant_id' => $referrer->tenant_id, 'points' => (int) $r['referrer_points'], 'reason' => 'referral', 'booking_id' => $booking->id, 'note' => 'Your friend '.Str::of($user->name)->before(' ').' made their first booking', 'expires_at' => $expires]);
        }
    }

    // ------------------------------------------------------------ using points at checkout

    /** The amount the redeem cap is a % of: fare + add-ons − coupon (never TCS). */
    public static function redeemBase(Booking $booking): float
    {
        return max(0.0, (float) $booking->gross_amount + (float) $booking->extras_amount - (float) $booking->discount_amount);
    }

    /**
     * What this customer may use on this held booking.
     *
     * @return array{available: bool, reason: ?string, balance: int, max_points: int, min_points: int, point_value: float, max_percent: float, applied_points: int, applied_amount: string}
     */
    public function optionsFor(Booking $booking, User $user): array
    {
        $balance = self::eligible($user) ? $this->balance($user) : 0;
        $applied = (int) $booking->loyalty_points_used;
        $out = ['available' => false, 'reason' => null, 'balance' => $balance, 'max_points' => 0, 'min_points' => 0, 'point_value' => 0.0, 'max_percent' => 0.0,
            'applied_points' => $applied, 'applied_amount' => number_format((float) $booking->loyalty_discount, 2, '.', '')];
        $p = $this->programmeForUser($user);
        if (! $p) {
            $out['reason'] = self::eligible($user) ? 'Points are not available on this site.' : 'Sign in to your account to use points.';

            return $out;
        }
        $c = $p['config'];
        $svc = (array) ($c['services'][$booking->module] ?? []);
        $value = (float) ($c['point_value'] ?? 0);
        $pct = (float) ($svc['max_redeem_percent'] ?? 0);
        $out['point_value'] = $value;
        $out['max_percent'] = $pct;
        $out['min_points'] = (int) ($c['min_redeem_points'] ?? 0);
        if (empty($c['redeem_at_checkout']) || empty($svc['enabled']) || $pct <= 0 || $value <= 0) {
            $out['reason'] = 'Points cannot be used on this booking.';

            return $out;
        }
        if ((int) $booking->created_by_user_id !== (int) $user->id) {
            $out['reason'] = 'Only the customer who made this booking can use points on it.';

            return $out;
        }
        $cap = (int) floor(self::redeemBase($booking) * $pct / 100 / $value + 1e-9);
        // With the coupon, points can still never take the booking below cost
        // (Booking::promotionAllowance()).
        $cap = min($cap, (int) floor((float) (string) $booking->promotionRoomLeft(false) / $value + 1e-9));
        // Points already on this booking count towards what is available.
        $out['max_points'] = max(0, min($cap, $balance + $applied));
        if ($out['max_points'] < $out['min_points']) {
            $out['reason'] = $balance + $applied < $out['min_points']
                ? "You need at least {$out['min_points']} points to use them."
                : 'This booking is too small to use points on.';

            return $out;
        }
        $out['available'] = true;

        return $out;
    }

    /** Use $points on a held booking (0 removes them). The points leave the balance now and come back if the booking is not paid. */
    public function applyToBooking(Booking $booking, User $user, int $points): Booking
    {
        abort_if($booking->status !== Booking::STATUS_HELD, 409, 'Points can only be used while the booking is waiting for payment.');

        return DB::transaction(function () use ($booking, $user, $points) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $booking = Booking::withoutTenantScope()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_if($booking->status !== Booking::STATUS_HELD, 409, 'Points can only be used while the booking is waiting for payment.');
            // A card payment already opened at the gateway is for the old
            // amount: the points cannot change under it.
            abort_if(\App\Domains\Payments\Models\PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
                ->where('status', \App\Domains\Payments\Models\PaymentTransaction::STATUS_INITIATED)->whereNotNull('gateway_order_id')
                ->where('updated_at', '>', now()->subMinutes(30))->exists(), 409, 'A payment for this booking has already started. Finish it, or try again in 30 minutes.');
            if ($points > 0) {
                $o = $this->optionsFor($booking, $user);
                abort_unless($o['available'], 422, $o['reason'] ?? 'Points cannot be used on this booking.');
                abort_if($points < $o['min_points'], 422, "Use at least {$o['min_points']} points.");
                abort_if($points > $o['max_points'], 422, "You can use up to {$o['max_points']} points on this booking.");
            }
            $this->releaseFromBooking($booking, 'Points removed from booking '.$booking->booking_code);
            if ($points > 0) {
                $amount = round($points * (float) $this->programmeForUser($user)['config']['point_value'], 2);
                LoyaltyPoint::query()->create(['user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'points' => -$points, 'reason' => 'checkout', 'booking_id' => $booking->id, 'note' => 'Used on booking '.$booking->booking_code]);
                $booking->loyalty_points_used = $points;
                $booking->loyalty_discount = number_format($amount, 2, '.', '');
            }
            $booking->total_amount = $booking->recalculateTotal();
            $booking->save();

            return $booking;
        });
    }

    /**
     * After a coupon or a fare change, keep the points within the cap:
     * fewer points if needed, none if below the minimum.
     */
    public function refit(Booking $booking): Booking
    {
        $used = (int) $booking->loyalty_points_used;
        if ($used <= 0 || $booking->status !== Booking::STATUS_HELD || ! $booking->createdBy) {
            return $booking;
        }
        $o = $this->optionsFor($booking, $booking->createdBy);
        if ($o['available'] && $used <= $o['max_points']) {
            return $booking;
        }

        return $this->applyToBooking($booking, $booking->createdBy, $o['available'] ? $o['max_points'] : 0);
    }

    /**
     * Give back the points used on a booking (removed at checkout, or the
     * booking was cancelled, failed or refunded). Clears them from the
     * booking only while it is unpaid; a paid booking keeps its record of
     * what was used.
     */
    public function releaseFromBooking(Booking $booking, ?string $note = null): int
    {
        $out = $this->outstandingCheckout($booking);
        if ($out['points'] > 0) {
            $c = $this->programmeForUser(User::query()->find($out['user_id']))['config'] ?? $this->settings();
            LoyaltyPoint::query()->create([
                'user_id' => $out['user_id'], 'tenant_id' => $out['tenant_id'], 'points' => $out['points'], 'reason' => 'return', 'booking_id' => $booking->id,
                'note' => $note ?? 'Points given back: booking '.$booking->booking_code.' '.$booking->status,
                'expires_at' => now()->addMonths((int) ($c['expiry_months'] ?? 12)),
            ]);
        }
        if ($booking->status === Booking::STATUS_HELD || $booking->status === Booking::STATUS_CART) {
            $booking->loyalty_points_used = 0;
            $booking->loyalty_discount = '0.00';
        }

        return $out['points'];
    }

    /** Points taken for this booking and not yet given back. */
    protected function outstandingCheckout(Booking $booking): array
    {
        $rows = LoyaltyPoint::query()->where('booking_id', $booking->id)->whereIn('reason', ['checkout', 'return'])->get();
        $first = $rows->firstWhere('reason', 'checkout');

        return ['points' => -(int) $rows->sum('points'), 'user_id' => $first?->user_id, 'tenant_id' => $first?->tenant_id];
    }

    /**
     * Called for every status change (BookingLifecycle). Ended bookings
     * give used points back and lose earned ones; a booking that comes
     * back to life (a failed one issued by hand) takes its points again.
     */
    public function onStatusChange(Booking $booking, string $to): void
    {
        if (in_array($to, [Booking::STATUS_CANCELLED, Booking::STATUS_FAILED, Booking::STATUS_REFUNDED], true)) {
            $this->releaseFromBooking($booking);
            $this->reverse($booking);

            return;
        }
        if (in_array($to, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true) && (int) $booking->loyalty_points_used > 0) {
            $out = $this->outstandingCheckout($booking);
            $missing = (int) $booking->loyalty_points_used - $out['points'];
            if ($missing > 0 && $booking->created_by_user_id) {
                $u = User::query()->find($booking->created_by_user_id);
                LoyaltyPoint::query()->create(['user_id' => $u->id, 'tenant_id' => $u->tenant_id, 'points' => -$missing, 'reason' => 'checkout', 'booking_id' => $booking->id, 'note' => 'Used on booking '.$booking->booking_code]);
            }
        }
        if ($to === Booking::STATUS_TICKETED || ($to === Booking::STATUS_CONFIRMED && in_array($booking->module, \App\Domains\Booking\Services\BookingLifecycle::CONFIRM_ONLY_MODULES, true))) {
            if ($this->earnsOnConfirm($booking)) {
                $this->earn($booking);
            }
        }
    }

    // ------------------------------------------------------------ wallet transfer, expiry, admin

    /** Turn points into wallet money (only when the programme allows it). Returns the amount credited. */
    public function redeem(User $user, int $points): string
    {
        $p = $this->programmeForUser($user);
        abort_unless($p, 422, 'Loyalty points are not available right now.');
        $c = $p['config'];
        abort_if(empty($c['wallet_transfer']), 422, 'Points can be used at checkout when you pay for a booking.');
        abort_if($points < (int) ($c['min_redeem_points'] ?? 0), 422, 'You can use at least '.(int) $c['min_redeem_points'].' points at a time.');

        return DB::transaction(function () use ($user, $points, $c) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            abort_if($points > $this->balance($user), 422, 'You do not have that many points.');
            $amount = number_format(round($points * (float) ($c['point_value'] ?? 0.25), 2), 2, '.', '');
            $row = LoyaltyPoint::query()->create(['user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'points' => -$points, 'reason' => 'redeem', 'note' => "Moved to wallet ({$amount})"]);
            $wallet = Wallet::query()->firstOrCreate(['tenant_id' => $user->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);
            app(WalletService::class)->credit($wallet, $amount, self::REF_LOYALTY, $row->id, "{$points} loyalty points", $user->id);

            return $amount;
        });
    }

    /** Admin correction (goodwill points, or taking points back). Never takes a balance below zero. */
    public function adjust(User $user, int $points, string $note, ?int $byUserId = null): LoyaltyPoint
    {
        abort_unless(self::eligible($user), 422, 'Points are only for customer accounts.');
        abort_if($points === 0, 422, 'Enter a number of points other than 0.');

        return DB::transaction(function () use ($user, $points, $note, $byUserId) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            abort_if($points < 0 && -$points > $this->balance($user), 422, 'The customer only has '.$this->balance($user).' points.');
            $c = $this->programmeFor($user->tenant)['config'];

            return LoyaltyPoint::query()->create([
                'user_id' => $user->id, 'tenant_id' => $user->tenant_id, 'points' => $points, 'reason' => 'adjust',
                'note' => Str::limit($note, 150, '').($byUserId ? ' (by staff #'.$byUserId.')' : ''),
                'expires_at' => $points > 0 ? now()->addMonths((int) ($c['expiry_months'] ?? 12)) : null,
            ]);
        });
    }

    /** Points earned more than expiry_months ago that were not used are removed (oldest used first). */
    public function expire(): int
    {
        $n = 0;
        $users = LoyaltyPoint::query()->where('points', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<=', now())->distinct()->pluck('user_id');
        foreach ($users as $uid) {
            $expiredEarned = (int) LoyaltyPoint::query()->where('user_id', $uid)->where('points', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<=', now())->sum('points');
            $used = -(int) LoyaltyPoint::query()->where('user_id', $uid)->where('points', '<', 0)->sum('points');
            $balance = (int) LoyaltyPoint::query()->where('user_id', $uid)->sum('points');
            $toExpire = min($balance, max(0, $expiredEarned - $used));
            if ($toExpire > 0) {
                LoyaltyPoint::query()->create(['user_id' => $uid, 'tenant_id' => (int) User::query()->whereKey($uid)->value('tenant_id'), 'points' => -$toExpire, 'reason' => 'expire', 'note' => 'Points older than the expiry period']);
                $n++;
            }
        }

        return $n;
    }

    /**
     * Points that will expire in the next $days days if not used (same
     * oldest-first rule as expire()).
     */
    public function expiringSoon(User $user, int $days = 30): array
    {
        $rows = LoyaltyPoint::query()->where('user_id', $user->id)->get(['points', 'expires_at']);
        $used = -(int) $rows->where('points', '<', 0)->sum('points');
        $balance = (int) $rows->sum('points');
        $earned = $rows->where('points', '>', 0)->whereNotNull('expires_at')->sortBy('expires_at');
        $cut = now()->addDays($days);
        $soon = 0;
        $first = null;
        $left = $used;
        foreach ($earned as $r) {
            $take = min($left, $r->points);
            $left -= $take;
            $rest = $r->points - $take;
            if ($rest > 0 && $r->expires_at <= $cut) {
                $soon += $rest;
                $first ??= $r->expires_at;
            }
        }

        return ['points' => min($soon, max(0, $balance)), 'first_date' => $first?->toDateString()];
    }

    /** Paid bookings whose points are still to come (after the trip). */
    public function pending(User $user): array
    {
        if (! self::eligible($user)) {
            return ['points' => 0, 'bookings' => []];
        }
        $rows = Booking::withoutTenantScope()->notImported()->where('created_by_user_id', $user->id)
            ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])
            ->whereNotIn('id', LoyaltyPoint::query()->select('booking_id')->where('user_id', $user->id)->where('reason', 'earn')->whereNotNull('booking_id'))
            ->whereRaw('COALESCE(travel_date_end, travel_date_start, DATE(created_at)) >= ?', [now()->subDays(45)->toDateString()])
            ->orderBy('travel_date_start')->limit(50)->get();
        $list = [];
        foreach ($rows as $b) {
            $q = $this->quote($b, $user);
            if (! $q || $q['points'] <= 0) {
                continue;
            }
            $ended = $b->travel_date_end ?? $b->travel_date_start ?? $b->created_at;
            $list[] = ['booking_id' => $b->id, 'booking_code' => $b->booking_code, 'module' => $b->module, 'points' => $q['points'], 'campaign' => $q['campaign'],
                'arrives_on' => $ended ? $ended->copy()->addDays(max(0, $q['delay_days']))->toDateString() : null];
        }

        return ['points' => array_sum(array_column($list, 'points')), 'bookings' => $list];
    }
}
