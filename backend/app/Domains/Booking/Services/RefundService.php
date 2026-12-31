<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * "Refund issuance, three ways: back through the original payment gateway,
 * a direct bank transfer, or credit to the customer's wallet — full or
 * partial, and staff can initiate any of these on a customer's behalf."
 * Drives Booking through the STATUS_REFUND_PROCESSING "in process" status
 * this phase adds — BookingStatusService is still the only thing that
 * actually writes bookings.status, this service just decides which
 * transition to make and when:
 *
 *   initiate() — TICKETED|CANCELLED -> REFUND_PROCESSING, records a
 *     RefundTransaction. A wallet refund is instant (nothing external to
 *     wait on), so it's completed in the very same call; gateway/
 *     bank_transfer refunds stay in REFUND_PROCESSING until staff confirm
 *     the money actually landed.
 *   complete() — REFUND_PROCESSING -> REFUNDED (terminal), once staff
 *     confirm the gateway/bank transfer actually went through.
 *   fail() — REFUND_PROCESSING -> whatever the booking was before
 *     (previous_booking_status), when the refund attempt didn't go through
 *     and needs to be retried or handled another way.
 */
class RefundService
{
    public function __construct(
        protected BookingStatusService $statusService,
        protected WalletService $walletService,
        protected CancellationPolicyService $cancellationPolicyService,
    ) {}

    /**
     * The amount checks a refund must pass, on their own so that a refund
     * waiting for money approval is refused up front rather than at approval.
     *
     * @throws InvalidArgumentException
     */
    public function assertRefundable(Booking $booking, User $actingUser, string $method, string $amount): void
    {
        if (! in_array($method, RefundTransaction::METHODS, true)) {
            throw new InvalidArgumentException("Unknown refund method: {$method}");
        }

        if (BigDecimal::of($amount)->isGreaterThan(BigDecimal::of((string) $booking->total_amount))) {
            throw new InvalidArgumentException('Refund amount cannot exceed the booking total.');
        }

        // Money back to a wallet or card can never be more than was actually
        // paid for this booking and not yet refunded. Without this, a hold
        // that was never paid (then cancelled or failed) could be "refunded"
        // in full to a wallet: free money.
        if (in_array($method, [RefundTransaction::METHOD_WALLET, RefundTransaction::METHOD_GATEWAY], true)) {
            $refundable = $this->refundableAmount($booking);
            if (BigDecimal::of($amount)->isGreaterThan($refundable)) {
                \App\Support\Security\SecurityEvents::record('refund_over_paid', ['booking_id' => $booking->id, 'amount' => $amount, 'refundable' => (string) $refundable], $actingUser->id, $booking->tenant_id);

                throw new InvalidArgumentException($refundable->isZero()
                    ? 'Nothing was paid for this booking (or it has already been refunded), so there is nothing to refund.'
                    : "Refund amount cannot exceed what was paid for this booking and not yet refunded ({$booking->currency} {$refundable}).");
            }
        }
    }

    /**
     * @param  array{bank_account_name?: string, bank_account_number?: string, bank_ifsc?: string, notes?: string}  $details
     *
     * @throws RuntimeException if the booking isn't in a state that can start a refund (TICKETED/CANCELLED)
     */
    public function initiate(Booking $booking, User $actingUser, string $method, string $amount, array $details = []): RefundTransaction
    {
        $this->assertRefundable($booking, $actingUser, $method, $amount);

        // Holidays and visas finish at 'confirmed' (there is no ticket), so a
        // paid one is cancelled first, exactly as the traveller's own
        // cancellation does, and then refunded.
        if ($booking->status === Booking::STATUS_CONFIRMED && in_array($booking->module, BookingLifecycle::CONFIRM_ONLY_MODULES, true)) {
            $booking = $this->statusService->transition($booking, Booking::STATUS_CANCELLED, $actingUser, $details['notes'] ?? 'Cancelled by staff for a refund.');
        }

        $previousStatus = $booking->status;
        $policy = $this->cancellationPolicyService->bestPolicyFor($booking);

        return DB::transaction(function () use ($booking, $actingUser, $method, $amount, $details, $previousStatus, $policy) {
            $this->statusService->transition(
                $booking,
                Booking::STATUS_REFUND_PROCESSING,
                $actingUser,
                $details['notes'] ?? "Refund initiated ({$method}).",
            );

            $refund = RefundTransaction::query()->create([
                'booking_id' => $booking->id,
                'cancellation_policy_id' => $policy?->id,
                'method' => $method,
                'requested_amount' => $amount,
                'currency' => $booking->currency,
                'previous_booking_status' => $previousStatus,
                'bank_account_name' => $method === RefundTransaction::METHOD_BANK_TRANSFER ? ($details['bank_account_name'] ?? null) : null,
                'bank_account_number' => $method === RefundTransaction::METHOD_BANK_TRANSFER ? ($details['bank_account_number'] ?? null) : null,
                'bank_ifsc' => $method === RefundTransaction::METHOD_BANK_TRANSFER ? ($details['bank_ifsc'] ?? null) : null,
                'initiated_by_user_id' => $actingUser->id,
                'notes' => $details['notes'] ?? null,
            ]);

            BookingEvent::log(
                $booking->id,
                BookingEvent::TYPE_REFUND_INITIATED,
                "Refund initiated via {$method} for {$refund->currency} {$amount}.",
                $actingUser,
            );

            // Customer email "refund started" and the staff line (after the page answers).
            app(\App\Domains\BookingAccounts\Services\BookingMoneyNotifier::class)->refundStarted($refund, $actingUser);

            if ($method === RefundTransaction::METHOD_WALLET) {
                $this->completeWalletRefund($refund, $booking, $actingUser);
            }

            if ($method === RefundTransaction::METHOD_GATEWAY) {
                // Paid through a connected Razorpay/Stripe account: send the
                // money back to the card/UPI now. If the gateway refuses,
                // the refund stays "processing" for staff to finish.
                try {
                    $reference = app(\App\Domains\Payments\Services\PaymentGatewayService::class)->refundToSource($booking, (float) $amount);
                    if ($reference) {
                        $this->markCompleted($refund, $booking, $actingUser, $reference, 'Refunded to the original payment method.');
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Automatic gateway refund for booking {$booking->id} failed: ".$e->getMessage());
                    $refund->update(['notes' => trim(($refund->notes ? $refund->notes.' ' : '').'Automatic refund failed: '.$e->getMessage())]);
                }
            }

            return $refund->fresh();
        });
    }

    /**
     * The refund for some travellers only (PassengerCancellationService::confirm):
     * same checks and money paths as initiate(), but the booking keeps its
     * status because the other travellers still travel.
     */
    public function initiatePartial(Booking $booking, User $actingUser, string $method, string $amount, ?\App\Domains\Booking\Models\PassengerCancellation $cancellation, ?string $notes = null): RefundTransaction
    {
        abort_unless(in_array($method, [RefundTransaction::METHOD_WALLET, RefundTransaction::METHOD_GATEWAY], true), 422, 'A traveller refund goes to the wallet or back to the card / UPI.');
        $this->assertRefundable($booking, $actingUser, $method, $amount);

        $refund = RefundTransaction::query()->create([
            'booking_id' => $booking->id,
            'cancellation_policy_id' => $this->cancellationPolicyService->bestPolicyFor($booking)?->id,
            'method' => $method,
            'requested_amount' => $amount,
            'currency' => $booking->currency,
            'previous_booking_status' => $booking->status,
            'initiated_by_user_id' => $actingUser->id,
            'notes' => $notes,
            'passenger_cancellation_id' => $cancellation?->id,
        ]);
        BookingEvent::log($booking->id, BookingEvent::TYPE_REFUND_INITIATED, "Traveller refund started via {$method} for {$refund->currency} {$amount}.", $actingUser);
        app(\App\Domains\BookingAccounts\Services\BookingMoneyNotifier::class)->refundStarted($refund, $actingUser);

        if ($method === RefundTransaction::METHOD_WALLET) {
            $this->completeWalletRefund($refund, $booking, $actingUser);
        } else {
            try {
                $reference = app(\App\Domains\Payments\Services\PaymentGatewayService::class)->refundToSource($booking, (float) $amount);
                if ($reference) {
                    $this->markCompleted($refund, $booking, $actingUser, $reference, 'Refunded to the original payment method.');
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Automatic gateway refund for booking {$booking->id} (travellers) failed: ".$e->getMessage());
                $refund->update(['notes' => trim(($refund->notes ? $refund->notes.' ' : '').'Automatic refund failed: '.$e->getMessage())]);
            }
        }

        return $refund->fresh();
    }

    /**
     * What was paid for the booking (wallet debits + successful card/UPI
     * payments) less refunds already made or in progress.
     */
    public function refundableAmount(Booking $booking): BigDecimal
    {
        $walletPaid = (string) WalletLedgerEntry::query()
            ->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('reference_id', $booking->id)
            ->where('entry_type', WalletLedgerEntry::DEBIT)->sum('amount');
        $walletReturned = (string) WalletLedgerEntry::query()
            ->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('reference_id', $booking->id)
            ->where('entry_type', WalletLedgerEntry::CREDIT)->sum('amount');
        $cardPaid = (string) \App\Domains\Payments\Models\PaymentTransaction::withoutTenantScope()
            ->where('booking_id', $booking->id)->where('status', \App\Domains\Payments\Models\PaymentTransaction::STATUS_SUCCESS)->sum('amount');
        $refunded = (string) RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $booking->id)
            ->whereIn('status', [RefundTransaction::STATUS_PROCESSING, RefundTransaction::STATUS_COMPLETED])
            ->where('method', '!=', RefundTransaction::METHOD_BANK_TRANSFER)->sum('requested_amount');

        $left = BigDecimal::of($walletPaid ?: '0')->minus($walletReturned ?: '0')->plus($cardPaid ?: '0')->minus($refunded ?: '0');

        return $left->isNegative() ? BigDecimal::zero()->toScale(2) : $left->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
    }

    /**
     * @throws RuntimeException if the refund has already been resolved (completed or failed)
     */
    public function complete(RefundTransaction $refund, User $actingUser, ?string $gatewayReference = null, ?string $notes = null): RefundTransaction
    {
        if ($refund->status !== RefundTransaction::STATUS_PROCESSING) {
            throw new RuntimeException("Refund #{$refund->id} has already been resolved ({$refund->status}).");
        }

        $booking = $refund->booking;

        return DB::transaction(function () use ($refund, $booking, $actingUser, $gatewayReference, $notes) {
            $this->markCompleted($refund, $booking, $actingUser, $gatewayReference, $notes);

            return $refund->fresh();
        });
    }

    /**
     * @throws RuntimeException if the refund has already been resolved (completed or failed)
     */
    public function fail(RefundTransaction $refund, User $actingUser, string $reason): RefundTransaction
    {
        if ($refund->status !== RefundTransaction::STATUS_PROCESSING) {
            throw new RuntimeException("Refund #{$refund->id} has already been resolved ({$refund->status}).");
        }

        $booking = $refund->booking;

        return DB::transaction(function () use ($refund, $booking, $actingUser, $reason) {
            $refund->update([
                'status' => RefundTransaction::STATUS_FAILED,
                'failure_reason' => $reason,
                'completed_by_user_id' => $actingUser->id,
                'completed_at' => now(),
            ]);

            if (! $refund->passenger_cancellation_id) {
                $this->statusService->transition($booking, $refund->previous_booking_status, $actingUser, "Refund failed: {$reason}");
            }

            BookingEvent::log(
                $booking->id,
                BookingEvent::TYPE_REFUND_FAILED,
                "Refund via {$refund->method} failed: {$reason}",
                $actingUser,
            );

            return $refund->fresh();
        });
    }

    /**
     * Wallet refunds have nothing external to wait on, so initiate() credits
     * the booking owner's wallet and resolves the refund in the same
     * request rather than leaving it sitting in "processing" for no reason.
     */
    protected function completeWalletRefund(RefundTransaction $refund, Booking $booking, User $actingUser): void
    {
        $wallet = Wallet::query()->firstOrCreate([
            'tenant_id' => $booking->tenant_id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $booking->created_by_user_id,
        ]);

        $entry = $this->walletService->credit(
            $wallet,
            (string) $refund->requested_amount,
            WalletLedgerEntry::REF_REFUND,
            $booking->id,
            "Refund for booking {$booking->booking_reference}",
            $actingUser->id,
        );

        $refund->update(['wallet_ledger_entry_id' => $entry->id]);

        $this->markCompleted($refund, $booking, $actingUser, null);
    }

    protected function markCompleted(RefundTransaction $refund, Booking $booking, User $actingUser, ?string $gatewayReference, ?string $notes = null): void
    {
        $refund->update([
            'status' => RefundTransaction::STATUS_COMPLETED,
            'gateway_reference' => $gatewayReference ?? $refund->gateway_reference,
            'notes' => $notes ?? $refund->notes,
            'completed_by_user_id' => $actingUser->id,
            'completed_at' => now(),
        ]);

        // A refund for some travellers only leaves the booking as it is.
        if (! $refund->passenger_cancellation_id) {
            $this->statusService->transition($booking, Booking::STATUS_REFUNDED, $actingUser, "Refund completed ({$refund->method}).");
        }

        BookingEvent::log(
            $booking->id,
            BookingEvent::TYPE_REFUND_COMPLETED,
            "Refund of {$refund->currency} {$refund->requested_amount} completed via {$refund->method}.",
            $actingUser,
        );

        app(\App\Domains\BookingAccounts\Services\BookingMoneyNotifier::class)->refundCompleted($refund, $actingUser);
    }
}
