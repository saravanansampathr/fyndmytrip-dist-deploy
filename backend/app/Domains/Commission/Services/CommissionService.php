<?php

namespace App\Domains\Commission\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Platform Roadmap Phase 7 — "Commission tracking per channel... calculated
 * and recorded distinctly from markup." Applies the nearest matching active
 * CommissionRule found by walking the booking tenant's ancestor chain
 * (parent, grandparent, ... up to Master) and credits the amount straight
 * to that BOOKING'S OWN tenant's wallet (WalletLedgerEntry::
 * REF_COMMISSION_PAYOUT) — the reseller (agent/sub-agent/white-label
 * operator/API partner) that actually sold the booking is who gets
 * rewarded, not whoever granted the rule.
 *
 * Deliberately mirrors App\Domains\Cashback\Services\CashbackService's
 * shape (same idempotency guard, same DB::transaction credit pattern) —
 * called once, from the same shared "booking just ticketed" finalize step
 * in every booking controller, right alongside applyCashback().
 *
 * Unlike MarkupService, there is no ceiling walk: markup flows UP the
 * chain as a cost, so a child tenant must never be able to configure its
 * way past what a parent allows it to charge. Commission flows DOWN the
 * chain as a reward instead, so that "child can't out-configure parent"
 * concern doesn't apply here — whichever ancestor is nearest with an
 * active matching rule is simply the one whose rule is used.
 */
class CommissionService
{
    public function __construct(
        protected WalletService $walletService,
        protected TenantService $tenantService,
    ) {}

    /**
     * Idempotent: a booking that already has a commission_credits row is
     * left alone, so calling this more than once for the same booking
     * never double-credits the wallet.
     */
    public function applyCommission(Booking $booking): ?WalletLedgerEntry
    {
        if (CommissionCredit::query()->where('booking_id', $booking->id)->exists()) {
            return null;
        }

        $tenant = $booking->tenant;

        // Nobody sits above Master to reward it — a booking made directly
        // under the platform's own tenant earns no commission.
        if (! $tenant || $tenant->type === Tenant::TYPE_MASTER) {
            return null;
        }

        $rule = $this->bestRuleFor($booking, $tenant);

        if (! $rule) {
            return null;
        }

        $amount = $this->computeAmount($rule, $booking);

        if (BigDecimal::of($amount)->isLessThanOrEqualTo(0)) {
            return null;
        }

        $tds = $this->tdsFor($tenant, $amount);
        $net = (string) BigDecimal::of($amount)->minus($tds['amount'])->toScale(2, RoundingMode::HALF_UP);

        return DB::transaction(function () use ($rule, $booking, $tenant, $amount, $tds, $net) {
            $wallet = Wallet::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'owner_type' => Wallet::OWNER_TENANT,
                'owner_id' => $tenant->id,
            ]);

            $entry = $this->walletService->credit(
                $wallet,
                $net,
                WalletLedgerEntry::REF_COMMISSION_PAYOUT,
                $booking->id,
                "Commission for booking {$booking->booking_reference} ({$rule->name})"
                    .($tds['amount'] !== '0.00' ? " less TDS {$tds['amount']} @ {$tds['rate']}%" : ''),
                null,
            );

            CommissionCredit::query()->create([
                'booking_id' => $booking->id,
                'commission_rule_id' => $rule->id,
                'wallet_ledger_entry_id' => $entry->id,
                'amount' => $net,
                'gross_amount' => $amount,
                'tds_amount' => $tds['amount'],
                'tds_rate' => $tds['rate'],
                'pan' => $tds['pan'],
                'financial_year' => \App\Domains\Settings\Services\TaxService::financialYear(now()),
            ]);

            // Kept in sync so Reports (which already sums Booking::commission_amount)
            // and any other existing reader of this column keep working
            // without changes now that it's finally a real, non-zero value.
            $booking->update(['commission_amount' => $amount]);

            return $entry;
        });
    }

    /**
     * Takes back the commission credited for a booking that has been
     * cancelled or refunded. Safe to call from every cancellation and refund
     * path: a credit is reversed at most once. Debits what was actually
     * credited (commission less TDS). If the partner's wallet can't cover it
     * the booking gets a note for finance and the credit stays open, so a
     * later call (or staff) can still recover it.
     */
    public function reverseCommission(Booking $booking, ?\App\Models\User $by = null, ?string $reason = null): ?WalletLedgerEntry
    {
        return DB::transaction(function () use ($booking, $by, $reason) {
            $credit = CommissionCredit::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
            if (! $credit || $credit->isReversed() || BigDecimal::of((string) $credit->amount)->isLessThanOrEqualTo(0)) {
                return null;
            }

            $walletId = WalletLedgerEntry::query()->whereKey($credit->wallet_ledger_entry_id)->value('wallet_id');
            $wallet = $walletId ? Wallet::withoutTenantScope()->find($walletId) : null;
            // Part may already have come back when some travellers were cancelled on their own.
            $due = BigDecimal::of((string) $credit->amount)->minus((string) ($booking->metadata['commission_reversed_partial'] ?? '0'));
            if ($due->isLessThanOrEqualTo(0)) {
                $credit->update(['reversed_at' => now(), 'reversed_amount' => $credit->amount, 'reversal_ledger_entry_id' => null]);
                $booking->update(['commission_amount' => 0]);

                return null;
            }

            try {
                if (! $wallet) {
                    throw new \RuntimeException('partner wallet not found');
                }
                $entry = $this->walletService->debit(
                    $wallet,
                    (string) $due->toScale(2),
                    WalletLedgerEntry::REF_ADJUSTMENT,
                    $booking->id,
                    "Commission reversed: booking {$booking->booking_reference} was ".($reason ?? 'cancelled'),
                    $by?->id,
                );
            } catch (\Throwable $e) {
                \App\Domains\Booking\Models\BookingEvent::log($booking->id, \App\Domains\Booking\Models\BookingEvent::TYPE_MANUAL_NOTE, "Commission of {$credit->amount} could not be reversed automatically ({$e->getMessage()}). Please adjust the partner wallet.", $by);

                return null;
            }

            $credit->update(['reversed_at' => now(), 'reversed_amount' => $credit->amount, 'reversal_ledger_entry_id' => $entry->id]);
            $booking->update(['commission_amount' => 0]);

            return $entry;
        });
    }

    /**
     * The nearest ancestor (parent, then grandparent, ... up to Master) that
     * has an active rule matching this booking's tenant type + module +
     * domestic/international scope. Self is excluded — a tenant doesn't
     * grant itself commission.
     */
    /**
     * TDS on this commission (s.194H): nothing until the agent's commission
     * for the financial year passes the threshold; when it does, TDS is
     * also taken on the earlier commission of that year not yet taxed.
     *
     * @return array{amount: string, rate: ?string, pan: ?string}
     */
    public function tdsFor(Tenant $tenant, string $amount): array
    {
        $cfg = (array) app(\App\Domains\Settings\Services\SettingsService::class)->value('tax', 'tds', []);
        $pan = $tenant->pan ? strtoupper($tenant->pan) : null;
        if (empty($cfg['enabled'])) {
            return ['amount' => '0.00', 'rate' => null, 'pan' => $pan];
        }
        $fy = \App\Domains\Settings\Services\TaxService::financialYear(now());
        $earlier = CommissionCredit::query()->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->where('bookings.tenant_id', $tenant->id)->where('commission_credits.financial_year', $fy)
            // Commission taken back on a cancelled booking was never earned.
            ->whereNull('commission_credits.reversed_at');
        $yearSoFar = BigDecimal::of((string) ((clone $earlier)->sum(DB::raw('COALESCE(commission_credits.gross_amount, commission_credits.amount)')) ?: 0));
        $untaxed = BigDecimal::of((string) ((clone $earlier)->where('commission_credits.tds_amount', 0)->sum(DB::raw('COALESCE(commission_credits.gross_amount, commission_credits.amount)')) ?: 0));
        $threshold = BigDecimal::of((string) ($cfg['threshold'] ?? 0));
        $after = $yearSoFar->plus($amount);
        if ($after->isLessThanOrEqualTo($threshold)) {
            return ['amount' => '0.00', 'rate' => null, 'pan' => $pan];
        }
        $base = BigDecimal::of($amount)->plus($yearSoFar->isLessThanOrEqualTo($threshold) ? $untaxed : BigDecimal::zero());
        $rate = (string) ($pan ? ($cfg['rate'] ?? 2) : ($cfg['rate_no_pan'] ?? 20));
        $tds = $base->multipliedBy($rate)->dividedBy(100, 2, RoundingMode::HALF_UP);
        // Never take more than this commission itself.
        if ($tds->isGreaterThan($amount)) {
            $tds = BigDecimal::of($amount);
        }

        return ['amount' => (string) $tds->toScale(2), 'rate' => $rate, 'pan' => $pan];
    }

    public function bestRuleFor(Booking $booking, Tenant $tenant): ?CommissionRule
    {
        $ancestorIds = $this->tenantService->getAncestorIds($tenant);
        $ancestorIds = array_values(array_diff($ancestorIds, [$tenant->id]));

        if (empty($ancestorIds)) {
            return null;
        }

        $isInternational = (bool) $booking->is_international;
        $product = \App\Domains\Pricing\Services\ProductMatch::forBooking($booking);

        $rules = CommissionRule::withoutTenantScope()
            ->whereIn('tenant_id', $ancestorIds)
            ->where('applies_to_type', $tenant->type)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->where(fn ($q) => $q->whereNull('module')->orWhere('module', $booking->module))
            ->get()
            ->filter(function (CommissionRule $r) use ($isInternational, $booking, $tenant, $product) {
                if ($r->booking_scope === CommissionRule::SCOPE_DOMESTIC && $isInternational) {
                    return false;
                }
                if ($r->booking_scope === CommissionRule::SCOPE_INTERNATIONAL && ! $isInternational) {
                    return false;
                }
                // Targeted rules: one account, one supplier, one airline / operator / hotel.
                if ($r->target_tenant_id !== null && (int) $r->target_tenant_id !== (int) $tenant->id) {
                    return false;
                }
                if ($r->supplier_code !== null && strtoupper((string) $r->supplier_code) !== strtoupper((string) $booking->supplier_code)) {
                    return false;
                }

                return \App\Domains\Pricing\Services\ProductMatch::matches($r->product_codes, $product);
            })
            // Within one tenant the most specific rule wins: account > airline/operator/hotel >
            // service > supplier > domestic/international; ties go to the newest rule.
            ->sortByDesc(fn (CommissionRule $r) => [self::specificity($r), $r->id]);

        $byTenant = $rules->groupBy('tenant_id')->map(fn ($group) => $group->first());

        foreach ($ancestorIds as $id) {
            if ($byTenant->has($id)) {
                return $byTenant->get($id);
            }
        }

        return null;
    }

    public static function specificity(CommissionRule $r): int
    {
        return ($r->target_tenant_id !== null ? 16 : 0)
            + (! empty($r->product_codes) ? 8 : 0)
            + ($r->module !== null ? 4 : 0)
            + ($r->supplier_code !== null ? 2 : 0)
            + ($r->booking_scope !== CommissionRule::SCOPE_BOTH ? 1 : 0);
    }

    public function computeAmount(CommissionRule $rule, Booking $booking): string
    {
        $amount = match ($rule->rule_type) {
            CommissionRule::TYPE_PERCENTAGE => BigDecimal::of((string) $booking->gross_amount)
                ->multipliedBy($rule->value())
                ->dividedBy(100, 4, RoundingMode::HALF_UP),
            CommissionRule::TYPE_FLAT_PER_PNR => BigDecimal::of($rule->value()),
            CommissionRule::TYPE_FLAT_PER_PAX => BigDecimal::of($rule->value())
                ->multipliedBy(max(1, (int) $booking->passenger_count)),
            default => BigDecimal::of('0.00'),
        };

        if ($rule->max_commission_amount !== null) {
            $cap = BigDecimal::of((string) $rule->max_commission_amount);

            if ($amount->isGreaterThan($cap)) {
                $amount = $cap;
            }
        }

        // Commission is a reward carved out of what the platform earns on
        // this booking, so it should never exceed the booking's own markup
        // — a channel can't be paid more than the margin the booking
        // actually generated.
        // Savings already given on the booking (coupon, points) come out of
        // that same margin first, so together they never take the booking
        // below cost (audit 29 Dec 2026, ACC-4).
        $marginCeiling = BigDecimal::of((string) $booking->markup_amount)
            ->minus((string) ($booking->discount_amount ?? '0'))
            ->minus((string) ($booking->loyalty_discount ?? '0'));
        if ($marginCeiling->isNegative()) {
            $marginCeiling = BigDecimal::zero();
        }

        if ($amount->isGreaterThan($marginCeiling)) {
            $amount = $marginCeiling;
        }

        return (string) $amount->toScale(2, RoundingMode::HALF_UP);
    }
}
