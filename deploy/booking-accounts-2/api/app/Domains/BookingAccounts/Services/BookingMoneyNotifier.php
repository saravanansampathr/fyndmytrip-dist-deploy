<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The emails around a booking's money, to both sides:
 *
 *   customer  "refund started" (with where the money goes); "refund
 *             completed" is already sent by BookingLifecycle.
 *   supplier  "booking cancelled, please refund" and a reminder when the
 *             refund is late, to the supplier's refunds email set in
 *             Booking accounts → Settings (no email set: nothing is sent,
 *             the timeline says so).
 *   staff     one line to the alert list for every money step.
 *
 * Texts are editable in Admin settings → Messages. Every message is logged
 * against the booking, so it shows on the booking's activity timeline.
 * Nothing here can make a refund or a cancellation fail.
 */
class BookingMoneyNotifier
{
    public function __construct(protected NotificationService $notify, protected SettingsService $settings) {}

    public static function refundTo(RefundTransaction $refund): string
    {
        return match ($refund->method) {
            RefundTransaction::METHOD_WALLET => 'your wallet',
            RefundTransaction::METHOD_GATEWAY => 'the card / UPI / account you paid with',
            RefundTransaction::METHOD_BANK_TRANSFER => 'your bank account'.($refund->bank_account_number ? ' ending '.substr((string) $refund->bank_account_number, -4) : ''),
            default => $refund->method,
        };
    }

    /** The same, worded for staff screens ("the customer's wallet"). */
    public static function refundToForStaff(RefundTransaction $refund): string
    {
        return str_replace(['your wallet', 'your bank account', 'they paid with', 'you paid with'], ["the customer's wallet", "the customer's bank account", 'they paid with', 'they paid with'], self::refundTo($refund));
    }

    public function refundStarted(RefundTransaction $refund, ?User $by): void
    {
        $this->later(function () use ($refund, $by) {
            $booking = $refund->booking()->withoutGlobalScopes()->first();
            if (! $booking) {
                return;
            }
            $amount = $refund->currency.' '.number_format((float) $refund->requested_amount, 2);
            // A wallet refund is done at once: the customer gets "refund completed" instead.
            if ($refund->method !== RefundTransaction::METHOD_WALLET && empty(($booking->metadata ?? [])['silent'])) {
                $this->notify->sendForBooking('refund_initiated', $booking, ['refund_amount' => $amount, 'refund_to' => self::refundTo($refund)]);
            }
            $this->staffStep($booking, 'Refund started', $amount, self::refundTo($refund), $by);
        });
    }

    public function refundCompleted(RefundTransaction $refund, ?User $by): void
    {
        $this->later(function () use ($refund, $by) {
            $booking = $refund->booking()->withoutGlobalScopes()->first();
            if ($booking) {
                $this->staffStep($booking, 'Refund completed', $refund->currency.' '.number_format((float) $refund->requested_amount, 2), self::refundTo($refund), $by);
            }
        });
    }

    public function supplierCancellation(Booking $booking, SupplierSettlement $row): void
    {
        if (config('booking_accounts.silent') || ! $this->settings->value('booking_accounts', 'email_supplier_on_cancel', true)) {
            return;
        }
        $this->later(function () use ($booking, $row) {
            $this->toSupplier('supplier_cancellation', $booking, $row);
        });
    }

    /** @return bool whether an email went out */
    public function supplierRefundLate(SupplierSettlement $row): bool
    {
        $booking = $row->booking()->withoutGlobalScopes()->first();
        if (! $booking) {
            return false;
        }
        $sent = $this->toSupplier('supplier_refund_reminder', $booking, $row);
        $this->staffStep($booking, 'Supplier refund is late', $row->currency.' '.number_format((float) $row->expected_amount, 2), 'our account', null, $row);

        return $sent;
    }

    public function staffStep(Booking $booking, string $step, string $amount, string $to, ?User $by, ?SupplierSettlement $row = null): void
    {
        if (! $this->settings->value('booking_accounts', 'email_staff_on_money_steps', true)) {
            return;
        }
        try {
            // The alert list can include staff without the accounts right, so
            // supplier figures stay in Booking accounts, not in this email.
            $this->notify->alertStaff('staff_money_step', $this->notify->bookingVars($booking, [
                'step' => $step,
                'refund_amount' => $row ? 'see Booking accounts' : $amount,
                'refund_to' => $to,
                'handled_by' => $by ? ($by->name ?: $by->email) : 'System',
                'supplier_name' => $row ? $this->supplierName($row->supplier_code) : $this->supplierName((string) $booking->supplier_code),
                'supplier_ref' => $row?->reference ?? (string) $booking->supplier_booking_ref,
                'expected_amount' => '',
            ]), $booking->id);
        } catch (Throwable $e) {
            Log::warning("Staff money email for booking {$booking->id} failed: ".$e->getMessage());
        }
    }

    public function supplierEmail(string $code): ?string
    {
        $emails = (array) $this->settings->value('booking_accounts', 'supplier_emails', []);
        $email = trim((string) ($emails[strtoupper($code)] ?? $emails[$code] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function supplierName(string $code): string
    {
        try {
            return (string) (Supplier::query()->where('code', strtoupper($code))->value('name') ?: $code);
        } catch (Throwable) {
            return $code;
        }
    }

    protected function toSupplier(string $event, Booking $booking, SupplierSettlement $row): bool
    {
        try {
            $email = $this->supplierEmail($row->supplier_code);
            if (! $email) {
                BookingEvent::log($booking->id, 'supplier_email_skipped', "No refunds email is set for {$row->supplier_code} (Booking accounts → Settings), so the supplier was not emailed.");

                return false;
            }
            $log = $this->notify->send($event, 'email', $email, $this->notify->bookingVars($booking, [
                'supplier_name' => $this->supplierName($row->supplier_code),
                'supplier_ref' => $row->reference ?: (string) $booking->supplier_booking_ref,
                'expected_amount' => $row->currency.' '.number_format((float) $row->expected_amount, 2),
                'due_date' => $row->expected_on?->format('d M Y') ?? '',
            ]), $booking->tenant, $booking->id);
            if ($event === 'supplier_refund_reminder') {
                $row->update(['reminded_at' => now()]);
            }

            return $log !== null;
        } catch (Throwable $e) {
            Log::warning("Supplier email {$event} for booking {$booking->id} failed: ".$e->getMessage());

            return false;
        }
    }

    /** After the page has answered on the website, at once in jobs and tests. */
    protected function later(callable $fn): void
    {
        $run = function () use ($fn) {
            try {
                $fn();
            } catch (Throwable $e) {
                Log::warning('Booking money email failed: '.$e->getMessage());
            }
        };
        app()->runningInConsole() ? $run() : app()->terminating($run);
    }
}
