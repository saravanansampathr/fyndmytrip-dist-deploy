<?php

namespace App\Domains\Amendments\Services;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Models\AmendmentNote;
use App\Domains\Amendments\Support\AmendmentTypes;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Booking\Services\PassengerCancellationService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The amendment desk: a traveller, partner or staff member asks for a change
 * on a booking; it is assigned to a staff member and sent to the supplier at
 * once (API where the supplier has one, else email, else by hand); the
 * supplier's charges come back as a quote; the person who asked accepts or
 * declines; staff finish it and the money is settled.
 *
 *   request() -> sendToSupplier() -> recordQuote() -> sendQuote()
 *     -> decide(accept) -> [supplier does it] -> complete()
 *   with reject(), withdraw(), decide(decline) as the ends, and
 *   followUps() (every 15 minutes) chasing suppliers and escalating.
 */
class AmendmentService
{
    /** True while this service settles a traveller cancellation itself, so the sync hook stays quiet. */
    public static bool $settling = false;

    public function __construct(
        protected AmendmentSettings $settings,
        protected AmendmentNotifier $notifier,
        protected SupplierAmendmentService $supplier,
        protected AmendmentMoneyService $money,
        protected PassengerCancellationService $travellerCancellations,
        protected BookingStatusService $statuses,
    ) {}

    // ---------------------------------------------------------------- asking

    /**
     * @param  array{type: string, passenger_ids?: array, segment_ids?: array, details?: array, reason?: ?string}  $data
     */
    public function request(Booking $booking, User $by, array $data, string $source): Amendment
    {
        abort_unless($this->settings->get('enabled', true), 422, 'Online changes are switched off. Please contact support.');
        $type = (string) $data['type'];
        $staff = $by->isPlatformStaff();
        $allowed = array_column(AmendmentTypes::forBooking($booking, $staff, (bool) $this->settings->get('holds_requests', true)), 'type');
        abort_unless(in_array($type, $allowed, true), 422, $this->whyNot($booking, $type));
        abort_unless(in_array($booking->status, [Booking::STATUS_HELD, Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true), 422, 'This booking can no longer be changed.');
        $afterTravel = in_array($type, [AmendmentTypes::NO_SHOW, AmendmentTypes::FULL_REFUND, AmendmentTypes::OTHER], true);
        abort_if(! $afterTravel && $booking->travel_date_end && $booking->travel_date_end->isBefore(now()->startOfDay()), 422, 'This trip is over. For a tax refund on a missed flight, choose "No-show tax refund".');

        [$passengerIds, $segmentIds] = $this->validScope($booking, $type, (array) ($data['passenger_ids'] ?? []), (array) ($data['segment_ids'] ?? []));
        $details = $this->cleanDetails($booking, $type, (array) ($data['details'] ?? []), $passengerIds);
        $reason = isset($data['reason']) ? mb_substr(trim((string) $data['reason']), 0, 1000) : null;
        abort_if($type === AmendmentTypes::OTHER && blank($reason), 422, 'Tell us what you would like changed.');

        $dupe = Amendment::query()->where('booking_id', $booking->id)->where('type', $type)->whereIn('status', Amendment::OPEN)->first();
        abort_if($dupe && in_array($type, [AmendmentTypes::CANCELLATION, AmendmentTypes::FULL_REFUND, AmendmentTypes::VOID, AmendmentTypes::DATE_CHANGE], true),
            409, "There is already an open request of this kind on this booking ({$dupe?->reference}). Add to that one instead.");

        if ($type === AmendmentTypes::RELEASE_HOLD) {
            return $this->releaseHold($booking, $by, $source, $reason);
        }

        $a = DB::transaction(function () use ($booking, $by, $type, $source, $passengerIds, $segmentIds, $details, $reason) {
            $a = Amendment::query()->create([
                'tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'reference' => 'TMP-'.bin2hex(random_bytes(8)),
                'type' => $type, 'status' => Amendment::STATUS_REQUESTED, 'source' => $source,
                'passenger_ids' => $passengerIds ?: null, 'segment_ids' => $segmentIds ?: null, 'details' => $details ?: null, 'reason' => $reason,
                'requested_by_user_id' => $by->id, 'supplier_code' => $booking->supplier_code, 'currency' => $booking->currency ?: 'INR',
            ]);
            $a->reference = 'AMD'.now()->format('ymd').str_pad((string) $a->id, 5, '0', STR_PAD_LEFT);
            $a->save();

            // Some travellers off a flight or bus: the traveller-cancellation
            // record (30 Dec) holds them, so both screens show the same thing.
            if ($type === AmendmentTypes::CANCELLATION && AmendmentMoneyService::scopeOf($a) === 'travellers' && in_array($booking->module, [Booking::MODULE_FLIGHT, Booking::MODULE_BUS], true)) {
                $c = $this->travellerCancellations->request($booking, $by, $passengerIds, $reason, $by->is_guest ? 'source' : 'wallet', $a);
                $a->passenger_cancellation_id = $c->id;
                $a->save();
            }

            $this->note($a, null, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, AmendmentTypes::label($type).' asked for by '.($by->name ?: 'the traveller').'.');
            BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "Amendment {$a->reference} asked for: ".AmendmentTypes::label($type).'.', $by);

            return $a;
        });

        $this->autoAssign($a);
        $this->notifier->toCustomer('amendment_received', $a);
        $this->route($a, null);

        return $a->fresh();
    }

    /**
     * A traveller cancellation asked for on My Trips (the 30 Dec screen) gets
     * an amendment too, so the desk sees and chases it like any other.
     */
    public function fromTravellerCancellation(PassengerCancellation $c, User $by): ?Amendment
    {
        if (Amendment::query()->where('passenger_cancellation_id', $c->id)->exists()) {
            return null;
        }
        $booking = Booking::withoutTenantScope()->findOrFail($c->booking_id);
        $a = Amendment::query()->create([
            'tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'reference' => 'TMP-'.bin2hex(random_bytes(8)),
            'type' => AmendmentTypes::CANCELLATION, 'status' => Amendment::STATUS_REQUESTED, 'source' => Amendment::SOURCE_TRAVELLER_CANCELLATION,
            'passenger_ids' => array_values((array) $c->passenger_ids), 'reason' => $c->reason, 'requested_by_user_id' => $by->id,
            'supplier_code' => $booking->supplier_code, 'currency' => $booking->currency ?: 'INR', 'passenger_cancellation_id' => $c->id,
        ]);
        $a->reference = 'AMD'.now()->format('ymd').str_pad((string) $a->id, 5, '0', STR_PAD_LEFT);
        $a->save();
        $this->note($a, null, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Cancellation of some travellers asked for on My Trips. Estimated refund '.$a->currency.' '.$c->estimate_amount.'.');
        DB::afterCommit(function () use ($a) {
            try {
                $this->autoAssign($a);
                $this->route($a, null);
            } catch (\Throwable $e) {
                Log::warning("Amendment {$a->reference}: routing after a traveller cancellation failed: ".$e->getMessage());
            }
        });

        return $a;
    }

    /** Keeps the amendment in step when staff decide on the Traveller cancellations page. */
    public function syncTravellerCancellation(PassengerCancellation $c, User $by): void
    {
        $a = Amendment::query()->where('passenger_cancellation_id', $c->id)->first();
        if (self::$settling || ! $a || ! $a->isOpen()) {
            return;
        }
        if ($c->status === PassengerCancellation::STATUS_CONFIRMED) {
            $a->update(['status' => Amendment::STATUS_COMPLETED, 'customer_refund' => $c->confirmed_amount, 'refund_transaction_id' => $c->refund_transaction_id,
                'completed_at' => now(), 'completed_by_user_id' => $by->id]);
            $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, "Done on the Traveller cancellations page. Refund {$a->currency} {$c->confirmed_amount}.");
        } elseif ($c->status === PassengerCancellation::STATUS_REJECTED) {
            $a->update(['status' => Amendment::STATUS_REJECTED, 'closed_reason' => $c->decision_note]);
            $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Not done: '.$c->decision_note);
        }
    }

    // ------------------------------------------------------------- the desk

    public function assign(Amendment $a, ?User $to, User $by): Amendment
    {
        abort_if($to && ! self::isDeskStaff($to), 422, 'Choose a staff member who works on bookings.');
        $a->update(['assigned_to_user_id' => $to?->id, 'assigned_at' => $to ? now() : null]);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_INTERNAL, $to ? "Assigned to {$to->name}." : 'Unassigned.');
        if ($to && $to->id !== $by->id) {
            $this->notifier->toStaff($a, "{$by->name} assigned amendment {$a->reference} to you.");
        }

        return $a->fresh();
    }

    /** Send (or resend) to the supplier: api, email or manual. Null channel picks the best one. */
    public function sendToSupplier(Amendment $a, ?User $by, ?string $channel = null, ?string $message = null): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY], true), 409, 'This amendment is past the supplier quote step.');
        $this->route($a, $by, $channel, $message, true);

        return $a->fresh();
    }

    /**
     * The supplier's answer, typed in by staff (email / phone) or read from
     * the API. Works out our fee, GST and what the customer pays or gets back.
     *
     * @param  array{supplier_charges?: mixed, supplier_refund?: mixed, customer_pays?: mixed, customer_refund?: mixed, our_fee?: mixed, note?: ?string, supplier_ref?: ?string, send?: bool}  $data
     */
    public function recordQuote(Amendment $a, ?User $by, array $data): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY, Amendment::STATUS_AWAITING_CUSTOMER], true), 409, 'The quote can no longer be changed.');
        $booking = Booking::withoutTenantScope()->findOrFail($a->booking_id);
        $num = fn ($k) => isset($data[$k]) && $data[$k] !== '' && $data[$k] !== null ? BigDecimal::of((string) $data[$k])->toScale(2, RoundingMode::HALF_UP) : null;
        $charges = $num('supplier_charges') ?? BigDecimal::zero()->toScale(2);
        $supplierRefund = $num('supplier_refund');
        abort_if($charges->isNegative() || ($supplierRefund && $supplierRefund->isNegative()), 422, 'Amounts cannot be negative.');

        $fee = $num('our_fee') ?? BigDecimal::of($this->settings->feeFor($booking, $a->type))->toScale(2);
        abort_if($fee->isNegative(), 422, 'Our fee cannot be negative.');
        $gst = BigDecimal::of($this->settings->gstOn((string) $fee))->toScale(2);
        $kind = AmendmentTypes::get($a->type)['money'];
        $refundSide = $kind === 'refund' || ($kind === 'either' && $supplierRefund && $supplierRefund->isGreaterThan(0));

        if ($refundSide) {
            $cap = $this->money->refundCap($a);
            // No refund figure from the supplier: what was paid for this part, less the charges.
            $base = $supplierRefund ?? $cap->minus($charges);
            $refund = $num('customer_refund') ?? BigDecimal::min($cap, BigDecimal::max(BigDecimal::zero(), $base->minus($fee)->minus($gst)));
            abort_if($refund->isGreaterThan($cap), 422, "The refund can be at most {$booking->currency} {$cap}.");
            $pays = $num('customer_pays') ?? BigDecimal::zero();
        } else {
            $refund = $num('customer_refund') ?? BigDecimal::zero();
            $pays = $num('customer_pays') ?? ($kind === 'none' ? BigDecimal::zero() : $charges->plus($fee)->plus($gst));
        }

        $a->fill([
            'supplier_charges' => (string) $charges, 'supplier_refund' => $supplierRefund ? (string) $supplierRefund : null,
            'our_fee' => (string) $fee, 'our_fee_gst' => (string) $gst,
            'customer_pays' => (string) $pays->toScale(2), 'customer_refund' => (string) $refund->toScale(2),
            'quote_note' => isset($data['note']) ? mb_substr((string) $data['note'], 0, 1000) : $a->quote_note,
            'supplier_replied_at' => $a->supplier_replied_at ?? now(),
            'status' => $a->status === Amendment::STATUS_AWAITING_CUSTOMER ? $a->status : Amendment::STATUS_QUOTE_READY,
        ]);
        if (! empty($data['supplier_ref'])) {
            $a->supplier_ref = mb_substr((string) $data['supplier_ref'], 0, 100);
        }
        $a->save();
        $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, sprintf('Supplier: charges %s %s%s. Customer %s %s.',
            $a->currency, $charges, $supplierRefund ? ", refund {$a->currency} {$supplierRefund}" : '', $refundSide ? 'gets back' : 'pays', $a->currency.' '.($refundSide ? $refund->toScale(2) : $pays->toScale(2))));

        $send = $data['send'] ?? ($by === null ? (bool) $this->settings->get('auto_quote_customer', true) : false);
        if ($send) {
            return $this->sendQuote($a, $by);
        }
        $this->notifier->toStaff($a, "The supplier replied on amendment {$a->reference}. Check the figures and send the quote to the customer.");

        return $a->fresh();
    }

    public function sendQuote(Amendment $a, ?User $by): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_QUOTE_READY, Amendment::STATUS_AWAITING_CUSTOMER], true), 409, 'Record the supplier\'s answer first.');
        $hours = max(1, (int) $this->settings->get('quote_valid_hours', 24));
        $a->update(['status' => Amendment::STATUS_AWAITING_CUSTOMER, 'quote_sent_at' => now(), 'quote_expires_at' => now()->addHours($hours)]);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Quote sent: '.str_replace("\n", '; ', $this->notifier->quoteLines($a)).'.');
        $this->notifier->toCustomer('amendment_quote', $a);

        return $a->fresh();
    }

    /** The person who asked (or staff for them) says yes or no to the quote. */
    public function decide(Amendment $a, User $by, bool $accept, ?string $note = null): Amendment
    {
        $a = DB::transaction(function () use ($a, $by, $accept, $note) {
            $a = Amendment::query()->lockForUpdate()->findOrFail($a->id);
            abort_unless($a->status === Amendment::STATUS_AWAITING_CUSTOMER, 409, 'There is no quote waiting for an answer on this amendment.');
            abort_if($accept && $a->quote_expires_at && $a->quote_expires_at->isPast() && ! $by->isPlatformStaff(), 422, 'This quote has expired, because airline charges change. We have asked the supplier for a fresh one.');
            $a->update(['customer_decision' => $accept ? 'accepted' : 'declined', 'customer_decided_at' => now(), 'customer_decided_by_user_id' => $by->id,
                'status' => $accept ? Amendment::STATUS_ACCEPTED : Amendment::STATUS_DECLINED, 'closed_reason' => $accept ? null : ($note ?: 'Declined by the customer.')]);
            $this->note($a, $by, AmendmentNote::KIND_CUSTOMER, AmendmentNote::VISIBLE_CUSTOMER, ($accept ? 'Quote accepted' : 'Quote declined').($note ? ": {$note}" : '.'));

            return $a;
        });

        if (! $accept) {
            if ($a->passenger_cancellation_id) {
                $this->closeTravellerCancellation($a, $by, 'Declined by the customer.');
            }
            $this->notifier->toStaff($a, "The customer declined the quote on amendment {$a->reference}.");

            return $a->fresh();
        }

        $this->goAhead($a, $by);

        return $a->fresh();
    }

    /** Staff mark the supplier as having made the change (email / manual suppliers). */
    public function markProcessing(Amendment $a, User $by, ?string $supplierRef = null): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_ACCEPTED, Amendment::STATUS_PROCESSING], true), 409, 'Only an accepted amendment can move on.');
        $a->update(['status' => Amendment::STATUS_PROCESSING, 'supplier_ref' => $supplierRef ? mb_substr($supplierRef, 0, 100) : $a->supplier_ref]);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'The supplier is making the change.');

        return $a->fresh();
    }

    /**
     * Finish: settle the money and change the booking. The caller has
     * already put it through money approvals where needed.
     */
    public function complete(Amendment $a, User $by, array $opts = []): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_ACCEPTED, Amendment::STATUS_PROCESSING, Amendment::STATUS_QUOTE_READY, Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER], true),
            409, 'This amendment cannot be completed now ('.(Amendment::STATUS_LABELS[$a->status] ?? $a->status).').');
        abort_if(in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY], true)
            && (BigDecimal::of((string) ($a->customer_pays ?? 0))->isGreaterThan(0)) && empty($opts['customer_agreed']),
            422, 'The customer has not accepted these charges yet. Send them the quote, or confirm that they agreed by phone or email.');

        $a = DB::transaction(function () use ($a, $by, $opts) {
            $a = Amendment::query()->lockForUpdate()->findOrFail($a->id);
            abort_unless($a->isOpen(), 409, 'This amendment is already closed.');
            $done = $this->money->settle($a, $by, $opts);
            $a->fill(array_filter($done, fn ($v) => $v !== null));
            $a->fill(['status' => Amendment::STATUS_COMPLETED, 'completed_at' => now(), 'completed_by_user_id' => $by->id]);
            if (! empty($opts['customer_agreed']) && ! $a->customer_decision) {
                $a->fill(['customer_decision' => 'accepted', 'customer_decided_at' => now(), 'customer_decided_by_user_id' => $by->id]);
            }
            $a->save();
            $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Done.'.(! empty($opts['note']) ? ' '.mb_substr((string) $opts['note'], 0, 500) : ''));

            return $a;
        });
        $this->notifier->toCustomer('amendment_completed', $a);

        return $a->fresh();
    }

    public function reject(Amendment $a, User $by, string $reason): Amendment
    {
        abort_unless($a->isOpen(), 409, 'This amendment is already closed.');
        abort_if($a->status === Amendment::STATUS_PROCESSING && $a->supplier_channel === Amendment::CHANNEL_API, 409, 'The supplier is already making this change through their system. Wait for it to finish.');
        $a->update(['status' => Amendment::STATUS_REJECTED, 'closed_reason' => mb_substr($reason, 0, 500)]);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, "Not possible: {$reason}");
        $this->closeTravellerCancellation($a, $by, $reason);
        $this->notifier->toCustomer('amendment_rejected', $a, ['reason' => $reason]);

        return $a->fresh();
    }

    public function withdraw(Amendment $a, User $by): Amendment
    {
        abort_unless(in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY, Amendment::STATUS_AWAITING_CUSTOMER], true),
            409, 'This can no longer be withdrawn, because the supplier is already making the change.');
        $a->update(['status' => Amendment::STATUS_WITHDRAWN, 'closed_reason' => 'Withdrawn by '.$by->name.'.']);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Withdrawn.');
        $this->closeTravellerCancellation($a, $by, 'Withdrawn by the person who asked.');
        if ($a->supplier_sent_at && $a->supplier_channel === Amendment::CHANNEL_EMAIL) {
            $this->notifier->toSupplier('amendment_supplier_request', $a, 'Please ignore our earlier request: the customer has withdrawn it.');
        }

        return $a->fresh();
    }

    public function addNote(Amendment $a, User $by, string $body, bool $toCustomer): AmendmentNote
    {
        $n = $this->note($a, $by, $by->isPlatformStaff() ? AmendmentNote::KIND_NOTE : AmendmentNote::KIND_CUSTOMER,
            $toCustomer || ! $by->isPlatformStaff() ? AmendmentNote::VISIBLE_CUSTOMER : AmendmentNote::VISIBLE_INTERNAL, $body);
        if (! $by->isPlatformStaff()) {
            $this->notifier->toStaff($a, "New message on amendment {$a->reference}: ".mb_substr($body, 0, 200));
        }

        return $n;
    }

    // ---------------------------------------------------------- follow-ups

    /**
     * Every 15 minutes: poll API suppliers, chase email suppliers every
     * N hours, escalate after M hours, remind about expiring quotes, assign
     * anything unassigned. Returns counts for the log.
     */
    public function followUps(): array
    {
        $out = ['polled' => 0, 'chased' => 0, 'escalated' => 0, 'expired' => 0, 'assigned' => 0];
        $chaseHours = max(1, (int) $this->settings->get('chase_every_hours', 2));
        $escalateHours = max(1, (int) $this->settings->get('escalate_after_hours', 6));

        Amendment::query()->whereIn('status', Amendment::OPEN)->orderBy('id')->chunkById(100, function ($rows) use (&$out, $chaseHours, $escalateHours) {
            foreach ($rows as $a) {
                try {
                    if (! $a->assigned_to_user_id && $this->autoAssign($a)) {
                        $out['assigned']++;
                    }
                    if ($a->supplier_channel === Amendment::CHANNEL_API && $a->status === Amendment::STATUS_PROCESSING && $a->supplier_ref) {
                        $this->poll($a) && $out['polled']++;
                    }
                    if ($a->supplier_channel === Amendment::CHANNEL_EMAIL && in_array($a->status, [Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_PROCESSING], true)
                        && ($a->supplier_chased_at ?? $a->supplier_sent_at)?->lte(now()->subHours($chaseHours))) {
                        $this->chase($a) && $out['chased']++;
                    }
                    if (! $a->escalated_at && $a->created_at->lte(now()->subHours($escalateHours))
                        && in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY, Amendment::STATUS_ACCEPTED, Amendment::STATUS_PROCESSING], true)) {
                        $a->update(['escalated_at' => now()]);
                        $this->notifier->toStaff($a, "Amendment {$a->reference} has been open for over {$escalateHours} hours (".(Amendment::STATUS_LABELS[$a->status] ?? $a->status).'). Please take it up.', true);
                        $this->note($a, null, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_INTERNAL, "Escalated after {$escalateHours} hours.");
                        $out['escalated']++;
                    }
                    if ($a->status === Amendment::STATUS_AWAITING_CUSTOMER && $a->quote_expires_at?->isPast() && empty($a->details['quote_expired_noted'])) {
                        $a->update(['details' => array_merge((array) $a->details, ['quote_expired_noted' => true])]);
                        $this->notifier->toStaff($a, "The customer has not answered the quote on {$a->reference} and it has expired. Ask the supplier for fresh charges or call the customer.");
                        $out['expired']++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("Amendment follow-up {$a->reference} failed: ".$e->getMessage());
                }
            }
        });

        return $out;
    }

    // -------------------------------------------------------------- helpers

    public static function isDeskStaff(User $u): bool
    {
        return $u->isPlatformStaff() && $u->status === User::STATUS_ACTIVE && ($u->isSuperAdmin() || $u->hasAnyPermission(['booking.manage', 'booking.refund']));
    }

    /** Pick the desk staff member with the fewest open amendments. */
    public function autoAssign(Amendment $a): bool
    {
        if ($a->assigned_to_user_id || ! $this->settings->get('auto_assign', true)) {
            return false;
        }
        $staff = User::query()->whereIn('role', [User::ROLE_STAFF])->where('status', User::STATUS_ACTIVE)->get()->filter(fn ($u) => self::isDeskStaff($u));
        if ($staff->isEmpty()) {
            return false;
        }
        $load = Amendment::query()->whereIn('status', Amendment::OPEN)->whereIn('assigned_to_user_id', $staff->pluck('id'))
            ->selectRaw('assigned_to_user_id, count(*) as n')->groupBy('assigned_to_user_id')->pluck('n', 'assigned_to_user_id');
        $pick = $staff->sortBy(fn ($u) => [(int) ($load[$u->id] ?? 0), $u->id])->first();
        $a->update(['assigned_to_user_id' => $pick->id, 'assigned_at' => now()]);
        $this->note($a, null, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_INTERNAL, "Assigned to {$pick->name}.");
        $this->notifier->toStaff($a, "New amendment {$a->reference} (".AmendmentTypes::label($a->type).') is assigned to you.');

        return true;
    }

    /**
     * Send to the supplier. API first (asks for charges only; nothing is
     * changed until the customer accepts), then email, then by hand.
     */
    protected function route(Amendment $a, ?User $by, ?string $channel = null, ?string $message = null, bool $explicit = false): void
    {
        $apiType = $this->supplier->apiTypeFor($a);
        $email = $this->settings->supplierEmail($a->supplier_code);
        $channel ??= ($apiType && ($explicit || $this->settings->get('auto_send_api', true))) ? Amendment::CHANNEL_API : ($email ? Amendment::CHANNEL_EMAIL : Amendment::CHANNEL_MANUAL);

        if ($channel === Amendment::CHANNEL_API) {
            abort_unless($apiType, 422, 'This supplier cannot take this change through its system. Send it by email or handle it by hand.');
            try {
                $q = $this->supplier->charges($a, $apiType);
                $a->update(['supplier_channel' => Amendment::CHANNEL_API, 'supplier_sent_at' => now(), 'status' => Amendment::STATUS_WITH_SUPPLIER]);
                $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, 'Charges asked for through the supplier\'s system.');
                $this->recordQuote($a->fresh(), $by, ['supplier_charges' => $q['charges'] ?? 0, 'supplier_refund' => $q['refund'] ?? null,
                    'note' => 'Charges from the supplier\'s system.', 'send' => $by ? false : (bool) $this->settings->get('auto_quote_customer', true)]);

                return;
            } catch (\Throwable $e) {
                $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, 'The supplier\'s system did not give charges: '.mb_substr($e->getMessage(), 0, 300));
                if ($explicit) {
                    throw new HttpException(422, 'The supplier\'s system did not give charges: '.mb_substr($e->getMessage(), 0, 200));
                }
                $channel = $email ? Amendment::CHANNEL_EMAIL : Amendment::CHANNEL_MANUAL;
            }
        }

        if ($channel === Amendment::CHANNEL_EMAIL) {
            abort_unless($email || ! $explicit, 422, 'No amendment email is set for this supplier. Add it in Amendment desk settings.');
            if ($email && $this->notifier->toSupplier('amendment_supplier_request', $a, $message)) {
                $a->update(['supplier_channel' => Amendment::CHANNEL_EMAIL, 'supplier_sent_at' => now(), 'supplier_chased_at' => null, 'status' => Amendment::STATUS_WITH_SUPPLIER]);
                $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, "Emailed to the supplier ({$email}).");

                return;
            }
            $channel = Amendment::CHANNEL_MANUAL;
        }

        $a->update(['supplier_channel' => Amendment::CHANNEL_MANUAL, 'supplier_sent_at' => $a->supplier_sent_at ?? now(), 'status' => Amendment::STATUS_WITH_SUPPLIER]);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_INTERNAL, 'To be raised with the supplier by hand (portal or phone), then record their answer here.');
        if (! $by) {
            $this->notifier->toStaff($a, "Amendment {$a->reference} needs raising with the supplier by hand: ".AmendmentTypes::label($a->type).'.');
        }
    }

    /** After the customer's yes: submit through the API, or tell the supplier and staff. */
    protected function goAhead(Amendment $a, User $by): void
    {
        $apiType = $a->supplier_channel === Amendment::CHANNEL_API ? $this->supplier->apiTypeFor($a) : null;
        if ($apiType) {
            try {
                $r = $this->supplier->submit($a, $apiType);
                $a->update(['status' => Amendment::STATUS_PROCESSING, 'supplier_ref' => $r['amendment_id'] ?? $a->supplier_ref]);
                $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_CUSTOMER, 'Sent to the supplier to make the change.');
                $this->notifier->toStaff($a, "Customer accepted {$a->reference}; it is with the supplier's system (ref {$a->supplier_ref}).");

                return;
            } catch (\Throwable $e) {
                $this->note($a, $by, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, 'The supplier\'s system did not take the change: '.mb_substr($e->getMessage(), 0, 300).' Please raise it by hand.');
                $this->notifier->toStaff($a, "Customer accepted {$a->reference}, but the supplier's system refused it. Please raise it by hand.");

                return;
            }
        }
        if ($a->supplier_channel === Amendment::CHANNEL_EMAIL) {
            $this->notifier->toSupplier('amendment_supplier_request', $a, 'The customer has accepted your charges. Please go ahead and confirm when done.');
            $a->update(['status' => Amendment::STATUS_PROCESSING, 'supplier_chased_at' => null, 'supplier_sent_at' => now()]);
        }
        $this->notifier->toStaff($a, "Customer accepted the quote on {$a->reference}. Finish it with the supplier, then complete it here.");
    }

    /** One look at the supplier's system. True when something changed. */
    public function poll(Amendment $a): bool
    {
        $d = $this->supplier->details($a);
        if (! $d) {
            return false;
        }
        $meta = (array) $a->details;
        if (($meta['supplier_status'] ?? null) === $d['status']) {
            return false;
        }
        $a->update(['details' => array_merge($meta, ['supplier_status' => $d['status']])]);
        if ($d['status'] === 'success') {
            if ($d['refund'] !== null && $a->supplier_refund !== null && BigDecimal::of((string) $d['refund'])->compareTo(BigDecimal::of((string) $a->supplier_refund)) !== 0) {
                $this->note($a, null, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, "The supplier's final refund is {$a->currency} {$d['refund']} (quoted {$a->supplier_refund}). Check the customer refund before completing.");
            }
            $this->note($a, null, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, 'The supplier has made the change.');
            $this->notifier->toStaff($a, "The supplier has finished {$a->reference}. Complete it to settle the money.");
        } elseif ($d['status'] === 'rejected') {
            $this->note($a, null, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, 'The supplier rejected the change in their system.');
            $this->notifier->toStaff($a, "The supplier rejected {$a->reference}. Contact them or close it as not possible.");
        }

        return true;
    }

    protected function chase(Amendment $a): bool
    {
        $ok = $this->notifier->toSupplier('amendment_supplier_reminder', $a);
        $a->update(['supplier_chased_at' => now(), 'supplier_chase_count' => (int) $a->supplier_chase_count + 1]);
        $this->note($a, null, AmendmentNote::KIND_SUPPLIER, AmendmentNote::VISIBLE_INTERNAL, $ok ? 'Reminder emailed to the supplier.' : 'Reminder could not be emailed (no supplier email).');

        return $ok;
    }

    protected function releaseHold(Booking $booking, User $by, string $source, ?string $reason): Amendment
    {
        $self = (bool) $this->settings->get('holds_self_release', true) || $by->isPlatformStaff();
        $a = Amendment::query()->create([
            'tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'reference' => 'TMP-'.bin2hex(random_bytes(8)),
            'type' => AmendmentTypes::RELEASE_HOLD, 'status' => Amendment::STATUS_REQUESTED, 'source' => $source, 'reason' => $reason,
            'requested_by_user_id' => $by->id, 'supplier_code' => $booking->supplier_code, 'currency' => $booking->currency ?: 'INR',
        ]);
        $a->reference = 'AMD'.now()->format('ymd').str_pad((string) $a->id, 5, '0', STR_PAD_LEFT);
        $a->save();
        if (! $self) {
            $this->note($a, null, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Release of the hold asked for.');
            $this->autoAssign($a);
            $this->notifier->toStaff($a, "Please release the hold on booking {$booking->booking_code} ({$a->reference}).");

            return $a->fresh();
        }
        app(\App\Http\Controllers\Api\MyBookingCancellationController::class)->releaseWithSupplier($booking, $by);
        $this->statuses->transition($booking, Booking::STATUS_CANCELLED, $by, "Hold released ({$a->reference})".($reason ? ": {$reason}" : '.'));
        $a->update(['status' => Amendment::STATUS_COMPLETED, 'completed_at' => now(), 'completed_by_user_id' => $by->id, 'customer_pays' => '0.00', 'customer_refund' => '0.00']);
        $this->note($a, $by, AmendmentNote::KIND_SYSTEM, AmendmentNote::VISIBLE_CUSTOMER, 'Hold released. Nothing was charged.');

        return $a->fresh();
    }

    protected function closeTravellerCancellation(Amendment $a, User $by, string $reason): void
    {
        if (! $a->passenger_cancellation_id) {
            return;
        }
        $c = PassengerCancellation::query()->find($a->passenger_cancellation_id);
        if ($c && $c->status === PassengerCancellation::STATUS_REQUESTED) {
            $this->travellerCancellations->reject($c, $by, $reason);
        }
    }

    /** @return array{0: int[], 1: int[]} */
    protected function validScope(Booking $booking, string $type, array $passengerIds, array $segmentIds): array
    {
        $passengerIds = array_values(array_unique(array_map('intval', $passengerIds)));
        $segmentIds = array_values(array_unique(array_map('intval', $segmentIds)));
        if (! AmendmentTypes::get($type)['pick']) {
            return [[], []];
        }
        if ($passengerIds) {
            $ok = $booking->passengers()->whereNull('cancelled_at')->whereIn('id', $passengerIds)->count();
            abort_unless($ok === count($passengerIds), 422, 'Choose travellers on this booking who are still travelling.');
            $everyone = $booking->passengers()->whereNull('cancelled_at')->count();
            if ($ok === $everyone) {
                $passengerIds = [];
            }
        }
        if ($segmentIds) {
            $ok = $booking->segments()->whereIn('id', $segmentIds)->count();
            abort_unless($ok === count($segmentIds), 422, 'Choose flights or journeys on this booking.');
            if ($ok === $booking->segments()->count()) {
                $segmentIds = [];
            }
        }
        if ($type === AmendmentTypes::CANCELLATION && $passengerIds && ! $segmentIds && ! in_array($booking->module, [Booking::MODULE_FLIGHT, Booking::MODULE_BUS], true)) {
            throw new HttpException(422, 'Travellers can be cancelled one by one on flights and buses. For this booking, cancel the whole booking.');
        }

        return [$passengerIds, $segmentIds];
    }

    protected function cleanDetails(Booking $booking, string $type, array $d, array $passengerIds): array
    {
        $out = [];
        if ($type === AmendmentTypes::DATE_CHANGE) {
            abort_if(empty($d['new_date']), 422, 'Choose the new date.');
            $date = \Carbon\Carbon::parse((string) $d['new_date']);
            abort_if($date->isBefore(now()->startOfDay()), 422, 'The new date cannot be in the past.');
            $out['new_date'] = $date->toDateString();
            if (! empty($d['preferred_flight'])) {
                $out['preferred_flight'] = mb_substr((string) $d['preferred_flight'], 0, 120);
            }
        }
        if ($type === AmendmentTypes::NAME_CORRECTION) {
            $fixes = [];
            foreach ((array) ($d['corrected_names'] ?? []) as $fix) {
                $p = $booking->passengers()->find((int) ($fix['passenger_id'] ?? 0));
                $first = trim((string) ($fix['first_name'] ?? ''));
                if (! $p || $first === '') {
                    continue;
                }
                $fixes[] = ['passenger_id' => $p->id, 'from' => trim(($p->first_name ?: $p->name).' '.$p->last_name),
                    'first_name' => mb_substr($first, 0, 60), 'last_name' => mb_substr(trim((string) ($fix['last_name'] ?? '')), 0, 60)];
            }
            abort_unless($fixes, 422, 'Give the corrected name for at least one traveller.');
            $out['corrected_names'] = $fixes;
        }
        if (in_array($type, [AmendmentTypes::ADD_BAGGAGE, AmendmentTypes::ADD_MEAL, AmendmentTypes::ADD_SEAT, AmendmentTypes::SPECIAL_SERVICE], true)) {
            $what = mb_substr(trim((string) ($d['add_on'] ?? $d['detail'] ?? '')), 0, 300);
            abort_if($what === '', 422, 'Say what you would like added (for example 15 kg extra, a vegetarian meal or an aisle seat).');
            $out['add_on'] = $what;
        }
        if ($type === AmendmentTypes::ADD_INFANT) {
            $name = mb_substr(trim((string) ($d['infant']['name'] ?? '')), 0, 120);
            $dob = ! empty($d['infant']['dob']) ? \Carbon\Carbon::parse((string) $d['infant']['dob']) : null;
            abort_if($name === '' || ! $dob, 422, 'Give the infant\'s name and date of birth.');
            abort_if($dob->isFuture() || $dob->lte(($booking->travel_date_end ?? now())->copy()->subYears(2)), 422, 'An infant must be under 2 on the day of travel.');
            $out['infant'] = ['name' => $name, 'dob' => $dob->toDateString(), 'with_passenger_id' => (int) ($d['infant']['with_passenger_id'] ?? 0) ?: null];
        }
        if ($type === AmendmentTypes::FULL_REFUND) {
            $out['dgca'] = ! empty($d['dgca']);
        }

        return $out;
    }

    protected function whyNot(Booking $booking, string $type): string
    {
        if (! AmendmentTypes::exists($type)) {
            return 'Choose what you would like changed.';
        }
        if ($booking->status === Booking::STATUS_HELD) {
            return 'This booking is on hold. Pay for it first, or release the hold, to make this change.';
        }

        return 'This change is not available for this booking. Choose "Something else" and tell us what you need.';
    }

    protected function note(Amendment $a, ?User $by, string $kind, string $visibility, string $body): AmendmentNote
    {
        return AmendmentNote::query()->create(['amendment_id' => $a->id, 'user_id' => $by?->id, 'kind' => $kind, 'visibility' => $visibility, 'body' => mb_substr($body, 0, 4000)]);
    }
}
