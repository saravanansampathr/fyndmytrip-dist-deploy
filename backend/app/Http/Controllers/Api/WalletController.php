<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Controllers\Controller;
use App\Http\Resources\WalletResource;
use App\Models\User;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    use ListsRecords;

    public function __construct(protected WalletService $walletService) {}

    public function me(Request $request)
    {
        return new WalletResource($this->resolveOwnWallet($request));
    }

    public function statement(Request $request)
    {
        $wallet = $this->resolveOwnWallet($request);

        return response()->json($this->statementPage($wallet, $request));
    }

    /**
     * Platform Roadmap Phase 7 — CommissionService credits an
     * OWNER_TENANT wallet (the reseller tenant itself, not any one user in
     * it) for commission earned on bookings it sells. Before this there was
     * no way for anyone to see that wallet at all — resolveOwnWallet() only
     * ever resolves an OWNER_USER wallet. A customer's tenant_id is just
     * whichever storefront they registered under, so customers are the one
     * role excluded here: it isn't their money to view.
     */
    public function tenantWallet(Request $request)
    {
        $this->authorizeTenantWalletAccess($request->user());

        return new WalletResource($this->resolveTenantWallet($request));
    }

    public function tenantStatement(Request $request)
    {
        $this->authorizeTenantWalletAccess($request->user());

        $wallet = $this->resolveTenantWallet($request);

        return response()->json($this->statementPage($wallet, $request));
    }

    /** One page of a wallet's ledger with the shared list filters (date, credit/debit, reference, search). */
    private function statementPage($wallet, Request $request)
    {
        $entries = WalletLedgerEntry::query()
            ->where('wallet_id', $wallet->id)
            ->when($request->filled('type'), fn ($q) => $q->whereIn('entry_type', explode(',', (string) $request->string('type'))))
            ->when($request->filled('reference_type'), fn ($q) => $q->where('reference_type', $request->string('reference_type')))
            ->orderByDesc('created_at')->orderByDesc('id');
        $this->applyListFilters($entries, $request, ['status' => null, 'search' => ['remarks', 'reference_type']]);

        return $entries->paginate($this->listPerPage($request));
    }

    /**
     * Demo top-up endpoint: records a successful payment_transaction (as if
     * a payment gateway webhook had just confirmed it — see the Payments
     * module specification's payment flow) and credits the wallet. Real
     * gateway callback handling replaces the "assume success" step once
     * Razorpay/PayU/Stripe credentials are configured.
     */
    public function topup(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
        ]);

        // This credits the wallet without taking any money (demo only). On a
        // live server wallets are funded through Offline payments (bank
        // transfer, reviewed by staff) until a gateway top-up is built.
        if (! config('security.allow_simulated_payments') || ! config('security.allow_free_wallet_topup')) {
            \App\Support\Security\SecurityEvents::record('free_topup_blocked', ['amount' => $data['amount']], $request->user()->id, $request->user()->tenant_id);

            return response()->json([
                'message' => 'Instant top-up is not available. Please add money with an offline payment (bank transfer / UPI) request.',
            ], 422);
        }

        $wallet = $this->resolveOwnWallet($request);
        $amount = number_format((float) $data['amount'], 2, '.', '');

        $transaction = PaymentTransaction::create([
            'tenant_id' => $wallet->tenant_id,
            'wallet_id' => $wallet->id,
            'gateway' => config('services.payment_default.gateway'),
            'amount' => $amount,
            'status' => PaymentTransaction::STATUS_SUCCESS,
            'method' => 'wallet',
        ]);

        $entry = $this->walletService->credit(
            $wallet,
            $amount,
            WalletLedgerEntry::REF_TOPUP,
            $transaction->id,
            'Wallet top-up',
            $request->user()->id,
        );

        return response()->json([
            'wallet' => new WalletResource($wallet->fresh()),
            'ledger_entry_id' => $entry->id,
        ]);
    }

    protected function resolveOwnWallet(Request $request): Wallet
    {
        $user = $request->user();

        return Wallet::query()->firstOrCreate([
            'tenant_id' => $user->tenant_id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $user->id,
        ]);
    }

    protected function authorizeTenantWalletAccess(User $user): void
    {
        abort_if($user->role === User::ROLE_CUSTOMER, 403, 'Customers do not have a tenant commission wallet.');
    }

    /**
     * Platform staff may pass ?tenant_id= to look up any tenant's
     * commission wallet (support/reporting), the same override
     * ReportsController's resolveTenantIds() grants them — everyone else
     * only ever resolves their own tenant's wallet, scoped by the normal
     * TenantScope global scope (their own TenantContext already matches).
     */
    protected function resolveTenantWallet(Request $request): Wallet
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $query = Wallet::query();

        if ($user->isPlatformStaff() && $request->filled('tenant_id')) {
            $tenantId = $request->integer('tenant_id');
            $query = Wallet::withoutTenantScope();
        }

        return $query->firstOrCreate([
            'tenant_id' => $tenantId,
            'owner_type' => Wallet::OWNER_TENANT,
            'owner_id' => $tenantId,
        ]);
    }
}
