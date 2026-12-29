<?php

namespace App\Domains\Reporting\Services;

use App\Domains\BookingAccounts\Services\BookingActivityService;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The full history behind a profile page (owner's ask, 29 Dec 2026): for an
 * account (agent, sub-agent, white-label, API partner, corporate), a login
 * (agent, staff user, API user, website traveller) or a traveller on a
 * booking, everything end to end: bookings, wallet debits and credits,
 * payments, refunds, cancellations, money sent in (deposits), credit and
 * commission, and for API partners their keys.
 *
 * A "scope" says whose history it is:
 *   bookings: a query of booking rows that belong to the profile
 *   wallets:  wallet ids that belong to the profile
 *   tenant:   the account id (accounts only: keys, deposits by account)
 * Who may open the profile is ProfileController's job; this class only
 * reads. Supplier cost and our margin are never returned here.
 */
class ProfileHistoryService
{
    public const SECTIONS = ['summary', 'bookings', 'ledger', 'payments', 'refunds', 'cancellations', 'deposits', 'commission', 'api_keys'];

    /** Booking statuses that never took money (left out of every figure). */
    protected const UNPAID = ['cart', 'failed'];

    public const PER_PAGE = 25;

    /**
     * @param array{bookings: \Closure(): Builder, wallets: int[], tenant: ?int, from: ?string, to: ?string} $scope
     */
    public function section(string $section, array $scope, User $viewer, int $page = 1): array
    {
        return match ($section) {
            'summary' => ['summary' => $this->summary($scope, $viewer)],
            'bookings' => $this->page($this->bookings($scope), $page, fn ($r) => $this->bookingRow($r)),
            'ledger' => $this->page($this->ledger($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'type' => $r->entry_type, 'amount' => (float) $r->amount,
                'balance_after' => (float) $r->running_balance, 'reason' => $this->ledgerReason($r->reference_type),
                'reference_type' => $r->reference_type, 'reference_id' => $r->reference_id, 'note' => $r->remarks,
                'booking_code' => $r->booking_code, 'by' => $r->by_name,
            ]),
            'payments' => $this->page($this->payments($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'booking_id' => $r->booking_id, 'booking_code' => $r->booking_code,
                'gateway' => $r->gateway, 'method' => $r->method, 'amount' => (float) $r->amount,
                'from_wallet' => (float) ($r->wallet_amount ?? 0), 'currency' => $r->currency,
                'status' => $r->status, 'reference' => $r->gateway_payment_id ?: $r->gateway_txn_id,
            ]),
            'refunds' => $this->page($this->refunds($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'booking_id' => $r->booking_id, 'booking_code' => $r->booking_code,
                'amount' => (float) $r->requested_amount, 'method' => $r->method, 'status' => $r->status,
                'reference' => $r->gateway_reference, 'completed_at' => $r->completed_at,
                'by' => $r->by_name, 'note' => $r->notes ?: $r->failure_reason,
            ]),
            'cancellations' => $this->page($this->cancellations($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'booking_id' => $r->booking_id, 'booking_code' => $r->booking_code,
                'module' => $r->module, 'from' => $r->from_status, 'to' => $r->to_status,
                'by' => $r->by_name, 'reason' => $r->reason, 'total' => (float) $r->total_amount,
            ]),
            'deposits' => $this->page($this->deposits($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'paid_on' => $r->transaction_date, 'mode' => $r->payment_mode,
                'amount' => (float) $r->amount, 'reference' => $r->transaction_ref_number, 'status' => $r->status,
                'reviewed_at' => $r->reviewed_at, 'reason' => $r->rejection_reason,
            ]),
            'commission' => $this->page($this->commission($scope), $page, fn ($r) => [
                'date' => $r->created_at, 'booking_id' => $r->booking_id, 'booking_code' => $r->booking_code,
                'gross' => (float) $r->gross_amount, 'tds' => (float) $r->tds_amount, 'paid' => (float) $r->amount,
                'reversed' => (float) ($r->reversed_amount ?? 0), 'reversed_at' => $r->reversed_at,
            ]),
            'api_keys' => ['rows' => $scope['tenant'] ? DB::table('api_partner_credentials')->where('tenant_id', $scope['tenant'])
                ->orderByDesc('id')->get(['id', 'label', 'client_id', 'allowed_domain', 'rate_limit_per_min', 'is_active', 'created_at', 'updated_at'])
                ->map(fn ($k) => (array) $k)->all() : []],
            default => abort(422, 'Unknown section.'),
        };
    }

    public function summary(array $scope, User $viewer): array
    {
        $paid = fn () => ($scope['bookings'])()->whereNotIn('bookings.status', array_merge(self::UNPAID, ['held']));
        $byStatus = ($scope['bookings'])()->select('bookings.status', DB::raw('COUNT(*) as n'))->groupBy('bookings.status')->pluck('n', 'status');
        $bookingIds = fn () => ($scope['bookings'])()->select('bookings.id');
        $wallets = DB::table('wallets')->whereIn('id', $scope['wallets']);
        $ledger = fn (string $type) => (float) DB::table('wallet_ledger_entries')->whereIn('wallet_id', $scope['wallets'])
            ->where('entry_type', $type)->when($scope['from'], fn ($q, $d) => $q->where('created_at', '>=', $d))
            ->when($scope['to'], fn ($q, $d) => $q->where('created_at', '<', $d.' 23:59:59'))->sum('amount');
        $creditUsed = (float) (clone $wallets)->where('balance', '<', 0)->sum(DB::raw('-balance'));

        return [
            'bookings' => (int) $byStatus->sum(),
            'by_status' => $byStatus,
            'booked_value' => (float) $paid()->sum('bookings.total_amount'),
            'paid_online' => (float) DB::table('payment_transactions')->whereIn('booking_id', $bookingIds())->where('status', 'success')->sum('amount'),
            'refunded' => (float) DB::table('refund_transactions')->whereIn('booking_id', $bookingIds())->where('status', 'completed')->sum('requested_amount'),
            'refunds_pending' => (float) DB::table('refund_transactions')->whereIn('booking_id', $bookingIds())->whereNotIn('status', ['completed', 'failed', 'cancelled'])->sum('requested_amount'),
            'cancelled' => (int) (($byStatus['cancelled'] ?? 0) + ($byStatus['refunded'] ?? 0) + ($byStatus['refund_processing'] ?? 0)),
            'wallet' => [
                'balance' => (float) (clone $wallets)->sum('balance'),
                'credit_limit' => (float) (clone $wallets)->sum('credit_limit'),
                'credit_used' => $creditUsed,
                'next_due_at' => (clone $wallets)->whereNotNull('credit_next_due_at')->min('credit_next_due_at'),
                'credits' => $ledger('credit'),
                'debits' => $ledger('debit'),
            ],
            'deposits' => [
                'approved' => (float) $this->deposits($scope)->where('opr.status', 'approved')->sum('opr.amount'),
                'pending' => (float) $this->deposits($scope)->where('opr.status', 'pending')->sum('opr.amount'),
            ],
            'commission' => [
                'earned' => (float) $this->commission($scope)->sum('cc.amount'),
                'reversed' => (float) $this->commission($scope)->sum('cc.reversed_amount'),
                'tds' => (float) $this->commission($scope)->sum('cc.tds_amount'),
            ],
            'last_booking_at' => ($scope['bookings'])()->max('bookings.created_at'),
            // Whether the viewer may also open supplier money (Booking accounts page).
            'can_see_accounts' => BookingActivityService::levelFor($viewer) === BookingActivityService::LEVEL_ACCOUNTS,
        ];
    }

    // ---------------------------------------------------------------- queries

    protected function bookings(array $scope): Builder
    {
        return ($scope['bookings'])()
            ->leftJoin('users as bu', 'bu.id', '=', 'bookings.created_by_user_id')
            ->select('bookings.id', 'bookings.booking_code', 'bookings.booking_reference', 'bookings.module', 'bookings.status', 'bookings.channel',
                'bookings.total_amount', 'bookings.currency', 'bookings.travel_date_start', 'bookings.created_at', 'bu.name as booked_by')
            ->selectSub(DB::table('payment_transactions')->whereColumn('booking_id', 'bookings.id')->where('status', 'success')->selectRaw('COALESCE(SUM(amount),0)'), 'paid')
            ->selectSub(DB::table('refund_transactions')->whereColumn('booking_id', 'bookings.id')->where('status', 'completed')->selectRaw('COALESCE(SUM(requested_amount),0)'), 'refunded')
            ->orderByDesc('bookings.id');
    }

    protected function ledger(array $scope): Builder
    {
        return DB::table('wallet_ledger_entries as wle')
            ->whereIn('wle.wallet_id', $scope['wallets'])
            ->leftJoin('users as lu', 'lu.id', '=', 'wle.created_by')
            ->leftJoin('bookings as lb', function ($j) {
                $j->on('lb.id', '=', 'wle.reference_id')
                    ->whereIn('wle.reference_type', ['booking_payment', 'refund', 'cashback', 'commission_payout']);
            })
            ->when($scope['from'], fn ($q, $d) => $q->where('wle.created_at', '>=', $d))
            ->when($scope['to'], fn ($q, $d) => $q->where('wle.created_at', '<', $d.' 23:59:59'))
            ->select('wle.*', 'lu.name as by_name', 'lb.booking_code')
            ->orderByDesc('wle.id');
    }

    protected function payments(array $scope): Builder
    {
        return DB::table('payment_transactions as pt')
            ->joinSub(($scope['bookings'])()->select('bookings.id', 'bookings.booking_code'), 'b', 'b.id', '=', 'pt.booking_id')
            ->select('pt.*', 'b.booking_code')
            ->orderByDesc('pt.id');
    }

    protected function refunds(array $scope): Builder
    {
        return DB::table('refund_transactions as rt')
            ->joinSub(($scope['bookings'])()->select('bookings.id', 'bookings.booking_code'), 'b', 'b.id', '=', 'rt.booking_id')
            ->leftJoin('users as ru', 'ru.id', '=', 'rt.initiated_by_user_id')
            ->select('rt.*', 'b.booking_code', 'ru.name as by_name')
            ->orderByDesc('rt.id');
    }

    protected function cancellations(array $scope): Builder
    {
        return DB::table('booking_status_history as h')
            ->joinSub(($scope['bookings'])()->select('bookings.id', 'bookings.booking_code', 'bookings.module', 'bookings.total_amount'), 'b', 'b.id', '=', 'h.booking_id')
            ->whereIn('h.to_status', ['cancelled', 'refund_processing', 'refunded'])
            ->leftJoin('users as hu', 'hu.id', '=', 'h.changed_by')
            ->select('h.*', 'b.booking_code', 'b.module', 'b.total_amount', 'hu.name as by_name')
            ->orderByDesc('h.id');
    }

    protected function deposits(array $scope): Builder
    {
        return DB::table('offline_payment_requests as opr')
            ->where(fn ($q) => $q->whereIn('opr.wallet_id', $scope['wallets'])
                ->when($scope['tenant'], fn ($q2, $t) => $q2->orWhere('opr.tenant_id', $t)))
            ->select('opr.*')
            ->orderByDesc('opr.id');
    }

    protected function commission(array $scope): Builder
    {
        return DB::table('commission_credits as cc')
            ->joinSub(($scope['bookings'])()->select('bookings.id', 'bookings.booking_code'), 'b', 'b.id', '=', 'cc.booking_id')
            ->select('cc.*', 'b.booking_code')
            ->orderByDesc('cc.id');
    }

    // ---------------------------------------------------------------- helpers

    protected function page(Builder $query, int $page, callable $map): array
    {
        $total = (clone $query)->getCountForPagination();
        $rows = $query->forPage(max(1, $page), self::PER_PAGE)->get()->map($map)->values()->all();

        return ['rows' => $rows, 'page' => max(1, $page), 'per_page' => self::PER_PAGE, 'total' => $total];
    }

    protected function bookingRow(object $r): array
    {
        return [
            'id' => $r->id, 'booking_code' => $r->booking_code ?: $r->booking_reference, 'module' => $r->module,
            'status' => $r->status, 'channel' => $r->channel, 'total' => (float) $r->total_amount, 'currency' => $r->currency,
            'paid' => (float) $r->paid, 'refunded' => (float) $r->refunded, 'travel_date' => $r->travel_date_start,
            'booked_on' => $r->created_at, 'booked_by' => $r->booked_by,
        ];
    }

    protected function ledgerReason(?string $type): string
    {
        return [
            'topup' => 'Money added', 'booking_payment' => 'Booking paid', 'refund' => 'Refund', 'cashback' => 'Cashback',
            'commission_payout' => 'Commission', 'adjustment' => 'Adjustment', 'gateway_fee' => 'Gateway fee',
            'offline_payment' => 'Bank transfer approved', 'group_deposit' => 'Group deposit', 'group_balance' => 'Group balance',
            'hotel_group_deposit' => 'Hotel group deposit', 'hotel_group_balance' => 'Hotel group balance',
        ][$type ?? ''] ?? ucfirst(str_replace('_', ' ', (string) $type));
    }
}
