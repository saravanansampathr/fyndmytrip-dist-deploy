<?php

namespace App\Http\Controllers\Api;

use App\Domains\Approvals\Services\MoneyApprovalService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Booking\Services\PassengerCancellationService;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use Illuminate\Http\Request;

/**
 * Cancel some of a booking's travellers (30 Dec 2026).
 *
 * Travellers and agents, on their own bookings (Manage trip):
 *   GET  /my-bookings/{booking}/travellers/cancel-quote?passenger_ids[]=..
 *   POST /my-bookings/{booking}/travellers/cancel  {passenger_ids[], reason?, refund_to?}
 * Staff with the booking.refund right, once the supplier has cancelled them:
 *   GET  /reports/traveller-cancellations?status=requested
 *   POST /reports/traveller-cancellations/{id}/confirm {refund_amount, note?}   (money approval applies)
 *   POST /reports/traveller-cancellations/{id}/reject  {reason}
 */
class PassengerCancellationController extends Controller
{
    /** Booking kinds where one traveller can be cancelled with the supplier. */
    public const MODULES = [Booking::MODULE_FLIGHT, Booking::MODULE_BUS];

    public function __construct(protected PassengerCancellationService $service) {}

    public function quote(Request $request, int $booking)
    {
        $data = $request->validate(['passenger_ids' => ['required', 'array', 'min:1'], 'passenger_ids.*' => ['integer']]);
        $model = $this->ownCancellable($request, $booking);

        return response()->json(['data' => $this->service->quote($model, $data['passenger_ids'])]);
    }

    public function cancel(Request $request, int $booking)
    {
        $data = $request->validate([
            'passenger_ids' => ['required', 'array', 'min:1'], 'passenger_ids.*' => ['integer'],
            'reason' => ['nullable', 'string', 'max:500'],
            'refund_to' => ['nullable', 'string', 'in:wallet,source'],
        ]);
        $user = $request->user();
        $model = $this->ownCancellable($request, $booking);
        $refundTo = $user->is_guest ? 'source' : ($data['refund_to'] ?? 'wallet');

        $c = $this->service->request($model, $user, $data['passenger_ids'], $data['reason'] ?? null, $refundTo);

        $estimate = ($model->currency === 'INR' || ! $model->currency ? '₹' : $model->currency.' ').number_format((float) $c->estimate_amount, 2);

        return response()->json([
            'message' => (float) $c->estimate_amount > 0
                ? "Cancellation asked for. The estimated refund is {$estimate}. Our team confirms it with the airline or supplier, usually within 2 working days, and we will email you."
                : 'Cancellation asked for. This fare has no refund on its own, but our team confirms with the airline or supplier whether any taxes come back, usually within 2 working days, and we will email you.',
            'data' => $this->view($c),
            'booking' => new BookingResource($model->fresh()->load(['passengers', 'segments'])),
        ], 201);
    }

    public function index(Request $request)
    {
        $this->staffOnly($request);
        $status = $request->query('status', PassengerCancellation::STATUS_REQUESTED);
        $rows = PassengerCancellation::query()->with(['booking:id,booking_code,booking_reference,module,currency,status,tenant_id,travel_date_start', 'requestedBy:id,name,email'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))->latest('id')->paginate(25);

        return response()->json(['data' => collect($rows->items())->map(fn ($c) => $this->view($c))->all(), 'meta' => ['total' => $rows->total(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function confirm(Request $request, int $id)
    {
        $user = $this->staffOnly($request);
        $data = $request->validate(['refund_amount' => ['required', 'numeric', 'min:0', 'max:100000000'], 'note' => ['nullable', 'string', 'max:500']]);
        $c = PassengerCancellation::query()->findOrFail($id);
        abort_unless($c->status === PassengerCancellation::STATUS_REQUESTED, 409, 'This cancellation has already been decided.');
        $booking = Booking::withoutTenantScope()->findOrFail($c->booking_id);
        $amount = (string) $data['refund_amount'];
        $max = $this->service->maxRefund($c);
        if (\Brick\Math\BigDecimal::of($amount)->isGreaterThan($max)) {
            return response()->json(['message' => "The refund can be at most {$booking->currency} {$max}: these travellers' share of what was paid, and no more than is left to refund.", 'errors' => ['refund_amount' => ['Too high.']]], 422);
        }

        if ((float) $amount > 0 && ($pending = app(MoneyApprovalService::class)->intercept($user, 'passenger_refund', 'passenger_cancellation', $c->id,
            $booking->tenant_id, $amount, 'Traveller refund '.$amount.' on booking '.($booking->booking_code ?? '#'.$booking->id), ['amount' => $amount, 'note' => $data['note'] ?? null], $data['note'] ?? null))) {
            return $pending;
        }

        try {
            $c = $this->service->confirm($c, $user, $amount, $data['note'] ?? null);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Confirmed. The refund has been made and the travellers are marked cancelled.', 'data' => $this->view($c->load('booking', 'requestedBy'))]);
    }

    public function reject(Request $request, int $id)
    {
        $user = $this->staffOnly($request);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $c = $this->service->reject(PassengerCancellation::query()->findOrFail($id), $user, $data['reason']);

        return response()->json(['message' => 'Closed without cancelling. The travellers stay on the booking.', 'data' => $this->view($c->load('booking', 'requestedBy'))]);
    }

    protected function view(PassengerCancellation $c): array
    {
        $names = \App\Domains\Booking\Models\BookingPassenger::query()->whereIn('id', (array) $c->passenger_ids)->get()
            ->map(fn ($p) => trim(($p->title ? $p->title.' ' : '').($p->first_name ?: $p->name).' '.$p->last_name))->values()->all();

        return [
            'id' => $c->id, 'booking_id' => $c->booking_id, 'booking_code' => $c->booking?->booking_code, 'booking_reference' => $c->booking?->booking_reference,
            'module' => $c->booking?->module, 'travel_date' => $c->booking?->travel_date_start?->toDateString(),
            'passenger_ids' => $c->passenger_ids, 'passengers' => $names, 'reason' => $c->reason,
            'estimate_amount' => (string) $c->estimate_amount,
            'max_refund' => $c->status === PassengerCancellation::STATUS_REQUESTED ? (string) $this->service->maxRefund($c) : null, 'confirmed_amount' => $c->confirmed_amount !== null ? (string) $c->confirmed_amount : null,
            'currency' => $c->booking?->currency ?? 'INR', 'refund_to' => $c->refund_to, 'status' => $c->status,
            'requested_by' => $c->requestedBy ? ['id' => $c->requestedBy->id, 'name' => $c->requestedBy->name] : null,
            'requested_at' => $c->created_at?->toIso8601String(), 'decided_at' => $c->decided_at?->toIso8601String(), 'decision_note' => $c->decision_note,
        ];
    }

    /** Whether My Trips should offer "Cancel some travellers" on this booking. */
    public static function canCancelTravellers(Booking $booking, $user): bool
    {
        return $user && (int) $booking->created_by_user_id === (int) $user->id
            && in_array($booking->module, self::MODULES, true)
            && in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true)
            && $booking->passengers->whereNull('cancelled_at')->count() > 1
            && MyBookingCancellationController::canCancel($booking, $user);
    }

    /** The travellers list My Trips shows, with who is cancelled or waiting. */
    public static function travellerRows(Booking $booking): array
    {
        return $booking->passengers->map(fn ($p) => [
            'id' => $p->id,
            'name' => trim(($p->title ? $p->title.' ' : '').($p->first_name ? $p->first_name.' '.$p->last_name : $p->name)),
            'type' => $p->passenger_type,
            'cancelled' => $p->cancelled_at !== null,
            'cancel_requested' => $p->cancellation_id !== null && $p->cancelled_at === null,
        ])->values()->all();
    }

    protected function ownCancellable(Request $request, int $id): Booking
    {
        $booking = Booking::withoutTenantScope()->findOrFail($id);
        $user = $request->user();
        abort_unless((int) $booking->created_by_user_id === (int) $user->id, 403, 'You can only cancel travellers on bookings you made.');
        abort_unless(in_array($booking->module, self::MODULES, true), 422, 'Travellers can be cancelled one by one on flight and bus bookings. For this booking, cancel the whole booking or raise a support ticket.');
        abort_unless(in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true) && MyBookingCancellationController::canCancel($booking, $user), 422,
            'This booking cannot be changed online now. Please raise a support ticket.');

        return $booking;
    }

    protected function staffOnly(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff() && $user->hasPermission('booking.refund'), 403, 'Traveller cancellations are confirmed by the FyndMyTrip team (booking.refund right).');

        return $user;
    }
}
