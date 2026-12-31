<?php

namespace App\Http\Controllers\Api;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Services\AmendmentService;
use App\Domains\Amendments\Services\AmendmentSettings;
use App\Domains\Amendments\Support\AmendmentView;
use App\Domains\Booking\Models\Booking;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Amendments for the person who booked: travellers (My Trips, Find my
 * booking) and partners / agents (portal), on their own bookings or their
 * account's bookings. Staff use AmendmentDeskController.
 *
 *   GET  /my-bookings/{booking}/amendments        what can be changed, and requests so far
 *   POST /my-bookings/{booking}/amendments        ask for a change
 *   GET  /amendments                              my requests (status=open|closed|all)
 *   GET  /amendments/{ref}                        one request with its messages
 *   POST /amendments/{ref}/decide {accept, note?} yes or no to the quote
 *   POST /amendments/{ref}/withdraw
 *   POST /amendments/{ref}/notes {body}
 */
class AmendmentController extends Controller
{
    public function __construct(protected AmendmentService $service, protected AmendmentSettings $settings, protected TenantService $tenants) {}

    public function forBooking(Request $request, int $booking)
    {
        $b = $this->accessibleBooking($request->user(), $booking);
        $rows = Amendment::query()->with('booking')->where('booking_id', $b->id)->latest('id')->get();

        return response()->json(['data' => [
            'enabled' => (bool) $this->settings->get('enabled', true),
            'options' => AmendmentView::options($b, false, (bool) $this->settings->get('holds_requests', true)),
            'requests' => $rows->map(fn ($a) => AmendmentView::customer($a))->all(),
        ]]);
    }

    public function store(Request $request, int $booking)
    {
        $data = $this->validated($request);
        $user = $request->user();
        $b = $this->accessibleBooking($user, $booking);
        $source = $user->is_guest ? Amendment::SOURCE_GUEST : ($user->role === User::ROLE_CUSTOMER ? Amendment::SOURCE_TRAVELLER : Amendment::SOURCE_PARTNER);
        $a = $this->service->request($b, $user, $data, $source);

        return response()->json([
            'message' => $a->status === Amendment::STATUS_COMPLETED ? 'Done. The hold is released and nothing was charged.'
                : ($a->status === Amendment::STATUS_AWAITING_CUSTOMER ? 'The airline\'s charges are ready. Check them below and accept or decline.'
                    : "Request {$a->reference} is with our team. We have sent it to the airline or supplier and will tell you their charges before anything changes."),
            'data' => AmendmentView::customer($a->load('booking'), true),
        ], 201);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $status = $request->query('status', 'all');
        $q = Amendment::query()->with('booking')->latest('id');
        $this->scopeToUser($q, $user);
        if ($status === 'open') {
            $q->whereIn('status', Amendment::OPEN);
        } elseif ($status === 'closed') {
            $q->whereIn('status', Amendment::CLOSED);
        } elseif ($status === 'waiting') {
            $q->where('status', Amendment::STATUS_AWAITING_CUSTOMER);
        }
        if ($ref = trim((string) $request->query('q', ''))) {
            $q->where(fn ($w) => $w->where('reference', 'like', "%{$ref}%")->orWhereHas('booking', fn ($bq) => $bq->withoutGlobalScopes()->where('booking_code', 'like', "%{$ref}%")));
        }
        $rows = $q->paginate(25);

        return response()->json(['data' => collect($rows->items())->map(fn ($a) => AmendmentView::customer($a))->all(),
            'meta' => ['total' => $rows->total(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function show(Request $request, string $ref)
    {
        return response()->json(['data' => AmendmentView::customer($this->own($request, $ref), true)]);
    }

    public function decide(Request $request, string $ref)
    {
        $data = $request->validate(['accept' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        $a = $this->service->decide($this->own($request, $ref), $request->user(), (bool) $data['accept'], $data['note'] ?? null);

        return response()->json(['message' => $data['accept'] ? 'Accepted. We are asking the airline or supplier to make the change and will confirm when it is done.' : 'Declined. Nothing has changed on your booking.',
            'data' => AmendmentView::customer($a->load('booking'), true)]);
    }

    public function withdraw(Request $request, string $ref)
    {
        $a = $this->service->withdraw($this->own($request, $ref), $request->user());

        return response()->json(['message' => 'Withdrawn. Nothing has changed on your booking.', 'data' => AmendmentView::customer($a->load('booking'), true)]);
    }

    public function note(Request $request, string $ref)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $a = $this->own($request, $ref);
        abort_unless($a->isOpen(), 422, 'This request is closed. Raise a new one if you need something else.');
        $this->service->addNote($a, $request->user(), $data['body'], true);

        return response()->json(['message' => 'Sent to our team.', 'data' => AmendmentView::customer($a->fresh()->load('booking'), true)]);
    }

    public static function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:40'],
            'passenger_ids' => ['nullable', 'array', 'max:20'], 'passenger_ids.*' => ['integer'],
            'segment_ids' => ['nullable', 'array', 'max:20'], 'segment_ids.*' => ['integer'],
            'details' => ['nullable', 'array'],
            'details.new_date' => ['nullable', 'date'], 'details.preferred_flight' => ['nullable', 'string', 'max:120'],
            'details.corrected_names' => ['nullable', 'array', 'max:20'],
            'details.corrected_names.*.passenger_id' => ['required_with:details.corrected_names', 'integer'],
            'details.corrected_names.*.first_name' => ['required_with:details.corrected_names', 'string', 'max:60'],
            'details.corrected_names.*.last_name' => ['nullable', 'string', 'max:60'],
            'details.add_on' => ['nullable', 'string', 'max:300'],
            'details.infant' => ['nullable', 'array'], 'details.infant.name' => ['nullable', 'string', 'max:120'], 'details.infant.dob' => ['nullable', 'date'],
            'details.infant.with_passenger_id' => ['nullable', 'integer'],
            'details.dgca' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function validated(Request $request): array
    {
        return $request->validate(self::rules());
    }

    /** The booker, or anyone in the booking's partner account tree. */
    protected function accessibleBooking(User $user, int $id): Booking
    {
        $b = Booking::withoutTenantScope()->findOrFail($id);
        if ((int) $b->created_by_user_id === (int) $user->id) {
            return $b;
        }
        abort_if($user->role === User::ROLE_CUSTOMER || $user->is_guest || ! $user->tenant_id || $user->isPlatformStaff(), 403, 'You can only change your own trips.');
        abort_unless(in_array((int) $b->tenant_id, $this->tenantIds($user), true), 403, 'That booking is outside your account.');

        return $b;
    }

    protected function own(Request $request, string $ref): Amendment
    {
        $a = Amendment::query()->with('booking')->where('reference', strtoupper($ref))->firstOrFail();
        $this->accessibleBooking($request->user(), $a->booking_id);

        return $a;
    }

    protected function scopeToUser($q, User $user): void
    {
        if ($user->role === User::ROLE_CUSTOMER || $user->is_guest || ! $user->tenant_id || $user->isPlatformStaff()) {
            $q->whereHas('booking', fn ($b) => $b->withoutGlobalScopes()->where('created_by_user_id', $user->id));

            return;
        }
        $ids = $this->tenantIds($user);
        $q->where(fn ($w) => $w->whereIn('tenant_id', $ids)->orWhereHas('booking', fn ($b) => $b->withoutGlobalScopes()->where('created_by_user_id', $user->id)));
    }

    /** @return int[] */
    protected function tenantIds(User $user): array
    {
        return array_map('intval', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id)));
    }
}
