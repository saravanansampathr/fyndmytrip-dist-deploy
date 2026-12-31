<?php

namespace App\Domains\PartnerFinance\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\CreditInterestService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;

/**
 * Credit bills with ageing (gap 28 of the TripJack comparison).
 *
 * A partner wallet only goes below zero when the partner uses credit. Each
 * debit that the wallet's own money did not cover is a credit bill; money
 * coming in (deposits, refunds, commission) pays the oldest bill first
 * (first in, first out), the way an accountant reads a bill-wise ledger.
 * Nothing is stored: the bills are worked out from the wallet's ledger, so
 * they always agree with the balance.
 *
 * Due date per bill: the bill date plus the wallet's credit terms (weekly 7
 * days, fortnightly 14, monthly 30). Without terms, the wallet's own due date
 * (credit_next_due_at) when set, otherwise the bill date.
 */
class CreditBillService
{
    public const BUCKETS = ['0-15', '16-30', '31-45', '46-60', '60+'];

    public function __construct(protected CreditInterestService $interest) {}

    /**
     * @return array{bills: array<int, array>, ageing: array<string, string>, summary: array}
     */
    public function forWallet(Wallet $wallet, bool $includeSettled = false, ?Carbon $asOf = null): array
    {
        $asOf ??= now();
        $open = [];      // bills still owed, oldest first
        $settled = [];
        $own = BigDecimal::zero(); // the wallet's own money not yet used

        $entries = WalletLedgerEntry::query()->where('wallet_id', $wallet->id)->orderBy('created_at')->orderBy('id')->get();
        foreach ($entries as $e) {
            $amount = BigDecimal::of((string) $e->amount);
            if ($e->entry_type === WalletLedgerEntry::CREDIT) {
                while ($amount->isGreaterThan(0) && $open) {
                    $pay = $amount->isLessThan($open[0]['outstanding']) ? $amount : $open[0]['outstanding'];
                    $open[0]['outstanding'] = $open[0]['outstanding']->minus($pay);
                    $amount = $amount->minus($pay);
                    if ($open[0]['outstanding']->isZero()) {
                        $open[0]['settled_on'] = Carbon::parse($e->created_at)->toDateString();
                        $settled[] = array_shift($open);
                    }
                }
                $own = $own->plus($amount);

                continue;
            }
            // A debit: the wallet's own money first, the rest is on credit.
            $fromOwn = $own->isLessThan($amount) ? $own : $amount;
            $own = $own->minus($fromOwn);
            $onCredit = $amount->minus($fromOwn);
            if ($onCredit->isGreaterThan(0)) {
                $open[] = ['entry' => $e, 'amount' => $onCredit, 'outstanding' => $onCredit, 'settled_on' => null];
            }
        }

        $bookingIds = collect($open)->merge($settled)->map(fn ($b) => $b['entry']->reference_type === WalletLedgerEntry::REF_BOOKING_PAYMENT ? $b['entry']->reference_id : null)->filter()->unique();
        $bookings = Booking::withoutTenantScope()->whereIn('id', $bookingIds)->get(['id', 'booking_reference', 'booking_code', 'module'])->keyBy('id');

        $ageing = array_fill_keys(self::BUCKETS, BigDecimal::zero());
        $overdue = BigDecimal::zero();
        $rows = [];
        foreach ($open as $b) {
            $row = $this->row($b, $wallet, $asOf, $bookings);
            $ageing[$row['bucket']] = $ageing[$row['bucket']]->plus($b['outstanding']);
            if ($row['overdue']) {
                $overdue = $overdue->plus($b['outstanding']);
            }
            $rows[] = $row;
        }
        if ($includeSettled) {
            foreach (array_slice(array_reverse($settled), 0, 200) as $b) {
                $rows[] = $this->row($b, $wallet, $asOf, $bookings);
            }
        }

        $limit = BigDecimal::of((string) $wallet->credit_limit);
        $balance = BigDecimal::of((string) $wallet->balance);
        $used = $balance->isNegative() ? $balance->negated() : BigDecimal::zero();

        return [
            'bills' => $rows,
            'ageing' => array_map(fn (BigDecimal $v) => (string) $v->toScale(2), $ageing),
            'summary' => [
                'credit_limit' => (string) $limit->toScale(2),
                'credit_used' => (string) $used->toScale(2),
                'credit_available' => (string) ($limit->minus($used)->isNegative() ? BigDecimal::zero() : $limit->minus($used))->toScale(2),
                'overdue' => (string) $overdue->toScale(2),
                'open_bills' => count($open),
                'credit_terms' => $wallet->credit_terms,
                'next_due_date' => $wallet->credit_next_due_at?->toDateString(),
                'interest_open' => $this->interest->openSummary($wallet),
                'currency' => $wallet->currency,
            ],
        ];
    }

    protected function row(array $b, Wallet $wallet, Carbon $asOf, $bookings): array
    {
        /** @var WalletLedgerEntry $e */
        $e = $b['entry'];
        $date = Carbon::parse($e->created_at)->startOfDay();
        $days = (int) $date->diffInDays($asOf->copy()->startOfDay());
        $due = $this->dueDate($date, $wallet);
        $booking = $e->reference_type === WalletLedgerEntry::REF_BOOKING_PAYMENT ? $bookings->get($e->reference_id) : null;
        $outstanding = $b['outstanding'];

        return [
            'bill_number' => 'CB-'.$wallet->id.'-'.$e->id,
            'date' => $date->toDateString(),
            'description' => (string) $e->remarks,
            'type' => $e->reference_type,
            'booking' => $booking ? ($booking->booking_code ?: $booking->booking_reference) : null,
            'module' => $booking?->module,
            'amount' => (string) $b['amount']->toScale(2),
            'outstanding' => (string) $outstanding->toScale(2),
            'settled_on' => $b['settled_on'],
            'due_date' => $due->toDateString(),
            'days' => $days,
            'bucket' => $this->bucket($days),
            'overdue' => $outstanding->isGreaterThan(0) && $asOf->copy()->startOfDay()->gt($due),
        ];
    }

    public function dueDate(Carbon $billDate, Wallet $wallet): Carbon
    {
        return match ($wallet->credit_terms) {
            Wallet::CREDIT_TERMS_WEEKLY => $billDate->copy()->addDays(7),
            Wallet::CREDIT_TERMS_BIWEEKLY => $billDate->copy()->addDays(14),
            Wallet::CREDIT_TERMS_MONTHLY => $billDate->copy()->addDays(30),
            default => $wallet->credit_next_due_at ? Carbon::parse($wallet->credit_next_due_at)->max($billDate) : $billDate->copy(),
        };
    }

    public function bucket(int $days): string
    {
        return match (true) {
            $days <= 15 => '0-15',
            $days <= 30 => '16-30',
            $days <= 45 => '31-45',
            $days <= 60 => '46-60',
            default => '60+',
        };
    }
}
