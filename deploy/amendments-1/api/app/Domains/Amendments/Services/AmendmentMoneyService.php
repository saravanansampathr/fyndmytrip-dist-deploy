<?php

namespace App\Domains\Amendments\Services;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Support\AmendmentTypes;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Booking\Services\PassengerCancellationService;
use App\Domains\Booking\Services\RefundService;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The money and booking side of finishing an amendment. Nothing here is
 * new money machinery: refunds go through RefundService (and, for some
 * travellers, PassengerCancellationService, which already reverses their
 * commission share and issues the credit note), charges come off the
 * wallet that paid for the booking, and our own fee gets a GST debit note.
 * Money approvals are checked by the caller before this runs.
 */
class AmendmentMoneyService
{
    public function __construct(
        protected RefundService $refunds,
        protected PassengerCancellationService $travellerCancellations,
        protected BookingStatusService $statuses,
        protected WalletService $wallets,
        protected TaxService $tax,
    ) {}

    /** whole | travellers | legs: what a cancelling amendment takes off the booking. */
    public static function scopeOf(Amendment $a): string
    {
        if ($a->segment_ids) {
            $all = \App\Domains\Booking\Models\BookingSegment::query()->where('booking_id', $a->booking_id)->count();
            if (count($a->segment_ids) < $all) {
                return 'legs';
            }
        }
        if ($a->passenger_ids) {
            $left = BookingPassenger::query()->where('booking_id', $a->booking_id)->whereNull('cancelled_at')->whereNotIn('id', $a->passenger_ids)->count();
            if ($left > 0) {
                return 'travellers';
            }
        }

        return 'whole';
    }

    /** Most that can go back for this amendment: what is left to refund and, for some travellers, their share. */
    public function refundCap(Amendment $a): BigDecimal
    {
        $booking = $this->bookingOf($a);
        $left = $this->refunds->refundableAmount($booking);
        if ($a->passenger_cancellation_id && ($c = PassengerCancellation::query()->find($a->passenger_cancellation_id))) {
            return BigDecimal::min($left, $this->travellerCancellations->maxRefund($c))->toScale(2, RoundingMode::DOWN);
        }
        if (self::scopeOf($a) === 'travellers') {
            return BigDecimal::min($left, $this->travellerCancellations->shareOf($booking, $a->passengers()))->toScale(2, RoundingMode::DOWN);
        }

        return $left->toScale(2, RoundingMode::DOWN);
    }

    /** What the booked travellers/legs are worth, so staff can see the share next to the supplier's figures. */
    public function bookedShare(Amendment $a): string
    {
        $booking = $this->bookingOf($a);

        return (string) ($a->passenger_ids ? $this->travellerCancellations->shareOf($booking, $a->passengers()) : BigDecimal::of((string) $booking->total_amount)->toScale(2));
    }

    /**
     * Settle the amendment's money and apply the change to the booking.
     *
     * @param  array{refund_to?: string, charge_method?: string, charge_reference?: ?string, note?: ?string, new_date?: ?string, new_pnr?: ?string, new_ticket_numbers?: ?array, new_supplier_ref?: ?string}  $opts
     * @return array<string, mixed> what was done, stored on the amendment
     */
    public function settle(Amendment $a, User $by, array $opts): array
    {
        $booking = Booking::withoutTenantScope()->lockForUpdate()->findOrFail($a->booking_id);
        $refund = BigDecimal::of((string) ($a->customer_refund ?? 0));
        $pays = BigDecimal::of((string) ($a->customer_pays ?? 0));
        $done = [];
        $kind = AmendmentTypes::get($a->type)['money'];
        $cancels = in_array($a->type, [AmendmentTypes::CANCELLATION, AmendmentTypes::VOID, AmendmentTypes::FULL_REFUND], true);
        $refundTo = $opts['refund_to'] ?? ($booking->createdBy?->is_guest ? 'source' : 'wallet');
        $method = $refundTo === 'source' ? RefundTransaction::METHOD_GATEWAY : RefundTransaction::METHOD_WALLET;
        $label = "Amendment {$a->reference} (".AmendmentTypes::label($a->type).')';

        if ($refund->isGreaterThan(0)) {
            abort_if($refund->isGreaterThan($this->refundCap($a)), 422, "The refund can be at most {$booking->currency} {$this->refundCap($a)}: what is left to refund on this booking".($a->passenger_ids ? ' and these travellers\' share' : '').'.');
        }

        // 1. Take the change off the booking and send the money back.
        if ($cancels && $a->passenger_cancellation_id) {
            $c = PassengerCancellation::query()->findOrFail($a->passenger_cancellation_id);
            if ($c->status === PassengerCancellation::STATUS_REQUESTED) {
                AmendmentService::$settling = true;
                try {
                    $c = $this->travellerCancellations->confirm($c, $by, (string) $refund->toScale(2), $label);
                } finally {
                    AmendmentService::$settling = false;
                }
            }
            $done['refund_transaction_id'] = $c->refund_transaction_id;
            $done['credit_note_id'] = $this->latestCreditNoteId($booking);
        } elseif ($cancels && self::scopeOf($a) === 'whole') {
            if (in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true)) {
                $booking = $this->statuses->transition($booking, Booking::STATUS_CANCELLED, $by, "{$label} done with the supplier.");
                app(\App\Domains\Commission\Services\CommissionService::class)->reverseCommission($booking, $by, 'cancelled');
            }
            if ($refund->isGreaterThan(0)) {
                $row = $this->refunds->initiate($booking->fresh(), $by, $method, (string) $refund->toScale(2), ['notes' => "{$label}: refund after the supplier's charges."]);
                $done['refund_transaction_id'] = $row->id;
                $done['credit_note_id'] = $this->latestCreditNoteId($booking);
            }
            BookingPassenger::query()->where('booking_id', $booking->id)->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
        } elseif ($refund->isGreaterThan(0)) {
            // A leg, a no-show tax refund or anything else that gives money
            // back while the booking stays: a partial refund plus a credit note.
            $row = $this->refunds->initiatePartial($booking, $by, $method, (string) $refund->toScale(2), null, "{$label}: partial refund.");
            $done['refund_transaction_id'] = $row->id;
            if (! $booking->isImported()) {
                $done['credit_note_id'] = $this->tax->creditNoteFor($booking, (float) (string) $refund, strtolower(AmendmentTypes::label($a->type)).' refund')?->id;
            }
        }

        // 2. Charges: off the wallet that paid for the booking, or paid some other way, or waived.
        if ($pays->isGreaterThan(0)) {
            $how = $opts['charge_method'] ?? 'wallet';
            abort_unless(in_array($how, ['wallet', 'collected', 'waived'], true), 422, 'Choose how the charge was paid: wallet, collected or waived.');
            if ($how === 'wallet') {
                $wallet = $this->payingWallet($booking);
                abort_unless($wallet, 422, 'This booking was not paid from a wallet. Mark the charge as collected (with the payment reference) or waived.');
                try {
                    $entry = $this->wallets->debit($wallet, (string) $pays->toScale(2), WalletLedgerEntry::REF_ADJUSTMENT, $booking->id, "{$label} charges on booking {$booking->booking_code}", $by->id);
                } catch (\Throwable $e) {
                    throw new HttpException(422, 'The wallet could not be charged: '.$e->getMessage());
                }
                $done['wallet_ledger_entry_id'] = $entry->id;
            } elseif ($how === 'collected') {
                abort_if(blank($opts['charge_reference'] ?? null), 422, 'Give the payment reference for the charge you collected.');
            } else {
                abort_if(blank($opts['note'] ?? null), 422, 'Say why the charge is waived.');
            }
            $done['charge_method'] = $how;
            $done['charge_reference'] = $opts['charge_reference'] ?? null;
        }

        // 3. GST debit note for our own fee, when it was kept or paid.
        $fee = BigDecimal::of((string) ($a->our_fee ?? 0));
        $gst = BigDecimal::of((string) ($a->our_fee_gst ?? 0));
        if ($fee->isGreaterThan(0) && ($done['charge_method'] ?? null) !== 'waived' && ! $booking->isImported()) {
            $done['debit_note_id'] = $this->tax->debitNoteFor($booking, (float) (string) $fee->plus($gst), (float) (string) $gst, "{$a->reference} ".strtolower(AmendmentTypes::label($a->type)).' service fee')?->id;
        }

        // 4. The change itself on the booking.
        $this->applyChange($a, $booking, $by, $opts);
        $who = $a->passengers()->pluck('id')->all();
        BookingPassenger::query()->whereIn('id', $who)->update(['amendment_status' => $cancels ? 'cancelled' : $a->type]);

        BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "{$label} completed. Refund {$booking->currency} {$refund->toScale(2)}, charges {$booking->currency} {$pays->toScale(2)}"
            .(isset($done['charge_method']) ? " ({$done['charge_method']})" : '').'.', $by);

        return $done;
    }

    /** Dates, names and ticket numbers that change with the amendment. */
    protected function applyChange(Amendment $a, Booking $booking, User $by, array $opts): void
    {
        $meta = $booking->metadata ?? [];
        $changed = [];
        if (! empty($opts['new_date']) || ($a->type === AmendmentTypes::DATE_CHANGE && ! empty($a->details['new_date']))) {
            $new = \Carbon\Carbon::parse($opts['new_date'] ?? $a->details['new_date']);
            if ($booking->travel_date_start) {
                $shift = $booking->travel_date_start->copy()->startOfDay()->diffInDays($new->copy()->startOfDay(), false);
                $booking->travel_date_end = $booking->travel_date_end ? $booking->travel_date_end->copy()->addDays((int) $shift) : null;
            }
            $booking->travel_date_start = $new->toDateString();
            $changed[] = 'travel date '.$new->format('d M Y');
            BookingEvent::log($booking->id, BookingEvent::TYPE_RESCHEDULED, "Travel date changed to {$new->toDateString()} ({$a->reference}).", $by);
        }
        if (! empty($opts['new_pnr'])) {
            $meta['pnr_history'][] = ['pnr' => $meta['pnr'] ?? null, 'at' => now()->toIso8601String(), 'amendment' => $a->reference];
            $meta['pnr'] = mb_substr((string) $opts['new_pnr'], 0, 20);
            $changed[] = 'PNR '.$meta['pnr'];
        }
        if (! empty($opts['new_ticket_numbers'])) {
            $meta['previous_ticket_numbers'] = $meta['ticket_numbers'] ?? null;
            $meta['ticket_numbers'] = array_values(array_slice(array_map(fn ($t) => mb_substr((string) $t, 0, 30), (array) $opts['new_ticket_numbers']), 0, 20));
            $changed[] = 'new tickets';
            BookingEvent::log($booking->id, BookingEvent::TYPE_REISSUED, "New ticket numbers issued ({$a->reference}).", $by);
        }
        if (! empty($opts['new_supplier_ref'])) {
            $meta['previous_supplier_refs'][] = $booking->supplier_booking_ref;
            $booking->supplier_booking_ref = mb_substr((string) $opts['new_supplier_ref'], 0, 100);
        }
        if ($a->type === AmendmentTypes::NAME_CORRECTION) {
            foreach ((array) ($a->details['corrected_names'] ?? []) as $fix) {
                $p = BookingPassenger::query()->where('booking_id', $booking->id)->find((int) ($fix['passenger_id'] ?? 0));
                if (! $p) {
                    continue;
                }
                $p->forceFill(array_filter([
                    'first_name' => $fix['first_name'] ?? null, 'last_name' => array_key_exists('last_name', $fix) ? (string) $fix['last_name'] : null,
                    'name' => trim(($fix['first_name'] ?? $p->first_name).' '.($fix['last_name'] ?? $p->last_name)),
                ], fn ($v) => $v !== null))->save();
            }
            $changed[] = 'names corrected';
        }
        $booking->metadata = $meta;
        $booking->save();
        if ($changed) {
            BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "Changed by {$a->reference}: ".implode(', ', $changed).'.', $by);
        }
    }

    /** The wallet the booking was paid from (where charges go and wallet refunds return). */
    public function payingWallet(Booking $booking): ?Wallet
    {
        $id = WalletLedgerEntry::query()->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('reference_id', $booking->id)
            ->where('entry_type', WalletLedgerEntry::DEBIT)->latest('id')->value('wallet_id');

        return $id ? Wallet::withoutTenantScope()->find($id) : null;
    }

    protected function latestCreditNoteId(Booking $booking): ?int
    {
        return \App\Domains\Settings\Models\InvoiceDocument::query()->where('booking_id', $booking->id)
            ->where('type', \App\Domains\Settings\Models\InvoiceDocument::TYPE_CREDIT_NOTE)->latest('id')->value('id');
    }

    protected function bookingOf(Amendment $a): Booking
    {
        return Booking::withoutTenantScope()->findOrFail($a->booking_id);
    }
}
