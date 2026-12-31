<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\TaxService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What happens after a booking changes status: GST invoice when it's paid
 * and confirmed, credit note when money is refunded, and the customer
 * (and, for problems, staff) messages. Called by BookingStatusService for
 * every status change; it never makes the status change itself fail.
 */
class BookingLifecycle
{
    /** Modules whose paid bookings end at 'confirmed' (fulfilled by ops), not 'ticketed'. */
    public const CONFIRM_ONLY_MODULES = [Booking::MODULE_HOLIDAY, Booking::MODULE_VISA];

    public function handle(Booking $booking, string $from, string $to, ?string $reason = null): void
    {
        // The bell (gaps-2): steps that send no customer message of their own.
        if (in_array($to, [Booking::STATUS_TICKETED, Booking::STATUS_HELD], true)) {
            $name = \App\Domains\Notifications\Services\InAppNotifier::bookingName($booking);
            app(\App\Domains\Notifications\Services\InAppNotifier::class)->forBooking($booking, 'booking_'.$to,
                $to === Booking::STATUS_TICKETED ? "Ticket issued: {$name}" : "{$name} is on hold until it is paid");
        }
        try {
            $this->documents($booking, $to);
        } catch (Throwable $e) {
            Log::error("Invoice/credit note for booking {$booking->id} failed: ".$e->getMessage());
        }

        // Booking accounts: the supplier's cost when the booking is
        // confirmed, and the refund we expect from the supplier when a
        // confirmed booking is cancelled or refunded.
        try {
            $this->supplierMoney($booking, $to);
        } catch (Throwable $e) {
            Log::warning("Supplier money record for booking {$booking->id} failed: ".$e->getMessage());
        }

        // Loyalty points: earned after the trip (daily job) or on
        // confirmation, as admin chose; points used at checkout come back
        // and earned ones are taken back when a booking is cancelled,
        // fails or is refunded.
        try {
            app(\App\Domains\Loyalty\Services\LoyaltyService::class)->onStatusChange($booking, $to);
        } catch (Throwable $e) {
            Log::warning("Loyalty points for booking {$booking->id} failed: ".$e->getMessage());
        }

        // Commission is earned only on a trip that goes ahead: take it back
        // whenever a booking is cancelled or refunded, whoever does it.
        if (in_array($to, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED], true)) {
            try {
                app(\App\Domains\Commission\Services\CommissionService::class)->reverseCommission($booking, null, $to === Booking::STATUS_REFUNDED ? 'refunded' : 'cancelled');
            } catch (Throwable $e) {
                Log::warning("Commission reversal for booking {$booking->id} failed: ".$e->getMessage());
            }
        }

        if (in_array($to, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true)) {
            try {
                app(\App\Domains\Reporting\Services\FraudService::class)->assess($booking);
            } catch (Throwable $e) {
                Log::warning("Fraud check for booking {$booking->id} failed: ".$e->getMessage());
            }
        }

        $send = function () use ($booking, $from, $to, $reason) {
            $fresh = $booking->fresh(['tenant', 'createdBy']) ?? $booking;
            try {
                if (empty(($fresh->metadata ?? [])['silent'])) {
                    $this->messages($fresh, $from, $to, $reason);
                }
            } catch (Throwable $e) {
                Log::warning("Booking {$booking->id} messages failed: ".$e->getMessage());
            }
            // Partner webhooks (signed POST to the partner's own URL).
            try {
                app(\App\Domains\Webhooks\Services\WebhookDispatcher::class)->bookingEvent($fresh, $to);
            } catch (Throwable $e) {
                Log::warning("Booking {$booking->id} webhooks failed: ".$e->getMessage());
            }
            // AI & automation workflow rules ("when a booking is paid / fails / ...").
            try {
                app(\App\Domains\Automation\Services\WorkflowEngine::class)->onStatusChange($fresh, $to);
            } catch (Throwable $e) {
                Log::warning("Booking {$booking->id} automation rules failed: ".$e->getMessage());
            }
        };

        // On the website, send after the page has answered so a slow mail
        // or SMS provider never slows a booking down.
        if (app()->runningInConsole()) {
            $send();
        } else {
            app()->terminating($send);
        }
    }

    protected function supplierMoney(Booking $booking, string $to): void
    {
        $settlements = app(\App\Domains\BookingAccounts\Services\SupplierSettlementService::class);
        $by = auth()->user();
        if ($to === Booking::STATUS_TICKETED || ($to === Booking::STATUS_CONFIRMED && in_array($booking->module, self::CONFIRM_ONLY_MODULES, true))) {
            $settlements->recordCost($booking, $by instanceof \App\Models\User ? $by : null);
        } elseif (in_array($to, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED], true)) {
            $refund = RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $booking->id)
                ->where('status', '!=', RefundTransaction::STATUS_FAILED)->latest('id')->first();
            $settlements->expectRefund($booking, $refund ? (string) $refund->requested_amount : null, $by instanceof \App\Models\User ? $by : null);
        }
    }

    protected function documents(Booking $booking, string $to): void
    {
        // Old portal bookings keep the old portal's invoice; never number a new one.
        if ($booking->isImported()) {
            return;
        }
        $tax = app(TaxService::class);

        if ($to === Booking::STATUS_TICKETED || ($to === Booking::STATUS_CONFIRMED && in_array($booking->module, self::CONFIRM_ONLY_MODULES, true))) {
            $tax->invoiceFor($booking);
        }

        if ($to === Booking::STATUS_REFUNDED) {
            $refund = RefundTransaction::query()->where('booking_id', $booking->id)->latest('id')->first();
            $tax->creditNoteFor($booking, (float) ($refund?->requested_amount ?? $booking->total_amount), 'cancellation refund');
        }
    }

    protected function messages(Booking $booking, string $from, string $to, ?string $reason): void
    {
        $notify = app(NotificationService::class);

        if ($to === Booking::STATUS_TICKETED || ($to === Booking::STATUS_CONFIRMED && in_array($booking->module, self::CONFIRM_ONLY_MODULES, true))) {
            $notify->sendForBooking('booking_confirmed', $booking);
        } elseif ($to === Booking::STATUS_CANCELLED) {
            $notify->sendForBooking('booking_cancelled', $booking, ['reason' => (string) $reason]);
        } elseif ($to === Booking::STATUS_REFUNDED) {
            $refund = RefundTransaction::query()->where('booking_id', $booking->id)->latest('id')->first();
            $notify->sendForBooking('refund_completed', $booking, [
                'refund_amount' => $booking->currency.' '.number_format((float) ($refund?->requested_amount ?? $booking->total_amount), 2),
            ]);
        } elseif ($to === Booking::STATUS_FAILED && self::wasPaid($booking)) {
            // Money was taken but the supplier didn't confirm: tell the
            // customer we're on it, and alert staff (Failed bookings page).
            $notify->sendForBooking('booking_failed', $booking, ['reason' => (string) $reason]);
            $notify->alertStaff('staff_booking_attention', $notify->bookingVars($booking, ['reason' => (string) $reason]), $booking->id);
        }
    }

    /**
     * Money actually received for this booking (successful gateway payments
     * plus wallet debits, less wallet refunds) covers its price. Used before
     * anything is sent to a supplier without a person looking at it.
     */
    public static function paidInFull(Booking $booking): bool
    {
        $gateway = (float) PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_SUCCESS)->sum('amount');
        $ledger = \App\Domains\Wallet\Models\WalletLedgerEntry::query()
            ->where('reference_type', \App\Domains\Wallet\Models\WalletLedgerEntry::REF_BOOKING_PAYMENT)
            ->where('reference_id', $booking->id)->get(['entry_type', 'amount']);
        $wallet = 0.0;
        foreach ($ledger as $e) {
            $wallet += ($e->entry_type === \App\Domains\Wallet\Models\WalletLedgerEntry::DEBIT ? 1 : -1) * (float) $e->amount;
        }
        // Card-fee and rounding slack of one rupee.
        $price = (float) ($booking->total_amount > 0 ? $booking->total_amount : $booking->recalculateTotal());

        return $gateway + $wallet + 1.0 >= $price;
    }

    public static function wasPaid(Booking $booking): bool
    {
        return PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_SUCCESS)->exists()
            || \App\Domains\Wallet\Models\WalletLedgerEntry::query()
                ->where('reference_type', \App\Domains\Wallet\Models\WalletLedgerEntry::REF_BOOKING_PAYMENT)
                ->where('reference_id', $booking->id)->exists();
    }
}
