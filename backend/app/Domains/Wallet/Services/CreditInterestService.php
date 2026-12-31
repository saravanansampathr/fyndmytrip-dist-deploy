<?php

namespace App\Domains\Wallet\Services;

use App\Domains\Wallet\Models\CreditInterestAccrual;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Interest on overdue partner credit, as the Partner terms set it: 18% a year
 * (config credit.overdue_interest_percent) on the credit still drawn after its due
 * date, counted per day. Payment on the due date itself carries no interest.
 *
 *  - accrue():  the nightly job writes one row per overdue wallet for the day.
 *  - charge():  staff post what has built up to the wallet as one debit.
 *  - waive():   staff let it go, with a reason. No money moves.
 */
class CreditInterestService
{
    public function __construct(protected WalletService $wallets) {}

    public function ratePercent(): float
    {
        return (float) config('credit.overdue_interest_percent', 18);
    }

    /** Writes the interest for one day. Safe to run again for the same day. Returns how many wallets got a row. */
    public function accrue(Carbon $day): int
    {
        $day = $day->copy()->startOfDay();
        $rate = $this->ratePercent();
        if ($rate <= 0) {
            return 0;
        }
        $made = 0;
        Wallet::withoutTenantScope()
            ->where('owner_type', Wallet::OWNER_USER)
            ->where('balance', '<', 0)
            ->whereNotNull('credit_next_due_at')
            ->whereDate('credit_next_due_at', '<', $day->toDateString())
            ->orderBy('id')
            ->each(function (Wallet $w) use ($day, $rate, &$made) {
                $overdue = BigDecimal::of((string) $w->balance)->negated();
                $amount = $overdue->multipliedBy((string) $rate)->dividedBy('36500', 2, RoundingMode::HALF_UP);
                if ($amount->isLessThanOrEqualTo(0)) {
                    return;
                }
                if (CreditInterestAccrual::query()->where('wallet_id', $w->id)->whereDate('accrued_on', $day->toDateString())->exists()) {
                    return;
                }
                CreditInterestAccrual::query()->create([
                    'wallet_id' => $w->id, 'accrued_on' => $day->toDateString(), 'tenant_id' => $w->tenant_id,
                    'due_date' => $w->credit_next_due_at->toDateString(), 'overdue_amount' => (string) $overdue->toScale(2),
                    'rate_percent' => $rate, 'amount' => (string) $amount,
                ]);
                $made++;
            });

        return $made;
    }

    /** @return array{amount: string, days: int, from: ?string, to: ?string, rate_percent: float} */
    public function openSummary(Wallet $wallet): array
    {
        $q = CreditInterestAccrual::query()->where('wallet_id', $wallet->id)->open();
        $row = (clone $q)->selectRaw('COALESCE(SUM(amount),0) AS total, COUNT(*) AS days, MIN(accrued_on) AS first_day, MAX(accrued_on) AS last_day')->first();

        return [
            'amount' => number_format((float) ($row->total ?? 0), 2, '.', ''),
            'days' => (int) ($row->days ?? 0),
            'from' => $row->first_day ? Carbon::parse($row->first_day)->toDateString() : null,
            'to' => $row->last_day ? Carbon::parse($row->last_day)->toDateString() : null,
            'rate_percent' => $this->ratePercent(),
        ];
    }

    /**
     * Posts every open day as one debit on the wallet. The debit has to fit the wallet's
     * credit room like any other: when it doesn't, nothing changes and the caller says so.
     *
     * @throws \App\Domains\Wallet\Exceptions\InsufficientBalanceException
     */
    public function charge(Wallet $wallet, User $by): ?WalletLedgerEntry
    {
        return DB::transaction(function () use ($wallet, $by) {
            $rows = CreditInterestAccrual::query()->where('wallet_id', $wallet->id)->open()->lockForUpdate()->orderBy('accrued_on')->get();
            if ($rows->isEmpty()) {
                return null;
            }
            $total = $rows->reduce(fn (BigDecimal $c, $r) => $c->plus((string) $r->amount), BigDecimal::zero())->toScale(2);
            $remarks = sprintf('Interest on overdue credit, %s to %s (%d days at %s%% a year)',
                $rows->first()->accrued_on->format('d M Y'), $rows->last()->accrued_on->format('d M Y'), $rows->count(), rtrim(rtrim((string) $rows->first()->rate_percent, '0'), '.'));
            $entry = $this->wallets->debit($wallet, (string) $total, WalletLedgerEntry::REF_CREDIT_INTEREST, null, $remarks, $by->id);
            CreditInterestAccrual::query()->whereIn('id', $rows->pluck('id'))
                ->update(['charged_at' => now(), 'wallet_ledger_entry_id' => $entry->id, 'settled_by_user_id' => $by->id]);

            return $entry;
        });
    }

    /** Lets every open day go. Returns the amount waived. */
    public function waive(Wallet $wallet, User $by, string $reason): string
    {
        return DB::transaction(function () use ($wallet, $by, $reason) {
            $q = CreditInterestAccrual::query()->where('wallet_id', $wallet->id)->open()->lockForUpdate();
            $total = number_format((float) (clone $q)->sum('amount'), 2, '.', '');
            $q->update(['waived_at' => now(), 'settled_by_user_id' => $by->id, 'waive_reason' => mb_substr($reason, 0, 255)]);

            return $total;
        });
    }
}
