<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\PartnerDomain;
use App\Support\Security\SafeText;
use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Auth\Models\ApiPartnerCredential;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingLifecycle;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Domains\Tenancy\Exceptions\MaxHierarchyDepthExceededException;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Http\Controllers\Controller;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Partner finance for the master account and every partner under it:
 *  - onboard(): one step to create a white-label / agent / sub-agent / API
 *    partner account with its first admin login, wallet, credit limit,
 *    services and (for API / white-label) its first API key;
 *  - queue(): pending, stuck, failed, refund and cancellation bookings in
 *    one place;
 *  - supplierBalances(): the live balance on each supplier API account;
 *  - walletBalances(): every partner wallet in scope, with low-balance flags;
 *  - reconciliation(): per wallet, opening + credits − debits = closing,
 *    checked against the stored balance, plus bookings whose money does
 *    not line up (paid by wallet with no debit, refunded with no credit,
 *    commission credited twice or not at all).
 * Platform staff see everything (or one account's tree with ?tenant_id=);
 * a white-label or agent admin sees their own account and everything below.
 */
class PartnerFinanceController extends Controller
{
    use ListsRecords;

    public const MANAGER_ROLES = [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT];

    public function __construct(protected TenantService $tenants, protected SettingsService $settings)
    {
    }

    /* ------------------------------------------------------------ onboarding */

    public function onboard(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('tenant.create'), 403, 'Missing required permission: tenant.create');

        $data = $request->validate([
            'type' => ['required', Rule::in([Tenant::TYPE_WHITE_LABEL, Tenant::TYPE_AGENT, Tenant::TYPE_SUB_AGENT, Tenant::TYPE_API_PARTNER])],
            'name' => ['required', 'string', 'max:191', SafeText::NAME],
            'legal_name' => ['nullable', 'string', 'max:255', SafeText::NAME],
            'subdomain' => ['nullable', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', 'unique:tenants,subdomain', Rule::notIn(Tenant::RESERVED_SUBDOMAINS)],
            'custom_domain' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', PartnerDomain::rule(), 'unique:tenants,custom_domain'],
            'support_email' => ['nullable', 'email', 'max:191'],
            'support_phone' => ['nullable', 'string', 'max:30'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'pan' => ['nullable', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'services' => ['nullable', 'array'],
            'services.*' => [Rule::in(Tenant::ALL_MODULES)],
            'admin_name' => ['required', 'string', 'max:191'],
            'admin_email' => ['required', 'email', 'max:191'],
            'admin_phone' => ['nullable', 'string', 'max:20'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'create_api_key' => ['nullable', 'boolean'],
            'api_domain' => ['required_if:create_api_key,true', 'nullable', 'string', 'max:255', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
        ]);
        abort_if(! empty($data['credit_limit']) && ! $user->isPlatformStaff(), 403, 'Only FyndMyTrip staff can give a credit limit.');

        $parent = Tenant::query()->findOrFail($user->tenant_id);
        $password = Str::password(12);
        $secret = null;

        try {
            $result = DB::transaction(function () use ($data, $parent, $password, &$secret) {
                $tenant = $this->tenants->createTenant(array_filter([
                    'type' => $data['type'],
                    'name' => $data['name'],
                    'legal_name' => $data['legal_name'] ?? null,
                    'subdomain' => $data['subdomain'] ?? null,
                    'custom_domain' => isset($data['custom_domain']) ? strtolower($data['custom_domain']) : null,
                    'support_email' => $data['support_email'] ?? null,
                    'support_phone' => $data['support_phone'] ?? null,
                    'business_address' => $data['business_address'] ?? null,
                    'business_registration_no' => isset($data['gstin']) ? strtoupper($data['gstin']) : null,
                    'pan' => isset($data['pan']) ? strtoupper($data['pan']) : null,
                    'enabled_modules' => $data['services'] ?? null,
                ], fn ($v) => $v !== null), $parent);

                $role = User::assignableRolesFor($tenant->type)[0];
                $admin = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $data['admin_name'],
                    'email' => $data['admin_email'],
                    'phone' => $data['admin_phone'] ?? null,
                    'password_hash' => Hash::make($password),
                    'role' => $role,
                    'status' => User::STATUS_ACTIVE,
                ]);

                $wallet = Wallet::query()->firstOrCreate(
                    ['tenant_id' => $tenant->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $tenant->id],
                );
                if (! empty($data['credit_limit'])) {
                    $wallet->update(['credit_limit' => $data['credit_limit']]);
                }

                $credential = null;
                if (! empty($data['create_api_key'])) {
                    $secret = Str::random(40);
                    $credential = ApiPartnerCredential::create([
                        'tenant_id' => $tenant->id,
                        'label' => 'Main key',
                        'allowed_domain' => strtolower($data['api_domain']),
                        'allowed_scopes' => $data['services'] ?? Tenant::ALL_MODULES,
                        'rate_limit_per_min' => 60,
                        'client_secret_hash' => Hash::make($secret),
                        'is_active' => true,
                    ]);
                }

                return [$tenant, $admin, $wallet, $credential];
            });
        } catch (MaxHierarchyDepthExceededException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        [$tenant, $admin, $wallet, $credential] = $result;

        return response()->json([
            'data' => [
                'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'type' => $tenant->type, 'subdomain' => $tenant->subdomain, 'custom_domain' => $tenant->custom_domain],
                'admin' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'role' => $admin->role],
                'wallet' => ['id' => $wallet->id, 'balance' => (string) $wallet->fresh()->balance, 'credit_limit' => (string) $wallet->fresh()->credit_limit],
                'api_key' => $credential ? ['client_id' => $credential->client_id ?? $credential->id, 'allowed_domain' => $credential->allowed_domain] : null,
            ],
            // Shown once: only hashes are stored.
            'temporary_password' => $password,
            'client_secret' => $secret,
            'next_steps' => array_values(array_filter([
                $tenant->type === Tenant::TYPE_WHITE_LABEL ? 'Set the logo, colours and domain in White-label settings.' : null,
                'Choose which inventories this account can sell in Accounts & inventory.',
                'Add commission and margin rules for this account in Margin rules / Partner finance.',
                $credential ? 'Copy the API secret now; it cannot be shown again.' : null,
            ])),
        ], 201);
    }

    /* ------------------------------------------------------------ bookings queue */

    public function queue(Request $request)
    {
        $ids = $this->scopeIds($request);
        $base = fn () => Booking::withoutTenantScope()->with('tenant:id,name,type')
            ->when($ids !== null, fn ($q) => $q->whereIn('tenant_id', $ids));
        $row = fn (Booking $b, string $queue) => [
            'queue' => $queue,
            'id' => $b->id,
            'booking_code' => $b->booking_code ?? $b->booking_reference,
            'account' => $b->tenant?->name,
            'module' => $b->module,
            'status' => $b->status,
            'amount' => (string) $b->total_amount,
            'currency' => $b->currency,
            'supplier' => $b->supplier_code,
            'updated_at' => $b->updated_at?->toIso8601String(),
        ];

        $pending = $base()->where('status', Booking::STATUS_HELD)->latest('updated_at')->limit(200)->get()->map(fn ($b) => $row($b, 'pending_payment'));
        $stuck = $base()->where('status', Booking::STATUS_CONFIRMED)->whereNotIn('module', BookingLifecycle::CONFIRM_ONLY_MODULES)
            ->where('updated_at', '<=', now()->subMinutes(30))->latest('updated_at')->limit(200)->get()->map(fn ($b) => $row($b, 'awaiting_ticket'));
        $failed = $base()->where('status', Booking::STATUS_FAILED)->where('updated_at', '>=', now()->subDays(60))
            ->latest('updated_at')->limit(200)->get()->map(fn ($b) => $row($b, BookingLifecycle::wasPaid($b) ? 'failed_paid' : 'failed_unpaid'));
        $refunding = $base()->where('status', Booking::STATUS_REFUND_PROCESSING)->latest('updated_at')->limit(200)->get()->map(fn ($b) => $row($b, 'refund_pending'));
        $cancelled = $base()->whereIn('status', [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED])->where('updated_at', '>=', now()->subDays(30))
            ->latest('updated_at')->limit(200)->get()->map(fn ($b) => $row($b, $b->status === Booking::STATUS_REFUNDED ? 'refunded' : 'cancelled'));

        $refundIds = RefundTransaction::query()->where('status', RefundTransaction::STATUS_PROCESSING)->pluck('booking_id');
        $refundOpen = $base()->whereIn('id', $refundIds)->where('status', '!=', Booking::STATUS_REFUND_PROCESSING)->get()->map(fn ($b) => $row($b, 'refund_pending'));

        $rows = collect()->concat($pending)->concat($stuck)->concat($failed)->concat($refunding)->concat($refundOpen)->concat($cancelled)->values();

        if ($request->filled('module')) {
            $rows = $rows->where('module', (string) $request->query('module'))->values();
        }

        return $this->listCollection($rows, $request, ['date' => 'updated_at', 'status' => 'queue', 'search' => ['booking_code', 'account', 'supplier', 'module']], [
            'counts' => $rows->countBy('queue'),
            'meta' => ['note' => 'Pending payment = held, not paid yet. Awaiting ticket = paid but not ticketed after 30 minutes. Failed (paid) needs a manual issue or refund (Admin settings → Failed bookings).'],
        ]);
    }

    /* ------------------------------------------------------------ balances */

    public function supplierBalances(Request $request, SupplierOrchestrator $orchestrator)
    {
        $user = $request->user();
        abort_unless(in_array($user->role, self::MANAGER_ROLES, true), 403);
        $low = (float) $this->settings->value('finance', 'low_supplier_balance', 50000);

        $configs = TenantSupplierConfig::withoutTenantScope()->with('supplier')
            ->where('is_active', true)
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->get();

        $accounts = Tenant::query()->whereIn('id', $configs->pluck('tenant_id'))->get()->keyBy('id');
        $rows = $configs->map(function (TenantSupplierConfig $c) use ($orchestrator, $low, $accounts) {
            $out = ['account' => $accounts->get($c->tenant_id)?->name, 'supplier_code' => $c->supplier?->code, 'supplier' => $c->supplier?->name];
            try {
                $b =  $orchestrator->balance($accounts->get($c->tenant_id), (string) $c->supplier?->code);

                return $out + ['balance' => $b->amount, 'currency' => $b->currency, 'status' => (float) $b->amount < $low ? 'low' : 'ok', 'message' => null];
            } catch (\Throwable $e) {
                return $out + ['balance' => null, 'currency' => null, 'status' => 'error', 'message' => Str::limit($e->getMessage(), 200)];
            }
        })->values();

        return response()->json(['data' => $rows, 'meta' => ['low_balance_below' => $low, 'checked_at' => now()->toIso8601String()]]);
    }

    public function walletBalances(Request $request)
    {
        $ids = $this->scopeIds($request);
        $low = (float) $this->settings->value('finance', 'low_wallet_balance', 5000);

        $wallets = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)
            ->when($ids !== null, fn ($q) => $q->whereIn('owner_id', $ids))->get();
        $tenantsById = Tenant::query()->whereIn('id', $wallets->pluck('owner_id'))->get(['id', 'name', 'type', 'parent_tenant_id'])->keyBy('id');
        $last = WalletLedgerEntry::query()->whereIn('wallet_id', $wallets->pluck('id'))
            ->select('wallet_id', DB::raw('MAX(created_at) as last_at'))->groupBy('wallet_id')->pluck('last_at', 'wallet_id');

        $rows = $wallets->map(function (Wallet $w) use ($tenantsById, $last, $low) {
            $t = $tenantsById->get($w->owner_id);
            $available = BigDecimal::of((string) $w->balance)->plus((string) ($w->credit_limit ?? 0));

            return [
                'wallet_id' => $w->id,
                'tenant_id' => $w->owner_id,
                'account' => $t?->name,
                'type' => $t?->type,
                'balance' => (string) $w->balance,
                'credit_limit' => (string) ($w->credit_limit ?? '0.00'),
                'available' => (string) $available->toScale(2),
                'currency' => $w->currency,
                'status' => $w->status,
                'low' => (float) (string) $available < $low,
                'last_activity' => $last[$w->id] ?? null,
            ];
        })->sortBy('account')->values();

        return response()->json([
            'data' => $rows,
            'totals' => ['balance' => (string) $rows->sum(fn ($r) => (float) $r['balance']), 'accounts' => $rows->count(), 'low' => $rows->where('low', true)->count()],
            'meta' => ['low_balance_below' => $low, 'total' => $rows->count()],
        ]);
    }

    /* ------------------------------------------------------------ reconciliation */

    public function reconciliation(Request $request)
    {
        $ids = $this->scopeIds($request);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'], 'format' => ['nullable', 'in:json,csv']]);
        $from = isset($data['from']) ? \Carbon\Carbon::parse($data['from'])->startOfDay() : now()->startOfMonth();
        $to = isset($data['to']) ? \Carbon\Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();

        $wallets = Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)
            ->when($ids !== null, fn ($q) => $q->whereIn('owner_id', $ids))->get();
        $names = Tenant::query()->whereIn('id', $wallets->pluck('owner_id'))->pluck('name', 'id');

        $signed = "CASE WHEN entry_type = 'credit' THEN amount ELSE -amount END";
        $rows = [];
        foreach ($wallets as $w) {
            $q = fn () => WalletLedgerEntry::query()->where('wallet_id', $w->id);
            $opening = (float) $q()->where('created_at', '<', $from)->sum(DB::raw($signed));
            $period = $q()->whereBetween('created_at', [$from, $to])
                ->select('reference_type', 'entry_type', DB::raw('SUM(amount) as total'))->groupBy('reference_type', 'entry_type')->get();
            $credits = (float) $period->where('entry_type', WalletLedgerEntry::CREDIT)->sum('total');
            $debits = (float) $period->where('entry_type', WalletLedgerEntry::DEBIT)->sum('total');
            $closing = round($opening + $credits - $debits, 2);
            $allTime = round((float) $q()->sum(DB::raw($signed)), 2);
            $byType = fn (string $type, string $entry) => round((float) $period->where('reference_type', $type)->where('entry_type', $entry)->sum('total'), 2);

            $rows[] = [
                'account' => $names[$w->owner_id] ?? ('#'.$w->owner_id),
                'tenant_id' => $w->owner_id,
                'opening' => round($opening, 2),
                'top_ups' => $byType(WalletLedgerEntry::REF_TOPUP, WalletLedgerEntry::CREDIT) + $byType(WalletLedgerEntry::REF_OFFLINE_PAYMENT, WalletLedgerEntry::CREDIT),
                'bookings' => -$byType(WalletLedgerEntry::REF_BOOKING_PAYMENT, WalletLedgerEntry::DEBIT),
                'refunds' => $byType(WalletLedgerEntry::REF_REFUND, WalletLedgerEntry::CREDIT),
                'commission' => $byType(WalletLedgerEntry::REF_COMMISSION_PAYOUT, WalletLedgerEntry::CREDIT) - $byType(WalletLedgerEntry::REF_COMMISSION_PAYOUT, WalletLedgerEntry::DEBIT),
                'other' => round($credits - $debits
                    - ($byType(WalletLedgerEntry::REF_TOPUP, WalletLedgerEntry::CREDIT) + $byType(WalletLedgerEntry::REF_OFFLINE_PAYMENT, WalletLedgerEntry::CREDIT))
                    + $byType(WalletLedgerEntry::REF_BOOKING_PAYMENT, WalletLedgerEntry::DEBIT)
                    - $byType(WalletLedgerEntry::REF_REFUND, WalletLedgerEntry::CREDIT)
                    - ($byType(WalletLedgerEntry::REF_COMMISSION_PAYOUT, WalletLedgerEntry::CREDIT) - $byType(WalletLedgerEntry::REF_COMMISSION_PAYOUT, WalletLedgerEntry::DEBIT)), 2),
                'closing' => $closing,
                'stored_balance' => round((float) $w->balance, 2),
                // The stored balance must equal the sum of every ledger entry.
                'difference' => round((float) $w->balance - $allTime, 2),
            ];
        }

        $issues = $this->bookingIssues($ids, $from, $to);

        if (($data['format'] ?? 'json') === 'csv') {
            $out = fopen('php://temp', 'r+');
            \App\Support\Security\CsvSafe::put($out, ['Account', 'Opening', 'Top-ups', 'Bookings', 'Refunds', 'Commission', 'Other', 'Closing', 'Stored balance', 'Difference']);
            foreach ($rows as $r) {
                \App\Support\Security\CsvSafe::put($out, [$r['account'], $r['opening'], $r['top_ups'], $r['bookings'], $r['refunds'], $r['commission'], $r['other'], $r['closing'], $r['stored_balance'], $r['difference']]);
            }
            \App\Support\Security\CsvSafe::put($out, []);
            \App\Support\Security\CsvSafe::put($out, ['Booking', 'Account', 'Problem', 'Amount']);
            foreach ($issues as $i) {
                \App\Support\Security\CsvSafe::put($out, [$i['booking_code'], $i['account'], $i['problem'], $i['amount']]);
            }
            rewind($out);

            return response(stream_get_contents($out), 200, [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="reconciliation-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv"',
            ]);
        }

        return response()->json([
            'data' => $rows,
            'issues' => $issues,
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'note' => 'Closing = opening + credits − debits for the period. Difference must be 0: it compares the stored wallet balance with the sum of all its ledger entries.'],
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    protected function bookingIssues(?array $ids, $from, $to): array
    {
        $issues = [];
        $bookings = Booking::withoutTenantScope()->with('tenant:id,name')
            ->when($ids !== null, fn ($q) => $q->whereIn('tenant_id', $ids))
            ->whereBetween('updated_at', [$from, $to])
            ->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED, Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_FAILED])
            ->limit(5000)->get();
        if ($bookings->isEmpty()) {
            return [];
        }
        $ledger = WalletLedgerEntry::query()->whereIn('reference_id', $bookings->pluck('id'))
            ->whereIn('reference_type', [WalletLedgerEntry::REF_BOOKING_PAYMENT, WalletLedgerEntry::REF_REFUND, WalletLedgerEntry::REF_COMMISSION_PAYOUT])
            ->get()->groupBy(fn ($e) => $e->reference_type.':'.$e->reference_id);
        $credits = CommissionCredit::query()->whereIn('booking_id', $bookings->pluck('id'))->get()->groupBy('booking_id');
        $completedRefunds = RefundTransaction::query()->whereIn('booking_id', $bookings->pluck('id'))
            ->where('status', RefundTransaction::STATUS_COMPLETED)->where('method', RefundTransaction::METHOD_WALLET)->get()->groupBy('booking_id');

        foreach ($bookings as $b) {
            $add = fn (string $problem, $amount = null) => $issues[] = ['booking_id' => $b->id, 'booking_code' => $b->booking_code ?? $b->booking_reference, 'account' => $b->tenant?->name, 'problem' => $problem, 'amount' => $amount];
            $debit = $ledger->get(WalletLedgerEntry::REF_BOOKING_PAYMENT.':'.$b->id);
            if ($debit && $debit->where('entry_type', WalletLedgerEntry::DEBIT)->count() > 1) {
                $add('Wallet debited more than once', (string) $debit->sum('amount'));
            }
            if (($completedRefunds->get($b->id)?->count() ?? 0) > 0 && ! $ledger->get(WalletLedgerEntry::REF_REFUND.':'.$b->id)) {
                $add('Wallet refund marked complete but no wallet credit found', (string) $completedRefunds->get($b->id)->sum('requested_amount'));
            }
            if (($credits->get($b->id)?->count() ?? 0) > 1) {
                $add('Commission credited more than once', (string) $credits->get($b->id)->sum('amount'));
            }
            if (in_array($b->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], true) && empty($b->supplier_booking_ref)) {
                $add('Ticketed or confirmed without a supplier reference');
            }
            if ($b->status === Booking::STATUS_FAILED && BookingLifecycle::wasPaid($b)) {
                $add('Paid but failed: issue by hand or refund', (string) $b->total_amount);
            }
        }

        return $issues;
    }

    /* ------------------------------------------------------------ settings */

    public function settings(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);

        return response()->json(['data' => $this->settings->get('finance') + ['tds' => $this->settings->value('tax', 'tds', [])]]);
    }

    public function updateSettings(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff(), 403);
        $data = $request->validate([
            'low_supplier_balance' => ['sometimes', 'numeric', 'min:0'],
            'low_wallet_balance' => ['sometimes', 'numeric', 'min:0'],
            // gaps-1 (Dec 31 2026): GST on commission, credit statement emails, our bank accounts on the deposit form.
            'commission_gst_claim' => ['sometimes', 'array'],
            'commission_gst_claim.enabled' => ['sometimes', 'boolean'],
            'commission_gst_claim.rate' => ['sometimes', 'numeric', 'min:0', 'max:28'],
            'credit_statement_emails' => ['sometimes', 'boolean'],
            'our_bank_accounts' => ['sometimes', 'array', 'max:10'],
            'our_bank_accounts.*' => ['string', 'max:80'],
        ]);
        // Paying GST out of FyndMyTrip's money is a super admin's switch (after the CA confirms).
        abort_if(array_key_exists('commission_gst_claim', $data) && ! $user->isSuperAdmin(), 403, 'Only a super admin can switch GST on commission on or off.');

        return response()->json(['data' => $this->settings->put('finance', $data, $user->id)]);
    }

    /**
     * Account ids the caller may see: null = everything (platform staff
     * without ?tenant_id=); otherwise the account and everything below it.
     *
     * @return ?array<int, int>
     */
    protected function scopeIds(Request $request): ?array
    {
        $user = $request->user();
        abort_unless(in_array($user->role, self::MANAGER_ROLES, true), 403, 'Only admins and partner admins can see partner finance.');
        if ($user->isPlatformStaff()) {
            if (! $request->filled('tenant_id')) {
                return null;
            }

            return array_map('intval', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($request->integer('tenant_id'))));
        }
        $ids = array_map('intval', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id)));
        if ($request->filled('tenant_id')) {
            abort_unless(in_array($request->integer('tenant_id'), $ids, true), 403, 'That account is outside yours.');

            return array_map('intval', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($request->integer('tenant_id'))));
        }

        return $ids;
    }
}
