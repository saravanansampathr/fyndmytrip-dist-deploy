<?php

namespace App\Http\Controllers\Api\Bookings;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Settings\Services\SettingsService;
use App\Http\Controllers\Api\MyBookingsController;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Manage bookings (page /booking-finder, gaps-3): TripJack's "Manage carts" with
 * more filters than the bookings list, tabs per state, saved filters, a calendar
 * by travel date and downloads through the download centre.
 *
 *   GET /booking-finder?tab=on_hold&module=flight&travel_from=…&travel_to=…&booked_from=…&booked_to=…
 *                      &traveller=Meera&pnr=ABC123&airline=6E&search=…&exclude_status=cancelled,failed&page=2
 *   GET /booking-finder?view=calendar&month=2027-01        bookings per travel day
 *   GET /booking-finder/counts                             how many bookings each tab holds
 *   PUT /booking-finder/{booking}/travellers/{passenger}   ticket number, PAN, EMD numbers (booking.manage)
 *   PUT /booking-finder/{booking}/pcc                      the supplier office / PCC (booking.manage)
 *
 * Scope is the bookings list's: a customer sees its own bookings, a partner its
 * account and the accounts below it, FyndMyTrip staff everything (or ?tenant_id=).
 */
class BookingFinderController extends MyBookingsController
{
    public const TABS = ['all', 'on_hold', 'upcoming', 'unconfirmed', 'completed', 'cancelled', 'refunds', 'failed'];

    public function index(Request $request)
    {
        $user = $request->user();
        $f = $this->filters($request);
        $q = $this->scoped($request, $user);
        $this->apply($q, $f);

        if ($f['view'] === 'calendar') {
            return response()->json(['data' => $this->calendar($q, $f['month'])]);
        }

        $page = $q->with(['segments', 'passengers'])->orderByDesc('created_at')->paginate(min(100, max(10, (int) $request->query('per_page', 25))));
        $holdMinutes = (int) app(SettingsService::class)->value('platform', 'hold_expiry_minutes', 60);
        $page->getCollection()->transform(fn (Booking $b) => $this->row($b, $user, $holdMinutes));

        return response()->json($page->toArray() + ['tabs' => self::TABS]);
    }

    public function counts(Request $request)
    {
        $user = $request->user();
        $out = [];
        foreach (self::TABS as $tab) {
            $q = $this->scoped($request, $user);
            $this->apply($q, ['tab' => $tab] + $this->emptyFilters());
            $out[$tab] = $q->count();
        }

        return response()->json(['data' => $out]);
    }

    /** The rows for the download centre (same filters, no paging). */
    public function exportRows(Request $request): \Illuminate\Support\Collection
    {
        $user = $request->user();
        $q = $this->scoped($request, $user);
        $this->apply($q, $this->filters($request));

        return $q->with(['segments', 'passengers'])->orderByDesc('created_at')->limit(20000)->get()->map(function (Booking $b) {
            $t = $this->travelSummaryFor($b);

            return [
                'booking' => $b->booking_code ?: $b->booking_reference, 'service' => $b->module, 'status' => $b->status,
                'booked_on' => $b->created_at?->format('Y-m-d H:i'), 'travel_date' => $b->travel_date_start?->toDateString(),
                'details' => $this->summaryFor($b), 'lead_traveller' => $this->leadTravellerFor($b), 'travellers' => $b->passengers->count(),
                'pnr' => $b->supplier_booking_ref, 'supplier' => $b->supplier_code, 'amount' => (string) ($b->total_amount ?: $b->gross_amount),
                'currency' => $b->currency, 'contact_email' => $b->contact_email, 'trip' => $t['kind'] ?? null,
            ];
        });
    }

    public function updateTraveller(Request $request, int $booking, int $passenger)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('booking.manage'), 403, 'Missing required permission: booking.manage');
        $b = $this->inScope($request, $user, $booking);
        $p = BookingPassenger::query()->where('booking_id', $b->id)->findOrFail($passenger);
        $data = $request->validate([
            'ticket_number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\- ]+$/'],
            'pan' => ['nullable', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'emd_numbers' => ['nullable', 'array', 'max:10'],
            'emd_numbers.*.type' => ['required', 'in:seat,meal,baggage,other'],
            'emd_numbers.*.number' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9\- ]+$/'],
        ]);
        if (array_key_exists('pan', $data) && $data['pan'] !== null) {
            $data['pan'] = strtoupper($data['pan']);
        }
        $p->fill($data)->save();
        \App\Domains\Booking\Models\BookingEvent::log($b->id, \App\Domains\Booking\Models\BookingEvent::TYPE_MANUAL_NOTE,
            'Traveller details updated for '.trim($p->first_name.' '.$p->last_name).': '.implode(', ', array_keys($data)).'.', $user);

        return response()->json(['message' => 'Saved.', 'data' => $this->traveller($p->fresh(), true)]);
    }

    public function updatePcc(Request $request, int $booking)
    {
        $user = $request->user();
        abort_unless($user->isPlatformStaff() && $user->hasPermission('booking.manage'), 403, 'Only FyndMyTrip staff record the supplier office.');
        $b = $this->inScope($request, $user, $booking);
        $data = $request->validate(['supplier_pcc' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-]+$/']]);
        $b->forceFill(['supplier_pcc' => isset($data['supplier_pcc']) ? strtoupper($data['supplier_pcc']) : null])->save();

        return response()->json(['message' => 'Saved.', 'data' => ['supplier_pcc' => $b->supplier_pcc]]);
    }

    /* ---------------- helpers ---------------- */

    protected function scoped(Request $request, User $user): Builder
    {
        $q = Booking::withoutTenantScope()->where('status', '!=', Booking::STATUS_CART);
        if ($user->role === User::ROLE_CUSTOMER) {
            return $q->where('created_by_user_id', $user->id);
        }
        $ids = $this->resolveTenantIds($request, $user);

        return $q->when($ids !== null, fn ($x) => $x->whereIn('tenant_id', $ids))
            ->when(! $user->isPlatformStaff() && $user->bookings_scope === 'own', fn ($x) => $x->where('created_by_user_id', $user->id));
    }

    protected function inScope(Request $request, User $user, int $id): Booking
    {
        return $this->scoped($request, $user)->whereKey($id)->firstOrFail();
    }

    protected function emptyFilters(): array
    {
        return ['tab' => 'all', 'module' => [], 'travel_from' => null, 'travel_to' => null, 'booked_from' => null, 'booked_to' => null,
            'traveller' => null, 'pnr' => null, 'airline' => null, 'search' => null, 'exclude_status' => [], 'user_id' => null, 'view' => 'list', 'month' => null];
    }

    protected function filters(Request $request): array
    {
        $d = $request->validate([
            'tab' => ['nullable', 'in:'.implode(',', self::TABS)],
            'module' => ['nullable', 'string', 'max:200'],
            'travel_from' => ['nullable', 'date'], 'travel_to' => ['nullable', 'date'],
            'booked_from' => ['nullable', 'date'], 'booked_to' => ['nullable', 'date'],
            'traveller' => ['nullable', 'string', 'max:80'], 'pnr' => ['nullable', 'string', 'max:40'],
            'airline' => ['nullable', 'string', 'max:60'], 'search' => ['nullable', 'string', 'max:80'],
            'exclude_status' => ['nullable', 'string', 'max:200'], 'user_id' => ['nullable', 'integer'],
            'view' => ['nullable', 'in:list,calendar'], 'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);
        $list = fn ($v) => array_values(array_filter(array_map('trim', explode(',', (string) $v))));

        return ['tab' => $d['tab'] ?? 'all', 'module' => $list($d['module'] ?? ''), 'exclude_status' => $list($d['exclude_status'] ?? ''),
            'view' => $d['view'] ?? 'list', 'month' => $d['month'] ?? now()->format('Y-m')] + $d + $this->emptyFilters();
    }

    protected function apply(Builder $q, array $f): void
    {
        $today = now()->toDateString();
        match ($f['tab']) {
            'on_hold' => $q->where('status', Booking::STATUS_HELD),
            'upcoming' => $q->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])->whereDate('travel_date_start', '>=', $today),
            'unconfirmed' => $q->where('status', Booking::STATUS_CONFIRMED)->where('module', Booking::MODULE_FLIGHT),
            'completed' => $q->where('status', Booking::STATUS_TICKETED)->whereDate('travel_date_start', '<', $today),
            'cancelled' => $q->where('status', Booking::STATUS_CANCELLED),
            'refunds' => $q->whereIn('status', [Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED]),
            'failed' => $q->where('status', Booking::STATUS_FAILED),
            default => null,
        };
        $esc = fn ($v) => '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $v)).'%';
        $q->when($f['module'], fn ($x, $m) => $x->whereIn('module', $m))
            ->when($f['exclude_status'], fn ($x, $s) => $x->whereNotIn('status', $s))
            ->when($f['travel_from'], fn ($x, $d) => $x->whereDate('travel_date_start', '>=', $d))
            ->when($f['travel_to'], fn ($x, $d) => $x->whereDate('travel_date_start', '<=', $d))
            ->when($f['booked_from'], fn ($x, $d) => $x->where('created_at', '>=', Carbon::parse($d)->startOfDay()))
            ->when($f['booked_to'], fn ($x, $d) => $x->where('created_at', '<=', Carbon::parse($d)->endOfDay()))
            ->when($f['user_id'], fn ($x, $u) => $x->where('created_by_user_id', $u))
            ->when($f['traveller'], fn ($x, $t) => $x->whereHas('passengers', fn ($p) => $p->where(fn ($w) => $w->where('first_name', 'like', $esc($t))
                ->orWhere('last_name', 'like', $esc($t))->orWhere('name', 'like', $esc($t)))))
            ->when($f['pnr'], fn ($x, $p) => $x->where(fn ($w) => $w->where('supplier_booking_ref', 'like', $esc($p))
                ->orWhereHas('passengers', fn ($pp) => $pp->where('ticket_number', 'like', $esc($p)))))
            ->when($f['airline'], fn ($x, $a) => $x->whereHas('segments', fn ($s) => $s->where('carrier_or_provider', 'like', $esc($a))))
            ->when($f['search'], fn ($x, $s) => $x->where(fn ($w) => $w->where('booking_code', 'like', $esc($s))->orWhere('booking_reference', 'like', $esc($s))
                ->orWhere('contact_email', 'like', $esc($s))->orWhere('contact_phone', 'like', $esc($s))));
    }

    protected function calendar(Builder $q, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
        $rows = $q->whereBetween('travel_date_start', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->orderBy('travel_date_start')->limit(2000)->with(['segments', 'passengers'])->get();

        return $rows->groupBy(fn (Booking $b) => $b->travel_date_start?->toDateString())->map(fn ($day, $date) => [
            'date' => $date, 'count' => $day->count(),
            'bookings' => $day->take(30)->map(fn (Booking $b) => ['id' => $b->id, 'booking' => $b->booking_code ?: $b->booking_reference,
                'module' => $b->module, 'status' => $b->status, 'summary' => $this->summaryFor($b)])->values(),
        ])->values()->all();
    }

    protected function row(Booking $b, User $user, int $holdMinutes): array
    {
        return [
            'id' => $b->id, 'booking' => $b->booking_code ?: $b->booking_reference, 'module' => $b->module, 'status' => $b->status,
            'booked_at' => $b->created_at?->toIso8601String(), 'travel_date' => $b->travel_date_start?->toDateString(),
            'travel' => $this->travelSummaryFor($b), 'summary' => $this->summaryFor($b), 'lead_traveller' => $this->leadTravellerFor($b),
            'travellers' => $b->passengers->map(fn (BookingPassenger $p) => $this->traveller($p, $user->hasPermission('booking.manage')))->values(),
            'pnr' => $b->supplier_booking_ref, 'pcc' => $user->isPlatformStaff() ? $b->supplier_pcc : null,
            'amount' => (string) ($b->total_amount && (float) $b->total_amount > 0 ? $b->total_amount : $b->gross_amount), 'currency' => $b->currency,
            'hold_expires_at' => $b->status === Booking::STATUS_HELD && $holdMinutes > 0 ? $b->created_at?->copy()->addMinutes($holdMinutes)->toIso8601String() : null,
            'pay_path' => $b->status === Booking::STATUS_HELD && (int) $b->created_by_user_id === (int) $user->id ? (self::PAY_PATHS[$b->module] ?? null) : null,
            'invoice_url' => $this->invoiceUrlFor($b), 'pdf_url' => $this->pdfUrlFor($b),
        ];
    }

    protected function traveller(BookingPassenger $p, bool $full): array
    {
        $pan = $p->pan ? (string) $p->pan : null;

        return [
            'id' => $p->id, 'name' => trim($p->first_name ? $p->first_name.' '.$p->last_name : (string) $p->name), 'type' => $p->passenger_type,
            'ticket_number' => $p->ticket_number, 'emd_numbers' => $p->emd_numbers ?: [],
            // PAN shows in full only to logins that may change bookings; others see the last 4.
            'pan' => $pan ? ($full ? $pan : str_repeat('•', 6).substr($pan, -4)) : null,
            'cancelled' => (bool) $p->cancelled_at,
        ];
    }
}
