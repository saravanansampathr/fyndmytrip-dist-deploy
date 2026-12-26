<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\BookingAccounts\Services\BookingAccountsService;
use App\Domains\BookingAccounts\Services\BookingActivityService;
use App\Domains\BookingAccounts\Services\SupplierSettlementService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Booking activity and accounts (Dec 26).
 *
 *   GET  /admin/bookings/{booking}/activity      one booking's milestones, full timeline and money statement
 *   GET  /admin/booking-accounts                 every booking's money, with filters, totals and CSV
 *   GET  /admin/booking-accounts/supplier-dues   supplier refunds and payments still open, per supplier
 *   POST /admin/bookings/{booking}/supplier-lines        add a supplier line by hand
 *   POST /admin/supplier-lines/{line}/settle              record a supplier payment / refund received
 *   GET|PUT /admin/booking-accounts/settings      supplier refunds emails, gateway charges, due days
 *
 * The activity page is open to anyone who may see the booking (Reports
 * scope; a traveller only their own bookings), at the level
 * BookingActivityService::levelFor() gives them. The accounts pages and
 * supplier lines need the accounts right (staff()); settings are changed
 * by a super admin. Recording
 * a supplier line moves no money, so it is not a money approval; refunds
 * to customers keep going through Reports and Money approvals.
 */
class BookingAccountsController extends Controller
{
    public function __construct(
        protected BookingActivityService $activity,
        protected BookingAccountsService $accounts,
        protected SupplierSettlementService $settlements,
        protected TenantService $tenants,
        protected SettingsService $settings,
    ) {}

    public function activity(Request $request, int $booking)
    {
        $user = $request->user();
        // A traveller may always read their own bookings (findInScope / the lookup keep them to those).
        abort_unless($user->role === User::ROLE_CUSTOMER || $user->hasPermission('booking.view'), 403, 'Missing required permission: booking.view');
        $model = $this->findInScope($user, $booking);

        return response()->json(['data' => $this->activity->build($model, BookingActivityService::levelFor($user))]);
    }

    /** Find a booking by its booking ID (FMT-FL-000123) or number, for the search box. */
    public function lookup(Request $request)
    {
        $user = $request->user();
        // A traveller may always read their own bookings (findInScope / the lookup keep them to those).
        abort_unless($user->role === User::ROLE_CUSTOMER || $user->hasPermission('booking.view'), 403, 'Missing required permission: booking.view');
        $q = trim((string) $request->query('q', ''));
        abort_if($q === '', 422, 'Type a booking ID.');
        $query = Booking::withoutTenantScope()->where(function ($w) use ($q) {
            $w->where('booking_code', $q)->orWhere('supplier_booking_ref', $q);
            if (ctype_digit($q)) {
                $w->orWhere('id', (int) $q);
            }
        });
        if ($user->role === User::ROLE_CUSTOMER) {
            $query->where('created_by_user_id', $user->id);
        } elseif (($scope = $this->scope($user)) !== null) {
            $query->whereIn('tenant_id', $scope);
        }
        $found = $query->first(['id']);
        abort_unless($found, 404, 'No booking with that ID in your account.');

        return response()->json(['data' => ['id' => $found->id]]);
    }

    public function index(Request $request)
    {
        $user = $this->staff($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'module' => ['nullable', 'string', 'max:20'], 'status' => ['nullable', 'string', 'max:30'],
            'supplier' => ['nullable', 'string', 'max:40'], 'search' => ['nullable', 'string', 'max:100'],
            'issue' => ['nullable', 'in:customer_refund_pending,supplier_refund_due,supplier_refund_late,supplier_unpaid,money_issue'],
            'tenant_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:200'],
            'format' => ['nullable', 'in:csv'],
        ]);

        $query = $this->filtered($data);
        $perPage = (int) ($data['per_page'] ?? 25);
        $page = (int) ($data['page'] ?? 1);

        // Totals over everything the filters match (in chunks, so the page stays light).
        $totals = $this->emptyTotals();
        $flagged = [];
        $needAll = ($data['issue'] ?? null) === 'money_issue';
        (clone $query)->select(['id', 'tenant_id', 'booking_code', 'module', 'status', 'supplier_code', 'supplier_net_amount', 'markup_amount', 'discount_amount', 'loyalty_discount', 'total_amount', 'currency', 'created_at'])
            ->orderBy('id')->limit(20000)->chunk(500, function ($chunk) use (&$totals, &$flagged, $needAll) {
                foreach ($this->accounts->statements($chunk) as $id => $st) {
                    if ($needAll && ! collect($st['checks'])->contains('tone', 'bad')) {
                        continue;
                    }
                    $flagged[] = $id;
                    $this->addTotals($totals, $st);
                }
            });

        if (($data['format'] ?? null) === 'csv') {
            return $this->csv($query, $needAll ? $flagged : null);
        }

        $idsQuery = $needAll ? Booking::withoutTenantScope()->whereIn('id', $flagged ?: [0]) : $query;
        $total = (clone $idsQuery)->count();
        $rows = (clone $idsQuery)->with(['tenant:id,name', 'createdBy:id,name,email'])->orderByDesc('id')->forPage($page, $perPage)->get();
        $statements = $this->accounts->statements($rows);

        return response()->json([
            'data' => $rows->map(fn (Booking $b) => $this->row($b, $statements[$b->id]))->values(),
            'totals' => $totals,
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    public function supplierDues(Request $request)
    {
        $this->staff($request);
        $rows = SupplierSettlement::query()->whereIn('status', [SupplierSettlement::STATUS_EXPECTED, SupplierSettlement::STATUS_DISPUTED])
            ->with('booking:id,booking_code,module,status,travel_date_start')
            ->orderBy('expected_on')->limit(1000)->get();

        $bySupplier = $rows->groupBy('supplier_code')->map(fn ($g, $code) => [
            'supplier_code' => $code,
            'refunds_due' => round((float) $g->where('kind', SupplierSettlement::KIND_REFUND)->sum('expected_amount'), 2),
            'refunds_late' => round((float) $g->where('kind', SupplierSettlement::KIND_REFUND)->filter(fn ($s) => $s->expected_on && $s->expected_on->lt(today()))->sum('expected_amount'), 2),
            'to_pay' => round((float) $g->where('kind', '!=', SupplierSettlement::KIND_REFUND)->sum('expected_amount'), 2),
            'count' => $g->count(),
        ])->values();

        return response()->json([
            'data' => $rows->map(fn ($s) => [
                'id' => $s->id, 'kind' => $s->kind, 'status' => $s->status, 'supplier_code' => $s->supplier_code,
                'expected_amount' => (string) $s->expected_amount, 'currency' => $s->currency, 'is_estimate' => $s->is_estimate,
                'reference' => $s->reference, 'expected_on' => $s->expected_on?->toDateString(), 'reminded_at' => $s->reminded_at?->toIso8601String(),
                'late' => $s->expected_on && $s->expected_on->lt(today()),
                'booking' => $s->booking ? ['id' => $s->booking->id, 'booking_code' => $s->booking->booking_code, 'module' => $s->booking->module, 'status' => $s->booking->status] : null,
            ])->values(),
            'by_supplier' => $bySupplier,
        ]);
    }

    public function addLine(Request $request, int $booking)
    {
        $user = $this->staff($request);
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', SupplierSettlement::KINDS)],
            'amount' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'status' => ['nullable', 'in:expected,settled'],
            'supplier_code' => ['nullable', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'max:191'],
            'expected_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $model = $this->findInScope($user, $booking);
        $this->settlements->addManual($model, $data, $user);

        return response()->json(['data' => $this->activity->build($model->fresh(), BookingActivityService::LEVEL_ACCOUNTS)], 201);
    }

    public function settle(Request $request, int $line)
    {
        $user = $this->staff($request);
        $data = $request->validate([
            'amount' => ['required_if:status,settled', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'status' => ['nullable', 'in:settled,disputed,written_off'],
            'settled_on' => ['nullable', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $row = SupplierSettlement::query()->findOrFail($line);
        $this->findInScope($user, $row->booking_id);

        try {
            DB::transaction(fn () => $this->settlements->settle($row, ['amount' => $data['amount'] ?? $row->expected_amount] + $data, $user));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->activity->build($row->booking()->withoutGlobalScopes()->first(), BookingActivityService::LEVEL_ACCOUNTS)]);
    }

    public function settingsShow(Request $request)
    {
        $this->staff($request);

        return response()->json(['data' => $this->settings->get('booking_accounts') + [
            'suppliers' => \App\Domains\Suppliers\Models\Supplier::query()->orderBy('name')->get(['code', 'name']),
            'gateways' => ['cashfree', 'payu', 'ccavenue', 'razorpay', 'stripe'],
        ]]);
    }

    public function settingsUpdate(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isSuperAdmin(), 403, 'Only a super admin can change these settings.');
        $data = $request->validate([
            'supplier_emails' => ['nullable', 'array'],
            'supplier_emails.*' => ['nullable', 'email:rfc', 'max:191'],
            'gateway_charge_percent' => ['nullable', 'array'],
            'gateway_charge_percent.*' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'gateway_charge_gst' => ['nullable', 'numeric', 'min:0', 'max:28'],
            'supplier_refund_days' => ['nullable', 'integer', 'min:1', 'max:120'],
            'email_supplier_on_cancel' => ['nullable', 'boolean'],
            'remind_supplier_when_late' => ['nullable', 'boolean'],
            'email_staff_on_money_steps' => ['nullable', 'boolean'],
        ]);
        foreach (['supplier_emails', 'gateway_charge_percent'] as $map) {
            if (isset($data[$map])) {
                $data[$map] = collect($data[$map])->mapWithKeys(fn ($v, $k) => [($map === 'supplier_emails' ? strtoupper((string) $k) : strtolower((string) $k)) => $v])
                    ->filter(fn ($v) => $v !== null && $v !== '')->all();
                // Replace the whole map, so a cleared box really clears.
                $this->settings->put('booking_accounts', [$map => []], $user->id);
            }
        }
        $saved = $this->settings->put('booking_accounts', array_filter($data, fn ($v) => $v !== null), $user->id);

        return response()->json(['data' => $saved]);
    }

    /* ------------------------------------------------------------------ */

    /**
     * Booking accounts (supplier cost, selling price, profit, supplier money):
     * FyndMyTrip super admins, and FyndMyTrip logins given the accounts right
     * ("Booking accounts: supplier cost, selling price and profit",
     * accounts.view, on Admin settings → Roles or Users → Rights). Other
     * staff, partners, agents and travellers never see these figures.
     */
    protected function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff() && BookingActivityService::levelFor($user) === BookingActivityService::LEVEL_ACCOUNTS, 403,
            'Booking accounts show supplier cost and profit, so they need the accounts right. A super admin can give it in Users → Rights.');

        return $user;
    }

    /** @return int[]|null null = every account (FyndMyTrip staff) */
    protected function scope(User $user): ?array
    {
        if ($user->isPlatformStaff()) {
            return null;
        }

        return $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id));
    }

    protected function findInScope(User $user, int $id): Booking
    {
        $model = Booking::withoutTenantScope()->findOrFail($id);
        // A traveller sees only bookings they made themselves.
        if ($user->role === User::ROLE_CUSTOMER) {
            abort_unless((int) $model->created_by_user_id === (int) $user->id, 404);

            return $model;
        }
        $scope = $this->scope($user);
        abort_unless($scope === null || in_array($model->tenant_id, $scope, true), 403, 'That booking is outside your account.');

        return $model;
    }

    protected function filtered(array $f)
    {
        $q = Booking::withoutTenantScope()->whereNotIn('status', [Booking::STATUS_CART]);
        if (! empty($f['tenant_id'])) {
            $q->whereIn('tenant_id', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($f['tenant_id'])));
        }
        if (! empty($f['from'])) {
            $q->where('created_at', '>=', \Illuminate\Support\Carbon::parse($f['from'])->startOfDay());
        }
        if (! empty($f['to'])) {
            $q->where('created_at', '<=', \Illuminate\Support\Carbon::parse($f['to'])->endOfDay());
        }
        foreach (['module' => 'module', 'status' => 'status'] as $k => $col) {
            if (! empty($f[$k])) {
                $q->where($col, $f[$k]);
            }
        }
        if (! empty($f['supplier'])) {
            $q->where('supplier_code', strtoupper($f['supplier']));
        }
        if (! empty($f['search'])) {
            $t = $f['search'];
            $q->where(fn ($w) => $w->where('booking_code', 'like', "%{$t}%")->orWhere('supplier_booking_ref', 'like', "%{$t}%")->orWhere('contact_email', 'like', "%{$t}%"));
        }
        $exists = fn (string $table, callable $more) => $q->whereExists(fn ($s) => $more($s->select(DB::raw(1))->from($table)->whereColumn("{$table}.booking_id", 'bookings.id')));
        match ($f['issue'] ?? null) {
            'customer_refund_pending' => $exists('refund_transactions', fn ($s) => $s->where('status', 'processing')),
            'supplier_refund_due' => $exists('supplier_settlements', fn ($s) => $s->where('kind', 'refund')->whereIn('status', ['expected', 'disputed'])),
            'supplier_refund_late' => $exists('supplier_settlements', fn ($s) => $s->where('kind', 'refund')->where('status', 'expected')->whereDate('expected_on', '<', today())),
            'supplier_unpaid' => $exists('supplier_settlements', fn ($s) => $s->where('kind', 'cost')->where('status', 'expected')),
            default => null,
        };

        return $q;
    }

    protected function row(Booking $b, array $st): array
    {
        return [
            'id' => $b->id,
            'booking_code' => $b->booking_code ?? '#'.$b->id,
            'module' => $b->module,
            'status' => $b->status,
            'account' => $b->tenant?->name,
            'customer' => $b->createdBy?->name ?: $b->contact_email,
            'supplier_code' => $b->supplier_code,
            'created_at' => $b->created_at?->toIso8601String(),
            'statement' => $st,
        ];
    }

    protected function emptyTotals(): array
    {
        return ['bookings' => 0, 'charged' => 0.0, 'received' => 0.0, 'refunded' => 0.0, 'refund_pending' => 0.0, 'supplier_cost' => 0.0,
            'supplier_refund_received' => 0.0, 'supplier_refund_due' => 0.0, 'supplier_unpaid' => 0.0, 'gateway_charges' => 0.0, 'commission' => 0.0, 'margin' => 0.0, 'flagged' => 0];
    }

    protected function addTotals(array &$t, array $st): void
    {
        $t['bookings']++;
        $t['charged'] += $st['customer']['charged'];
        $t['received'] += $st['customer']['received'];
        $t['refunded'] += $st['customer']['refunded'];
        $t['refund_pending'] += $st['customer']['refund_pending'];
        $t['supplier_cost'] += $st['supplier']['cost'];
        $t['supplier_refund_received'] += $st['supplier']['refund_received'];
        $t['supplier_refund_due'] += $st['supplier']['refund_due'];
        $t['supplier_unpaid'] += $st['supplier']['cost_unpaid'];
        $t['gateway_charges'] += (float) ($st['costs']['gateway_charges'] ?? 0);
        $t['commission'] += $st['costs']['commission'];
        $t['margin'] += $st['margin'];
        $t['flagged'] += collect($st['checks'])->contains('tone', 'bad') ? 1 : 0;
        foreach ($t as $k => $v) {
            if (is_float($v)) {
                $t[$k] = round($v, 2);
            }
        }
    }

    protected function csv($query, ?array $onlyIds): StreamedResponse
    {
        $cols = ['Booking ID', 'Service', 'Status', 'Account', 'Created', 'Supplier', 'Charged', 'Received (gateway)', 'Received (wallet)', 'Refunded to wallet',
            'Refunded to card/UPI', 'Refunded to bank', 'Refund in progress', 'Supplier cost', 'Supplier cost unpaid', 'Supplier refund received', 'Supplier refund due',
            'Supplier charges', 'Gateway charges', 'Commission', 'Margin', 'Checks'];

        return response()->streamDownload(function () use ($query, $onlyIds, $cols) {
            $h = fopen('php://output', 'w');
            fputcsv($h, $cols);
            $q = (clone $query)->with('tenant:id,name');
            if ($onlyIds !== null) {
                $q->whereIn('id', $onlyIds ?: [0]);
            }
            $q->orderByDesc('id')->chunk(500, function ($chunk) use ($h) {
                $sts = $this->accounts->statements($chunk);
                foreach ($chunk as $b) {
                    $s = $sts[$b->id];
                    fputcsv($h, [$b->booking_code ?? '#'.$b->id, $b->module, $b->status, $b->tenant?->name, $b->created_at?->format('Y-m-d H:i'), $b->supplier_code,
                        $s['customer']['charged'], $s['customer']['received_gateway'], $s['customer']['received_wallet'], $s['customer']['refunded_by']['wallet'],
                        $s['customer']['refunded_by']['source'], $s['customer']['refunded_by']['bank'], $s['customer']['refund_pending'], $s['supplier']['cost'],
                        $s['supplier']['cost_unpaid'], $s['supplier']['refund_received'], $s['supplier']['refund_due'], $s['supplier']['charges'],
                        $s['costs']['gateway_charges'] ?? 'not set', $s['costs']['commission'], $s['margin'], collect($s['checks'])->pluck('text')->implode(' | ')]);
                }
            });
            fclose($h);
        }, 'booking-accounts-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
