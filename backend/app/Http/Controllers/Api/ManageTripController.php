<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * My trips → Manage trip (the self-service page MakeMyTrip/Yatra travellers
 * expect after booking):
 *   GET  /my-bookings/{booking}/manage          trip, travellers, web check-in
 *        and flight status links per flight, refund tracker, change requests
 *   POST /my-bookings/{booking}/change-requests  date change / name
 *        correction / extra baggage / seat or meal / special assistance; lands
 *        in the support desk (SupportTicket) linked to the booking so staff use
 *        the existing reschedule/reissue tools to act on it.
 * Who may open it: the person who made the booking, platform staff, and the
 * agency/partner logins whose tenant tree holds the booking.
 */
class ManageTripController extends Controller
{
    /** Change types offered online, per module; each maps to a support ticket category. */
    public const CHANGE_TYPES = [
        'date_change' => ['label' => 'Change travel date', 'category' => SupportTicket::CATEGORY_DATE_CHANGE, 'modules' => '*'],
        'name_correction' => ['label' => 'Correct a traveller name', 'category' => SupportTicket::CATEGORY_NAME_CORRECTION, 'modules' => '*'],
        'add_baggage' => ['label' => 'Add extra baggage', 'category' => SupportTicket::CATEGORY_ADD_BAGGAGE, 'modules' => [Booking::MODULE_FLIGHT]],
        'seat_meal' => ['label' => 'Change seat or meal', 'category' => SupportTicket::CATEGORY_OTHER, 'modules' => [Booking::MODULE_FLIGHT, Booking::MODULE_BUS, Booking::MODULE_CRUISE]],
        'special_assistance' => ['label' => 'Wheelchair or special assistance', 'category' => SupportTicket::CATEGORY_OTHER, 'modules' => [Booking::MODULE_FLIGHT, Booking::MODULE_CRUISE, Booking::MODULE_HOLIDAY]],
        'room_request' => ['label' => 'Room request (early check-in, bed type)', 'category' => SupportTicket::CATEGORY_OTHER, 'modules' => [Booking::MODULE_HOTEL, Booking::MODULE_HOLIDAY]],
        'other' => ['label' => 'Something else', 'category' => SupportTicket::CATEGORY_OTHER, 'modules' => '*'],
    ];

    /** Statuses where the trip is live and changes make sense. */
    public const CHANGEABLE = [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED];

    public function __construct(protected TenantService $tenantService, protected SettingsService $settings)
    {
    }

    public function show(Request $request, int $booking)
    {
        $user = $request->user();
        $b = $this->accessibleBooking($user, $booking);
        $b->load(['passengers', 'segments', 'refundTransactions', 'amendments', 'statusHistory']);
        $lists = app(MyBookingsController::class);

        return response()->json(['data' => [
            'id' => $b->id,
            'module' => $b->module,
            'booking_code' => $b->booking_code,
            'booking_reference' => $b->booking_reference,
            'status' => $b->status,
            'summary' => $lists->summaryFor($b),
            'travel' => $lists->travelSummaryFor($b),
            'total_amount' => (string) $b->total_amount,
            'currency' => $b->currency,
            'contact_email' => $b->contact_email,
            'contact_phone' => $b->contact_phone,
            'pdf_url' => $lists->pdfUrlFor($b),
            'invoice_url' => $lists->invoiceUrlFor($b),
            'can_cancel' => MyBookingCancellationController::canCancel($b, $user),
            'can_cancel_travellers' => PassengerCancellationController::canCancelTravellers($b, $user),
            'travellers' => $b->passengers->map(fn ($p) => [
                'id' => $p->id,  // partners open the traveller's profile from here (Dec 28 2026)
                'name' => trim(($p->title ? $p->title.' ' : '').($p->first_name ? $p->first_name.' '.$p->last_name : $p->name)),
                'type' => $p->passenger_type,
                'seat' => $p->seat_number,
                'cancelled' => $p->cancelled_at !== null,
                'cancel_requested' => $p->cancellation_id !== null && $p->cancelled_at === null,
            ])->values(),
            'flights' => $b->module === Booking::MODULE_FLIGHT ? $this->flightTools($b) : [],
            'refunds' => $b->refundTransactions->sortByDesc('id')->map(fn ($r) => $this->refundTimeline($r))->values(),
            'changes' => $b->amendments->sortByDesc('id')->map(fn ($a) => [
                'type' => $a->type,
                'new_travel_date_start' => optional($a->new_travel_date_start)->toDateString(),
                'fee_amount' => (string) $a->fee_amount,
                'currency' => $a->currency,
                'notes' => $a->notes,
                'at' => $a->created_at,
            ])->values(),
            'history' => $b->statusHistory->sortBy('id')->map(fn ($h) => ['to' => $h->to_status, 'at' => $h->created_at, 'reason' => $h->reason])->values(),
            // What happened on this trip, as the traveller (or their agent) may see it:
            // no supplier, no internal notes, no supplier cost or margin.
            'activity' => collect(app(\App\Domains\BookingAccounts\Services\BookingActivityService::class)
                ->build($b, (int) $b->created_by_user_id === (int) $user->id && $user->role === User::ROLE_CUSTOMER
                    ? \App\Domains\BookingAccounts\Services\BookingActivityService::LEVEL_CUSTOMER
                    : \App\Domains\BookingAccounts\Services\BookingActivityService::LEVEL_PARTNER)['timeline'])
                ->map(fn ($t) => ['at' => $t['at'], 'kind' => $t['kind'], 'title' => $t['title'], 'detail' => $t['detail'], 'amount' => $t['amount'], 'tone' => $t['tone']])
                ->values(),
            'payments' => $this->payments($b, $user),
            // Staff and partners can open the booking's full activity page from here.
            'activity_url' => $user->role === User::ROLE_CUSTOMER ? null : '/booking-activity/'.$b->id,
            'requests' => $this->requests($b),
            'change_types' => $this->changeTypesFor($b),
            'change_blocked_reason' => $this->changeBlockedReason($b),
        ]]);
    }

    public function requestChange(Request $request, int $booking)
    {
        $user = $request->user();
        $b = $this->accessibleBooking($user, $booking);
        abort_if(($why = $this->changeBlockedReason($b)) !== null, 422, $why);
        $types = array_column($this->changeTypesFor($b), 'label', 'type');

        $d = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', array_keys($types))],
            'details' => ['required', 'string', 'min:5', 'max:2000'],
            'new_date' => ['nullable', 'required_if:type,date_change', 'date', 'after_or_equal:today'],
            'traveller' => ['nullable', 'string', 'max:191'],
            'corrected_name' => ['nullable', 'required_if:type,name_correction', 'string', 'max:191'],
        ]);

        $open = SupportTicket::query()->where('booking_id', $b->id)->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_PROGRESS])->count();
        abort_if($open >= 5, 422, 'This trip already has 5 open requests. Please wait for our team to reply.');

        $lines = array_filter([
            'Requested online from Manage trip.',
            ! empty($d['new_date']) ? 'New date wanted: '.Carbon::parse($d['new_date'])->format('d M Y') : null,
            ! empty($d['traveller']) ? 'Traveller: '.$d['traveller'] : null,
            ! empty($d['corrected_name']) ? 'Correct name: '.$d['corrected_name'] : null,
            '',
            $d['details'],
        ], fn ($l) => $l !== null);

        $ticket = SupportTicket::create([
            'tenant_id' => $b->tenant_id,
            'booking_id' => $b->id,
            'category' => self::CHANGE_TYPES[$d['type']]['category'],
            'subject' => $types[$d['type']].' · '.($b->booking_code ?? $b->booking_reference),
            'description' => implode("\n", $lines),
            'priority' => $this->isSoon($b) ? 'high' : 'normal',
            'status' => SupportTicket::STATUS_OPEN,
            'raised_by_user_id' => $user->id,
        ]);
        $amendment = $this->toAmendment($b, $user, $d, $ticket);

        return response()->json([
            'amendment' => $amendment ? \App\Domains\Amendments\Support\AmendmentView::customer($amendment) : null,
            'data' => $this->ticketRow($ticket),
            'message' => 'Request sent. Our team will reply with any fare difference or fee before changing anything.',
        ], 201);
    }

    /* ---------------------------------------------------------------- */

    /**
     * The same request on the amendment desk (31 Dec 2026), so it is sent to
     * the supplier and followed up there. The support ticket stays for the
     * conversation; if the desk can't take it, the ticket alone carries on.
     */
    protected function toAmendment(Booking $b, User $user, array $d, SupportTicket $ticket): ?\App\Domains\Amendments\Models\Amendment
    {
        $map = ['date_change' => 'date_change', 'add_baggage' => 'add_baggage',
            'special_assistance' => in_array($b->module, [Booking::MODULE_FLIGHT, Booking::MODULE_CRUISE], true) ? 'special_service' : 'other'];
        $type = $map[$d['type']] ?? 'other';
        $details = match ($type) {
            'date_change' => ['new_date' => $d['new_date'] ?? null],
            'add_baggage', 'special_service' => ['add_on' => mb_substr($d['details'], 0, 300)],
            default => [],
        };
        $reason = trim(implode(' ', array_filter([self::CHANGE_TYPES[$d['type']]['label'].':', $d['traveller'] ?? null ? 'Traveller '.$d['traveller'].'.' : null,
            ! empty($d['corrected_name']) ? 'Correct name '.$d['corrected_name'].'.' : null, $d['details']])));
        try {
            $a = app(\App\Domains\Amendments\Services\AmendmentService::class)->request($b, $user, ['type' => $type, 'details' => $details, 'reason' => $reason],
                \App\Domains\Amendments\Models\Amendment::SOURCE_CHANGE_REQUEST);
            $a->update(['support_ticket_id' => $ticket->id]);

            return $a;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info("Change request on booking {$b->id} stayed a support ticket only: ".$e->getMessage());

            return null;
        }
    }

    /** Every payment on the trip; the gateway's own charge (MDR) only for super admins and the accounts team. */
    protected function payments(Booking $b, User $user): array
    {
        $level = \App\Domains\BookingAccounts\Services\BookingActivityService::levelFor($user);

        return app(\App\Domains\BookingAccounts\Services\PaymentCharges::class)
            ->forBooking($b, $level === \App\Domains\BookingAccounts\Services\BookingActivityService::LEVEL_ACCOUNTS);
    }

    protected function accessibleBooking(User $user, int $id): Booking
    {
        $b = Booking::withoutTenantScope()->findOrFail($id);
        if ((int) $b->created_by_user_id === (int) $user->id || $user->isPlatformStaff()) {
            return $b;
        }
        abort_if($user->role === User::ROLE_CUSTOMER || ! $user->tenant_id, 403, 'You can only manage your own trips.');
        $ids = $this->tenantService->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id));
        abort_unless(in_array((int) $b->tenant_id, array_map('intval', $ids), true), 403, 'That booking is outside your account.');

        return $b;
    }

    protected function changeTypesFor(Booking $b): array
    {
        $out = [];
        foreach (self::CHANGE_TYPES as $type => $t) {
            if ($t['modules'] === '*' || in_array($b->module, $t['modules'], true)) {
                $out[] = ['type' => $type, 'label' => $t['label']];
            }
        }

        return $out;
    }

    protected function changeBlockedReason(Booking $b): ?string
    {
        if (empty($this->settings->get('trip_tools')['change_requests_enabled'])) {
            return 'Online change requests are switched off. Please contact support.';
        }
        if (! in_array($b->status, self::CHANGEABLE, true)) {
            return match ($b->status) {
                Booking::STATUS_HELD, Booking::STATUS_CART => 'Pay for this booking first; changes can be asked for once it is confirmed.',
                default => 'This booking can no longer be changed.',
            };
        }
        if ($b->travel_date_end && $b->travel_date_end->isBefore(now()->startOfDay())) {
            return 'This trip is over.';
        }

        return null;
    }

    protected function isSoon(Booking $b): bool
    {
        return $b->travel_date_start && $b->travel_date_start->lte(now()->addDays(2));
    }

    /** Web check-in + status links for each flight segment, with the check-in window. */
    protected function flightTools(Booking $b): array
    {
        $airlines = config('airlines', []);
        foreach (($this->settings->get('trip_tools')['airlines'] ?? []) as $code => $o) {
            $airlines[strtoupper($code)] = array_merge($airlines[strtoupper($code)] ?? ['names' => []], array_filter((array) $o, fn ($v) => $v !== null && $v !== ''));
        }
        $live = in_array($b->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true);

        return $b->segments->sortBy('sequence')->map(function (BookingSegment $s) use ($airlines, $live) {
            $raw = is_array($s->raw_supplier_payload) ? $s->raw_supplier_payload : (json_decode((string) $s->raw_supplier_payload, true) ?: []);
            $flightNo = $raw['flight_number'] ?? null;
            [$code, $airline] = $this->matchAirline($airlines, (string) $s->carrier_or_provider, $flightNo);
            $dep = $s->departure_at ? Carbon::parse($s->departure_at) : null;
            $opensH = (int) ($airline['checkin_opens_hours'] ?? 48);
            $opens = $dep?->copy()->subHours($opensH);
            $closes = $dep?->copy()->subMinutes(60);
            $state = ! $live || ! $dep ? 'unavailable' : (now()->lt($opens) ? 'not_open' : (now()->lt($closes) ? 'open' : 'closed'));
            $q = urlencode(trim(($flightNo ?: $s->carrier_or_provider).' flight status'));

            return [
                'sequence' => $s->sequence,
                'origin' => $s->origin,
                'destination' => $s->destination,
                'departure_at' => $dep?->toIso8601String(),
                'arrival_at' => $s->arrival_at ? Carbon::parse($s->arrival_at)->toIso8601String() : null,
                'airline' => $airline['name'] ?? $s->carrier_or_provider,
                'airline_code' => $code,
                'flight_number' => $flightNo,
                'checkin_url' => $airline['checkin_url'] ?? null,
                'status_url' => $airline['status_url'] ?? "https://www.google.com/search?q={$q}",
                'checkin_opens_at' => $opens?->toIso8601String(),
                'checkin_closes_at' => $closes?->toIso8601String(),
                'checkin_state' => $state,
            ];
        })->values()->all();
    }

    protected function matchAirline(array $airlines, string $carrier, ?string $flightNo): array
    {
        $c = strtoupper(trim($carrier));
        if (isset($airlines[$c])) {
            return [$c, $airlines[$c]];
        }
        if ($flightNo && preg_match('/^([A-Z0-9]{2})[\s-]?\d/i', $flightNo, $m) && isset($airlines[strtoupper($m[1])])) {
            return [strtoupper($m[1]), $airlines[strtoupper($m[1])]];
        }
        $lc = strtolower($carrier);
        $best = null;
        foreach ($airlines as $code => $a) {
            foreach ($a['names'] ?? [] as $n) {
                if ($n !== '' && str_contains($lc, strtolower($n)) && ($best === null || strlen($n) > $best[2])) {
                    $best = [$code, $a, strlen($n)];
                }
            }
        }

        return $best ? [$best[0], $best[1]] : [null, []];
    }

    /** Refund tracker: the steps a traveller sees, like a parcel tracker. */
    protected function refundTimeline(RefundTransaction $r): array
    {
        $eta = match ($r->method) {
            RefundTransaction::METHOD_WALLET => 'Instant, to your wallet',
            RefundTransaction::METHOD_GATEWAY => '5 to 7 working days, to the card, UPI or bank you paid with',
            RefundTransaction::METHOD_BANK_TRANSFER => '2 to 3 working days, to your bank account',
            default => null,
        };
        $done = $r->status === RefundTransaction::STATUS_COMPLETED;
        $failed = $r->status === RefundTransaction::STATUS_FAILED;
        $steps = [
            ['key' => 'requested', 'label' => 'Refund started', 'done' => true, 'at' => $r->created_at],
            ['key' => 'processing', 'label' => $r->method === RefundTransaction::METHOD_WALLET ? 'Added to wallet' : 'Sent to '.($r->method === RefundTransaction::METHOD_GATEWAY ? 'your payment provider' : 'your bank'), 'done' => $done || $failed || $r->method !== RefundTransaction::METHOD_WALLET, 'at' => $r->method === RefundTransaction::METHOD_WALLET ? $r->completed_at : $r->created_at],
            $failed
                ? ['key' => 'failed', 'label' => 'Refund failed: our team will contact you', 'done' => true, 'at' => $r->updated_at, 'error' => true]
                : ['key' => 'completed', 'label' => 'Money received', 'done' => $done, 'at' => $r->completed_at],
        ];

        return [
            'id' => $r->id,
            'amount' => (string) $r->requested_amount,
            'currency' => $r->currency,
            'method' => $r->method,
            'status' => $r->status,
            'reference' => $r->gateway_reference,
            'eta' => $eta,
            'failure_reason' => $failed ? $r->failure_reason : null,
            'steps' => $steps,
        ];
    }

    protected function requests(Booking $b): array
    {
        return SupportTicket::query()->where('booking_id', $b->id)->orderByDesc('id')->limit(20)->get()
            ->map(fn ($t) => $this->ticketRow($t))->all();
    }

    protected function ticketRow(SupportTicket $t): array
    {
        $last = $t->replies()->latest('id')->first();

        return [
            'id' => $t->id,
            'subject' => $t->subject,
            'category' => $t->category,
            'status' => $t->status,
            'priority' => $t->priority,
            'created_at' => $t->created_at,
            'last_reply' => $last ? ['message' => mb_strimwidth((string) $last->message, 0, 280, '…'), 'at' => $last->created_at] : null,
        ];
    }
}
