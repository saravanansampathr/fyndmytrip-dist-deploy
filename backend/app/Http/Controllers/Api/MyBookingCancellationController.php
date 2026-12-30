<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Booking\Services\CancellationPolicyService;
use App\Domains\Booking\Services\RefundService;
use App\Domains\Cashback\Models\CashbackCredit;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Domains\Suppliers\Services\BusSeatMapService;
use App\Domains\Suppliers\Services\FlightSeatMapService;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Self-service cancellation from My Trips, for the person who made the
 * booking (a customer, or an agent/partner for a booking they made).
 *
 * - An unpaid hold is simply released: nothing was charged.
 * - A paid booking is cancelled with the supplier, then the refund the
 *   cancellation policy allows goes straight back to the booker's wallet.
 *   Any cashback already credited for the booking is kept back from that
 *   refund, and commission paid to the selling account is reversed.
 *
 * - A guest (booked without an account, reached through Find my booking)
 *   has no wallet: their refund goes back to the card, UPI or bank account
 *   they paid with. If the gateway can't refund at once it stays
 *   "processing" for staff to finish.
 *
 * Staff keep the fuller Reports flow (gateway / bank refunds, overrides).
 */
class MyBookingCancellationController extends Controller
{
    /** Statuses the booker can cancel from. */
    public const CANCELLABLE = [Booking::STATUS_HELD, Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED];

    public function __construct(
        protected CancellationPolicyService $policies,
        protected BookingStatusService $statusService,
        protected RefundService $refundService,
        protected WalletService $walletService,
        protected SupplierOrchestrator $orchestrator,
    ) {}

    public static function canCancel(Booking $booking, ?User $user): bool
    {
        if (! $user || (int) $booking->created_by_user_id !== (int) $user->id) {
            return false;
        }
        if (! in_array($booking->status, self::CANCELLABLE, true)) {
            return false;
        }
        // Made and paid on the old website: support cancels it by hand.
        if ($booking->isImported()) {
            return false;
        }
        // Paid visa fees are non-refundable (owner's rule): support helps instead.
        // Non-refundable fares can still be cancelled; the quote shows ₹0 back.
        if ($booking->status !== Booking::STATUS_HELD && $booking->module === Booking::MODULE_VISA) {
            return false;
        }

        // Once the trip has started it can no longer be cancelled online.
        return $booking->travel_date_start === null || ! $booking->travel_date_start->isBefore(now()->startOfDay());
    }

    public function quote(Request $request, int $booking)
    {
        $model = $this->ownBooking($request, $booking);

        return response()->json(['data' => $this->quoteFor($model)]);
    }

    public function cancel(Request $request, int $booking)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            // wallet (default, instant) or source (back to the card / UPI paid with).
            'refund_to' => ['nullable', 'string', 'in:wallet,source'],
        ]);
        $user = $request->user();
        $model = $this->ownBooking($request, $booking);

        abort_unless(self::canCancel($model, $user), 422, $this->whyNot($model));

        $reason = 'Cancelled by the traveller from My Trips'.(! empty($data['reason']) ? ": {$data['reason']}" : '.');

        if ($model->status === Booking::STATUS_HELD) {
            $this->releaseWithSupplier($model, $user);
            $model = $this->statusService->transition($model, Booking::STATUS_CANCELLED, $user, $reason);

            return $this->respond($model, ['refund_amount' => '0.00', 'message' => 'Your booking hold has been cancelled. Nothing was charged.']);
        }

        $quote = $this->quoteFor($model);
        // A guest (Find my booking) has no wallet: the refund always goes back to what they paid with.
        $toSource = (bool) $user->is_guest || ($data['refund_to'] ?? 'wallet') === 'source';
        if (! $user->is_guest && $toSource && ! in_array('source', $quote['refund_options'] ?? [], true)) {
            return response()->json(['message' => 'This refund can only go to your wallet, because part of the booking was paid from the wallet or the card payment is not available to refund.'], 422);
        }

        if (! $this->releaseWithSupplier($model, $user)) {
            return response()->json(['message' => 'We could not cancel this booking with the supplier right now. Please raise a support ticket and our team will cancel it for you.'], 422);
        }

        $refundRow = null;
        DB::transaction(function () use ($model, $user, $reason, $quote, $toSource, &$refundRow) {
            $this->statusService->transition($model, Booking::STATUS_CANCELLED, $user, $reason);
            $this->reverseCommission($model, $user);

            if (BigDecimal::of($quote['refund_amount'])->isGreaterThan(0)) {
                $refundRow = $this->refundService->initiate($model->fresh(), $user, $toSource ? RefundTransaction::METHOD_GATEWAY : RefundTransaction::METHOD_WALLET, $quote['refund_amount'], [
                    'notes' => "Self-service cancellation refund ({$quote['band_label']}).",
                ]);
            }
        });

        $refund = $quote['refund_amount'];
        $message = ! BigDecimal::of($refund)->isGreaterThan(0)
            ? 'Booking cancelled. No refund is due under the cancellation policy.'
            : (! $toSource ? "Booking cancelled. ₹{$refund} has been refunded to your wallet."
                : ($refundRow?->status === RefundTransaction::STATUS_COMPLETED
                    ? "Booking cancelled. ₹{$refund} is on its way back to the card / UPI you paid with. Banks take 5 to 7 working days to show it."
                    : "Booking cancelled. We have started a refund of ₹{$refund} to the card, UPI or bank account you paid with. We will email you when it is done; bank and card refunds can take 5 to 7 working days to show."));

        return $this->respond($model->fresh(), ['refund_amount' => $refund, 'message' => $message]);
    }

    /**
     * The policy quote, less any cashback already credited for this booking.
     */
    protected function quoteFor(Booking $booking): array
    {
        if ($booking->status === Booking::STATUS_HELD) {
            return [
                'cancellable' => self::canCancel($booking, request()->user()),
                'paid' => false,
                'refund_amount' => '0.00',
                'fee_amount' => '0.00',
                'cashback_deducted' => '0.00',
                'band_label' => 'Not paid yet',
                'policy_name' => null,
                'currency' => $booking->currency ?? 'INR',
                'reason' => self::canCancel($booking, request()->user()) ? null : $this->whyNot($booking),
            ];
        }

        $booking->loadMissing('segments');
        $quote = $this->policies->quote($booking);
        // A guest can't spend cashback (no account), so none is kept back from their refund.
        $cashback = $booking->createdBy?->is_guest
            ? BigDecimal::zero()
            : BigDecimal::of((string) (CashbackCredit::query()->where('booking_id', $booking->id)->sum('amount') ?: '0'))
                // Payment-offer cashback (card, UPI, wallet offers) is kept back too
                // (audit 29 Dec 2026, ACC-3 / SEC-3).
                ->plus((string) (\App\Domains\PaymentOffers\Models\PaymentOfferClaim::query()
                    ->where('booking_id', $booking->id)->where('status', 'credited')->sum('amount') ?: '0'));
        // Travellers already cancelled on their own were refunded then: only the rest counts now.
        $left = app(\App\Domains\Booking\Services\PassengerCancellationService::class)->remainingShare($booking);
        $policyRefund = BigDecimal::of($quote['refund_amount'])->multipliedBy($left)->toScale(2, RoundingMode::HALF_UP);
        $refund = $policyRefund->minus($cashback);
        if ($refund->isNegative()) {
            $refund = BigDecimal::zero();
        }
        $total = BigDecimal::of((string) $booking->total_amount);

        return array_merge($quote, [
            'cancellable' => self::canCancel($booking, request()->user()),
            'paid' => true,
            'cashback_deducted' => (string) $cashback->toScale(2, RoundingMode::HALF_UP),
            'refund_amount' => (string) $refund->toScale(2, RoundingMode::HALF_UP),
            'fee_amount' => (string) $total->minus($refund)->toScale(2, RoundingMode::HALF_UP),
            'reason' => self::canCancel($booking, request()->user()) ? null : $this->whyNot($booking),
            // Where the refund can go: always the wallet; back to the card / UPI
            // too when that payment alone covers the refund.
            'refund_options' => $booking->createdBy?->is_guest ? ['source'] : ($this->sourceCovers($booking, $refund) ? ['wallet', 'source'] : ['wallet']),
        ]);
    }

    /** The card / UPI payment on the gateway is enough to refund this amount back to it. */
    protected function sourceCovers(Booking $booking, BigDecimal $refund): bool
    {
        if ($refund->isLessThanOrEqualTo(0)) {
            return false;
        }
        $txn = \App\Domains\Payments\Models\PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', \App\Domains\Payments\Models\PaymentTransaction::STATUS_SUCCESS)->whereNotNull('gateway_payment_id')->latest('id')->first();

        return $txn !== null && BigDecimal::of((string) $txn->amount)->isGreaterThanOrEqualTo($refund);
    }

    protected function ownBooking(Request $request, int $id): Booking
    {
        $booking = Booking::withoutTenantScope()->findOrFail($id);
        abort_unless((int) $booking->created_by_user_id === (int) $request->user()->id, 403, 'You can only cancel bookings you made.');

        return $booking;
    }

    protected function whyNot(Booking $booking): string
    {
        return match (true) {
            $booking->isImported() => 'This booking was made on our old website. Please raise a support ticket and our team will cancel it for you.',
            in_array($booking->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED], true) => 'This booking is already cancelled.',
            $booking->status === Booking::STATUS_FAILED => 'This booking did not go through, so there is nothing to cancel.',
            $booking->module === Booking::MODULE_VISA && in_array($booking->status, self::CANCELLABLE, true) => 'Visa embassy fees and our service charge are non-refundable once paid. Please raise a support ticket if you need help with your application.',
            in_array($booking->status, self::CANCELLABLE, true) => 'This trip has already started, so it can no longer be cancelled online. Please raise a support ticket.',
            default => 'This booking cannot be cancelled online.',
        };
    }

    /**
     * Cancel each supplier booking behind this one (one per flight leg).
     * Packages, visas and our own inventory have no external supplier
     * booking. Returns false when a supplier refuses or errors.
     */
    protected function releaseWithSupplier(Booking $booking, User $user): bool
    {
        if (in_array($booking->module, [Booking::MODULE_FLIGHT], true)) {
            app(FlightSeatMapService::class)->releaseForBooking($booking->id);
        }
        if ($booking->module === Booking::MODULE_BUS) {
            app(BusSeatMapService::class)->releaseForBooking($booking->id);
        }

        if (in_array($booking->module, [Booking::MODULE_HOLIDAY, Booking::MODULE_VISA], true)) {
            return true;
        }

        $refs = $booking->metadata['leg_supplier_refs'] ?? [];
        if (! $refs && $booking->supplier_code && $booking->supplier_booking_ref) {
            $refs = [['supplier_code' => $booking->supplier_code, 'supplier_booking_ref' => $booking->supplier_booking_ref]];
        }

        foreach ($refs as $ref) {
            if (empty($ref['supplier_code']) || empty($ref['supplier_booking_ref']) || $ref['supplier_code'] === 'OWN_INVENTORY') {
                continue;
            }
            try {
                $ok = $this->orchestrator->cancel($booking->tenant, $ref['supplier_code'], $ref['supplier_booking_ref']);
            } catch (Throwable $e) {
                $ok = false;
            }
            if (! $ok) {
                BookingEvent::log($booking->id, BookingEvent::TYPE_SUPPLIER_ERROR, "Supplier {$ref['supplier_code']} did not cancel {$ref['supplier_booking_ref']} for a self-service cancellation.", $user);

                return false;
            }
        }

        return true;
    }

    protected function reverseCommission(Booking $booking, User $user): void
    {
        // Also done for every other cancellation route by BookingLifecycle;
        // reversing is idempotent, so this only makes the actor explicit.
        app(\App\Domains\Commission\Services\CommissionService::class)->reverseCommission($booking, $user, 'cancelled');
    }

    protected function respond(Booking $booking, array $extra)
    {
        return response()->json(array_merge(['data' => new BookingResource($booking->load(['passengers', 'segments']))], $extra));
    }
}
