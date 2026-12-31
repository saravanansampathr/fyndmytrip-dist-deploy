<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Cancelling some of a booking's travellers while the others still travel
 * (30 Dec 2026, owner's choice: travellers and agents ask online, staff
 * confirm the refund with the supplier).
 *
 *  1. quote(): the estimated refund for the chosen travellers. Their share of
 *     the booking (an infant counts as a tenth of a seat, as airlines charge)
 *     times the cancellation band's refund %, less the band's flat fee.
 *  2. request(): stores the request; the travellers show "cancellation
 *     requested" and can't be picked again. The booking stays as it is.
 *  3. confirm() by staff, once the supplier has cancelled those travellers:
 *     refunds the amount the supplier returns (to the wallet or the card / UPI),
 *     marks the travellers cancelled, takes back their share of the agent's
 *     commission and issues a credit note. reject() closes the request.
 *
 * Cancelling every remaining traveller is a normal cancellation of the
 * booking; the refund quote for it then covers only the travellers left.
 */
class PassengerCancellationService
{
    public const INFANT_WEIGHT = '0.1';

    public function __construct(
        protected CancellationPolicyService $policies,
        protected RefundService $refunds,
        protected WalletService $wallets,
    ) {}

    public static function weight(BookingPassenger $p): BigDecimal
    {
        return BigDecimal::of($p->passenger_type === BookingPassenger::TYPE_INFANT ? self::INFANT_WEIGHT : '1');
    }

    /** Travellers still travelling and not already in an open request. */
    public function selectable(Booking $booking): Collection
    {
        return $booking->passengers()->whereNull('cancelled_at')->whereNull('cancellation_id')->get();
    }

    /** Share of the booking's value still travelling (1 when nobody was cancelled on their own). */
    public function remainingShare(Booking $booking): BigDecimal
    {
        $all = $booking->passengers()->get();
        $total = $all->reduce(fn ($c, $p) => $c->plus(self::weight($p)), BigDecimal::zero());
        if ($total->isZero()) {
            return BigDecimal::one();
        }
        $left = $all->whereNull('cancelled_at')->reduce(fn ($c, $p) => $c->plus(self::weight($p)), BigDecimal::zero());

        return $left->dividedBy($total, 6, RoundingMode::HALF_UP);
    }

    /** @return array{passengers: array, estimate_amount: string, band_label: string, refund_percentage: string, flat_fee: string, note: string} */
    public function quote(Booking $booking, array $passengerIds): array
    {
        $chosen = $this->validateChoice($booking, $passengerIds);
        $policy = $this->policies->quote($booking);
        $share = $this->shareOf($booking, $chosen);
        $estimate = $share->multipliedBy($policy['refund_percentage'])->dividedBy(100, 2, RoundingMode::HALF_UP)->minus($policy['flat_fee']);
        $refundable = $this->refunds->refundableAmount($booking);
        if ($estimate->isNegative()) {
            $estimate = BigDecimal::zero();
        }
        if ($estimate->isGreaterThan($refundable)) {
            $estimate = $refundable;
        }

        return [
            'passengers' => $chosen->map(fn ($p) => ['id' => $p->id, 'name' => trim(($p->title ? $p->title.' ' : '').($p->first_name ?: $p->name).' '.$p->last_name), 'type' => $p->passenger_type])->values()->all(),
            'share_amount' => (string) $share->toScale(2),
            'estimate_amount' => (string) $estimate->toScale(2, RoundingMode::HALF_UP),
            'band_label' => $policy['band_label'],
            'refund_percentage' => $policy['refund_percentage'],
            'flat_fee' => $policy['flat_fee'],
            'currency' => $booking->currency ?? 'INR',
            'note' => 'This is an estimate. Our team confirms the final refund with the airline or supplier, usually within 2 working days.',
        ];
    }

    public function request(Booking $booking, User $by, array $passengerIds, ?string $reason, string $refundTo = 'wallet', ?\App\Domains\Amendments\Models\Amendment $fromAmendment = null): PassengerCancellation
    {
        return DB::transaction(function () use ($booking, $by, $passengerIds, $reason, $refundTo, $fromAmendment) {
            $booking = Booking::withoutTenantScope()->lockForUpdate()->findOrFail($booking->id);
            $q = $this->quote($booking, $passengerIds);
            $c = PassengerCancellation::query()->create([
                'tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'passenger_ids' => array_column($q['passengers'], 'id'),
                'requested_by_user_id' => $by->id, 'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
                'estimate_amount' => $q['estimate_amount'], 'refund_to' => $refundTo, 'status' => PassengerCancellation::STATUS_REQUESTED,
            ]);
            BookingPassenger::query()->whereIn('id', $c->passenger_ids)->update(['cancellation_id' => $c->id]);
            BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE,
                'Cancellation asked for '.implode(', ', array_column($q['passengers'], 'name')).". Estimated refund {$q['currency']} {$q['estimate_amount']}; our team confirms it with the supplier.", $by);
            // The amendment desk follows it up with the supplier (31 Dec).
            if (! $fromAmendment) {
                app(\App\Domains\Amendments\Services\AmendmentService::class)->fromTravellerCancellation($c, $by);
            }

            return $c;
        });
    }

    /** Staff, after the supplier has cancelled these travellers: refund $amount and close the request. */
    /** These travellers' part of what was paid for the booking (an infant counts a tenth). */
    public function shareOf(Booking $booking, $chosen): BigDecimal
    {
        $totalWeight = $booking->passengers()->get()->reduce(fn ($c, $p) => $c->plus(self::weight($p)), BigDecimal::zero());
        $chosenWeight = collect($chosen)->reduce(fn ($c, $p) => $c->plus(self::weight($p)), BigDecimal::zero());
        if ($totalWeight->isZero()) {
            return BigDecimal::zero()->toScale(2);
        }

        return BigDecimal::of((string) $booking->total_amount)->multipliedBy($chosenWeight)->dividedBy($totalWeight, 2, RoundingMode::HALF_UP);
    }

    /** The most staff can refund for a request: those travellers' share, and never more than is left to refund. */
    public function maxRefund(PassengerCancellation $c): BigDecimal
    {
        $booking = Booking::withoutTenantScope()->findOrFail($c->booking_id);
        $share = $this->shareOf($booking, BookingPassenger::query()->whereIn('id', (array) $c->passenger_ids)->get());
        $left = BigDecimal::of((string) $this->refunds->refundableAmount($booking));

        return $share->isLessThan($left) ? $share : $left->toScale(2, RoundingMode::DOWN);
    }

    public function confirm(PassengerCancellation $c, User $by, string $amount, ?string $note = null): PassengerCancellation
    {
        return DB::transaction(function () use ($c, $by, $amount, $note) {
            $c = PassengerCancellation::query()->lockForUpdate()->findOrFail($c->id);
            abort_unless($c->status === PassengerCancellation::STATUS_REQUESTED, 409, 'This cancellation has already been decided.');
            $booking = Booking::withoutTenantScope()->lockForUpdate()->findOrFail($c->booking_id);
            abort_if(BigDecimal::of($amount)->isNegative(), 422, 'The refund cannot be negative.');
            $max = $this->maxRefund($c);
            abort_if(BigDecimal::of($amount)->isGreaterThan($max), 422, "The refund can be at most {$booking->currency} {$max}: these travellers' share of what was paid, and no more than is left to refund.");

            $refund = null;
            if (BigDecimal::of($amount)->isGreaterThan(0)) {
                $method = $c->refund_to === 'source' ? RefundTransaction::METHOD_GATEWAY : RefundTransaction::METHOD_WALLET;
                $refund = $this->refunds->initiatePartial($booking, $by, $method, $amount, $c, 'Refund for travellers cancelled on their own'.($note ? ": {$note}" : '.'));
            }

            $now = now();
            BookingPassenger::query()->whereIn('id', $c->passenger_ids)->update(['cancelled_at' => $now]);
            $c->update(['status' => PassengerCancellation::STATUS_CONFIRMED, 'confirmed_amount' => $amount, 'decided_by_user_id' => $by->id,
                'decided_at' => $now, 'decision_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'refund_transaction_id' => $refund?->id]);

            $this->reverseCommissionShare($booking, $c, $by);
            if ($refund && ! $booking->isImported()) {
                app(TaxService::class)->creditNoteFor($booking, (float) $amount, 'traveller cancellation refund');
            }
            BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "Traveller cancellation confirmed; refund {$booking->currency} {$amount}.", $by);
            // Amendment desk: the matching request is done too.
            app(\App\Domains\Amendments\Services\AmendmentService::class)->syncTravellerCancellation($c->fresh(), $by);

            return $c->fresh();
        });
    }

    public function reject(PassengerCancellation $c, User $by, string $reason): PassengerCancellation
    {
        return DB::transaction(function () use ($c, $by, $reason) {
            $c = PassengerCancellation::query()->lockForUpdate()->findOrFail($c->id);
            abort_unless($c->status === PassengerCancellation::STATUS_REQUESTED, 409, 'This cancellation has already been decided.');
            BookingPassenger::query()->whereIn('id', $c->passenger_ids)->where('cancellation_id', $c->id)->update(['cancellation_id' => null]);
            $c->update(['status' => PassengerCancellation::STATUS_REJECTED, 'decided_by_user_id' => $by->id, 'decided_at' => now(), 'decision_note' => mb_substr($reason, 0, 500)]);
            BookingEvent::log($c->booking_id, BookingEvent::TYPE_MANUAL_NOTE, "Traveller cancellation not done: {$reason}", $by);
            // Amendment desk: the matching request is closed as not possible.
            app(\App\Domains\Amendments\Services\AmendmentService::class)->syncTravellerCancellation($c->fresh(), $by);

            return $c->fresh();
        });
    }

    /** The agent's commission for these travellers' share comes back out of their wallet. */
    protected function reverseCommissionShare(Booking $booking, PassengerCancellation $c, User $by): void
    {
        $credit = CommissionCredit::query()->where('booking_id', $booking->id)->first();
        if (! $credit || $credit->isReversed() || BigDecimal::of((string) $credit->amount)->isLessThanOrEqualTo(0)) {
            return;
        }
        $all = $booking->passengers()->get();
        $total = $all->reduce(fn ($s, $p) => $s->plus(self::weight($p)), BigDecimal::zero());
        $mine = $all->whereIn('id', $c->passenger_ids)->reduce(fn ($s, $p) => $s->plus(self::weight($p)), BigDecimal::zero());
        if ($total->isZero() || $mine->isZero()) {
            return;
        }
        $share = BigDecimal::of((string) $credit->amount)->multipliedBy($mine)->dividedBy($total, 2, RoundingMode::HALF_UP);
        $already = BigDecimal::of((string) ($booking->metadata['commission_reversed_partial'] ?? '0'));
        $share = BigDecimal::min($share, BigDecimal::of((string) $credit->amount)->minus($already));
        if ($share->isLessThanOrEqualTo(0)) {
            return;
        }
        $walletId = WalletLedgerEntry::query()->whereKey($credit->wallet_ledger_entry_id)->value('wallet_id');
        $wallet = $walletId ? Wallet::withoutTenantScope()->find($walletId) : null;
        try {
            if (! $wallet) {
                throw new \RuntimeException('partner wallet not found');
            }
            $this->wallets->debit($wallet, (string) $share, WalletLedgerEntry::REF_ADJUSTMENT, $booking->id,
                "Commission taken back for travellers cancelled on booking {$booking->booking_code}", $by->id);
        } catch (\Throwable $e) {
            BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "Commission of {$share} for the cancelled travellers could not be taken back automatically ({$e->getMessage()}). Please adjust the partner wallet.", $by);

            return;
        }
        $meta = $booking->metadata ?? [];
        $meta['commission_reversed_partial'] = (string) $already->plus($share)->toScale(2);
        $booking->forceFill(['metadata' => $meta, 'commission_amount' => (string) BigDecimal::of((string) $booking->commission_amount)->minus($share)->toScale(2)])->save();
    }

    /** The chosen travellers, or a 422 that says what is wrong. */
    protected function validateChoice(Booking $booking, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $selectable = $this->selectable($booking);
        $chosen = $selectable->whereIn('id', $ids);
        if (! $ids || $chosen->count() !== count($ids)) {
            throw new HttpException(422, 'Choose travellers on this booking who are still travelling and not already being cancelled.');
        }
        $left = $booking->passengers()->whereNull('cancelled_at')->get()->reject(fn ($p) => in_array($p->id, $ids, true) || $p->cancellation_id);
        if ($left->isEmpty()) {
            throw new HttpException(422, 'To cancel everyone, cancel the whole booking instead.');
        }
        $adults = $left->where('passenger_type', BookingPassenger::TYPE_ADULT)->count() + $left->whereNull('passenger_type')->count();
        if ($adults === 0 || $left->where('passenger_type', BookingPassenger::TYPE_INFANT)->count() > $adults) {
            throw new HttpException(422, 'Children and infants cannot travel without an adult, and each infant needs an adult of their own. Cancel them too, or keep an adult on the booking.');
        }

        return $chosen->values();
    }
}
