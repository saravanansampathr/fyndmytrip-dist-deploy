<?php

namespace App\Domains\Payments\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\GatewaySettlement;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Exceptions\InsufficientBalanceException;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Who got the customer's money, and what the partner owes us for it.
 *
 * The booking price (total_amount) is always OUR price to the partner;
 * the partner's own earning comes from commission (credited as usual by
 * CommissionService) and from its own markup, which it adds outside our
 * price. So:
 *
 *  - Our gateway collected it (partner mode "platform"): we already have
 *    our price. The partner owes only our collection fee, if staff set
 *    one (platform_fee_percent, default 0).
 *  - The partner's own gateway collected it (mode "own"): the money is in
 *    the partner's account, so the partner owes us the price of the card/
 *    UPI part (any customer-wallet part was already ours).
 *  - Mode "own" but the partner's wallet can't cover the price: the
 *    payment falls back to OUR gateway (see useOwnGatewayFor), so it is
 *    settled as in the first case. The partner is never blocked.
 *
 * "wallet" settlement takes it from the partner's wallet at once (the
 * same as an agent paying for a booking); "invoice" records it as due.
 * A paid booking is never failed over settlement: if the wallet cannot
 * cover it the amount is recorded as due and staff are alerted.
 */
class GatewaySettlementService
{
    public const BY_PLATFORM = 'platform';

    public const BY_PARTNER = 'partner';

    public function __construct(protected PartnerGatewaySettings $settings, protected WalletService $wallets) {}

    /**
     * Whether this partner's OWN gateway may take a payment of $amount.
     *
     * Rule (confirmed by Saravanan, 2026-11-30): with wallet settlement the
     * booking price comes out of the partner's wallet, so the partner's own
     * gateway is used only while the wallet can cover it. When it can't,
     * the partner is NOT blocked: the payment falls back to our gateway
     * (no wallet limit there), the booking money is ours, and the partner
     * only gets its commission credited (plus our fee, if staff set one,
     * is charged). With invoice settlement there is no wallet check.
     */
    public function partnerCanCollect(Tenant $tenant, string $amount): bool
    {
        if ($this->settings->for($tenant)['payment']['settlement'] !== PartnerGatewaySettings::SETTLE_WALLET) {
            return true;
        }
        $wallet = $this->walletOf($tenant);

        return $wallet !== null
            && BigDecimal::of($wallet->availableToSpend())->isGreaterThanOrEqualTo(BigDecimal::of($amount));
    }

    /**
     * True when this payment should go through the partner's own gateway:
     * the partner chose its own, and (wallet settlement) its wallet covers
     * the booking price. Otherwise our gateway takes it. A fallback is
     * logged so staff and the partner can see why.
     */
    public function useOwnGatewayFor(?Tenant $tenant, string $amount): bool
    {
        if (! $tenant || ! $this->settings->usesOwn($tenant, 'payment')) {
            return false;
        }
        if ($this->partnerCanCollect($tenant, $amount)) {
            return true;
        }
        \App\Support\Security\SecurityEvents::record('partner_wallet_low_fallback', ['amount' => $amount], request()?->user()?->id, $tenant->id);
        Log::info("Partner {$tenant->id} wallet below {$amount}: payment goes through FyndMyTrip's gateway instead of the partner's own.");

        return false;
    }

    /**
     * Records the settlement for a successful gateway payment on a partner
     * tenant (and settles it from the wallet when set to). Safe to call
     * twice for the same payment.
     */
    public function record(PaymentTransaction $txn, ?Tenant $tenant, bool $simulated = false): ?GatewaySettlement
    {
        if (! $this->settings->isPartner($tenant) || $txn->status !== PaymentTransaction::STATUS_SUCCESS) {
            return null;
        }
        if ($existing = GatewaySettlement::query()->where('payment_transaction_id', $txn->id)->first()) {
            return $existing;
        }

        $s = $this->settings->for($tenant)['payment'];
        // The international card markup (CardFeeService) is ours and only
        // charged when our gateway collects, so it is not part of what the
        // partner owes or of the collection fee.
        $gross = BigDecimal::of((string) $txn->amount)->minus((string) ($txn->card_fee ?? '0'))->toScale(2, RoundingMode::HALF_UP);
        $by = $txn->collected_by === self::BY_PARTNER ? self::BY_PARTNER : self::BY_PLATFORM;
        $feePercent = $by === self::BY_PLATFORM ? (float) $s['platform_fee_percent'] : 0.0;
        $fee = $gross->multipliedBy((string) $feePercent)->dividedBy(100, 2, RoundingMode::HALF_UP);
        $owes = $by === self::BY_PARTNER ? $gross : $fee;
        $reference = Booking::withoutTenantScope()->whereKey($txn->booking_id)->value('booking_code') ?? ('#'.$txn->booking_id);

        $row = GatewaySettlement::query()->create([
            'tenant_id' => $tenant->id,
            'booking_id' => $txn->booking_id,
            'payment_transaction_id' => $txn->id,
            'collected_by' => $by,
            'simulated' => $simulated,
            'gateway' => $txn->gateway,
            'currency' => $txn->currency ?? 'INR',
            'gross_amount' => (string) $gross,
            'fee_percent' => $feePercent,
            'fee_amount' => (string) $fee,
            'partner_owes' => (string) $owes,
            'settlement_method' => $s['settlement'],
            'status' => $owes->isZero() ? GatewaySettlement::STATUS_NONE : GatewaySettlement::STATUS_DUE,
        ]);

        if ($owes->isPositive() && $s['settlement'] === PartnerGatewaySettings::SETTLE_WALLET) {
            $this->settleFromWallet($row, $tenant, $by === self::BY_PARTNER
                ? "Booking {$reference}: paid on your own payment gateway"
                : "Booking {$reference}: collection fee ({$feePercent}%) for using FyndMyTrip's payment gateway",
                $by === self::BY_PARTNER ? WalletLedgerEntry::REF_BOOKING_PAYMENT : WalletLedgerEntry::REF_GATEWAY_FEE);
        }

        return $row->fresh();
    }

    /**
     * A refund went back through the gateway that took the payment. When
     * that was the partner's own gateway, the partner paid the customer
     * back, so we return what the partner paid us for that part.
     */
    public function onGatewayRefund(PaymentTransaction $txn, float $amount, ?string $refundId = null): void
    {
        $row = GatewaySettlement::query()->where('payment_transaction_id', $txn->id)->first();
        if (! $row || $row->collected_by !== self::BY_PARTNER || $amount <= 0) {
            return;
        }
        $left = BigDecimal::of((string) $row->gross_amount)->minus((string) $row->refunded_amount);
        $back = BigDecimal::min($left, BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HALF_UP));
        if (! $back->isPositive()) {
            return;
        }
        $refunded = BigDecimal::of((string) $row->refunded_amount)->plus($back);
        $reference = Booking::withoutTenantScope()->whereKey($row->booking_id)->value('booking_code') ?? ('#'.$row->booking_id);

        if ($row->status === GatewaySettlement::STATUS_SETTLED) {
            $tenant = Tenant::query()->find($row->tenant_id);
            $wallet = $tenant ? $this->walletOf($tenant) : null;
            if ($wallet) {
                $this->wallets->credit($wallet, (string) $back, WalletLedgerEntry::REF_REFUND, $row->booking_id,
                    "Booking {$reference}: refunded on your own payment gateway".($refundId ? " ({$refundId})" : ''));
            }
        } else {
            // Still due: it simply owes less now.
            $row->partner_owes = (string) BigDecimal::max(BigDecimal::zero(), BigDecimal::of((string) $row->partner_owes)->minus($back));
        }

        $row->refunded_amount = (string) $refunded;
        if ($refunded->isGreaterThanOrEqualTo((string) $row->gross_amount)) {
            $row->status = GatewaySettlement::STATUS_REVERSED;
        }
        $row->save();
    }

    protected function settleFromWallet(GatewaySettlement $row, Tenant $tenant, string $remark, string $refType): void
    {
        $wallet = $this->walletOf($tenant);
        $problem = null;
        if (! $wallet) {
            $problem = 'No wallet for this account.';
        } elseif (strtoupper((string) $wallet->currency ?: 'INR') !== strtoupper((string) $row->currency)) {
            $problem = "Wallet is in {$wallet->currency}, payment in {$row->currency}.";
        } else {
            try {
                $entry = $this->wallets->debit($wallet, (string) $row->partner_owes, $refType, $row->booking_id, $remark);
                $row->update(['status' => GatewaySettlement::STATUS_SETTLED, 'wallet_ledger_entry_id' => $entry->id]);

                return;
            } catch (InsufficientBalanceException) {
                $problem = 'Wallet balance was too low.';
            } catch (Throwable $e) {
                $problem = 'Wallet could not be charged: '.mb_substr($e->getMessage(), 0, 200);
            }
        }

        $row->update(['status' => GatewaySettlement::STATUS_DUE, 'notes' => $problem.' Recorded as due.']);
        Log::warning("Gateway settlement {$row->id} for tenant {$tenant->id} left due: {$problem}");
        \App\Support\Security\SecurityEvents::record('settlement_due', ['settlement_id' => $row->id, 'amount' => (string) $row->partner_owes], null, $tenant->id);
    }

    public function walletOf(Tenant $tenant): ?Wallet
    {
        return Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->where('owner_id', $tenant->id)->first();
    }
}
