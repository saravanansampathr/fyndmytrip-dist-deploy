<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Reviews\Models\Review;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Verified traveller reviews: only the person who booked can review, once per
 * booking, after the trip. Reviews go live after moderation (or straight away
 * when reviews.auto_approve is on). Public pages show approved reviews with a
 * rating summary; staff and partners moderate and reply.
 */
class ReviewController extends Controller
{
    private const REVIEWABLE = [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED];

    public function __construct(protected TenantService $tenants, protected SettingsService $settings) {}

    /* ----- traveller ----- */

    /** My reviews plus finished trips still waiting for one. */
    public function my(Request $request)
    {
        $u = $request->user();
        $reviewed = Review::query()->where('user_id', $u->id)->pluck('booking_id')->all();
        $toReview = Booking::withoutTenantScope()->where('created_by_user_id', $u->id)
            ->whereIn('status', self::REVIEWABLE)
            ->whereRaw('COALESCE(travel_date_end, travel_date_start) <= ?', [now()->toDateString()])
            ->where('travel_date_start', '>=', now()->subYear()->toDateString())
            ->whereNotIn('id', $reviewed ?: [0])
            ->with('segments')->orderByDesc('travel_date_start')->limit(20)->get()
            ->map(fn (Booking $b) => $this->bookingCard($b));
        $upcoming = Booking::withoutTenantScope()->where('created_by_user_id', $u->id)->whereIn('status', self::REVIEWABLE)
            ->whereRaw('COALESCE(travel_date_end, travel_date_start) > ?', [now()->toDateString()])->count();

        return response()->json([
            'to_review' => $toReview,
            'upcoming_trips' => $upcoming,
            'data' => Review::query()->where('user_id', $u->id)->latest()->get()->map(fn (Review $r) => $this->ownView($r)),
            'traveller_types' => Review::TRAVELLER_TYPES,
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($this->settings->value('reviews', 'enabled', true), 422, 'Reviews are switched off.');
        $u = $request->user();
        $request->validate(['booking_id' => ['required', 'integer']]);
        $b = Booking::withoutTenantScope()->with('segments')->find($request->integer('booking_id'));
        abort_unless($b && (int) $b->created_by_user_id === (int) $u->id, 404, 'Booking not found.');
        abort_unless(in_array($b->status, self::REVIEWABLE, true), 422, 'Only confirmed trips can be reviewed.');
        $end = $b->travel_date_end ?? $b->travel_date_start;
        abort_if($end && $end->isAfter(now()->endOfDay()), 422, 'You can review this trip after you travel.');
        abort_if(Review::query()->where('booking_id', $b->id)->exists(), 422, 'You have already reviewed this trip.');
        $d = $this->validated($request, $b->module);
        [$key, $name] = $this->subjectFor($b);
        $auto = (bool) $this->settings->value('reviews', 'auto_approve', false);
        $r = Review::query()->create($d + [
            'tenant_id' => $b->tenant_id, 'user_id' => $u->id, 'booking_id' => $b->id, 'module' => $b->module,
            'subject_key' => $key, 'subject_name' => $name, 'display_name' => Review::shortName($u->name),
            'travel_date' => $b->travel_date_start, 'status' => $auto ? 'approved' : 'pending', 'moderated_at' => $auto ? now() : null,
        ]);

        return response()->json(['data' => $this->ownView($r), 'message' => $auto ? 'Thank you! Your review is live.' : 'Thank you! Your review will appear once it is checked (usually within a day).'], 201);
    }

    /** Edit while waiting or after a rejection; it goes back for checking. */
    public function update(Request $request, int $id)
    {
        $r = Review::query()->where('user_id', $request->user()->id)->findOrFail($id);
        abort_if($r->status === 'approved', 422, 'This review is already live. Contact support to change it.');
        $r->fill($this->validated($request, $r->module) + ['status' => 'pending', 'moderation_note' => null])->save();

        return response()->json(['data' => $this->ownView($r), 'message' => 'Review updated.']);
    }

    /* ----- public ----- */

    public function publicIndex(Request $request)
    {
        $d = $request->validate([
            'subject' => ['required', 'string', 'max:160'],
            'sort' => ['nullable', 'in:newest,highest,lowest,helpful'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'per_page' => ['nullable', 'integer', 'in:5,10,25'],
        ]);
        $base = Review::query()->where('subject_key', $d['subject'])->where('status', 'approved');
        $all = (clone $base)->get(['rating', 'sub_ratings', 'traveller_type', 'module']);
        $count = $all->count();
        $aspects = [];
        foreach ($all as $r) {
            foreach ((array) $r->sub_ratings as $k => $v) {
                $aspects[$k][] = (int) $v;
            }
        }
        $list = $base->when($d['rating'] ?? null, fn ($q, $v) => $q->where('rating', $v));
        match ($d['sort'] ?? 'newest') {
            'highest' => $list->orderByDesc('rating')->latest(),
            'lowest' => $list->orderBy('rating')->latest(),
            'helpful' => $list->orderByDesc('helpful_count')->latest(),
            default => $list->latest(),
        };
        $page = $list->paginate($d['per_page'] ?? 5)->through(fn (Review $r) => $r->publicView());

        return response()->json($page->toArray() + ['summary' => [
            'count' => $count,
            'average' => $count ? round($all->avg('rating'), 1) : null,
            'label' => $count ? $this->label($all->avg('rating')) : null,
            'distribution' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [$s => $all->where('rating', $s)->count()]),
            'aspects' => collect($aspects)->map(fn ($v) => round(array_sum($v) / count($v), 1)),
            'recommend_pct' => $count ? (int) round(100 * $all->where('rating', '>=', 4)->count() / $count) : null,
        ]]);
    }

    public function helpful(int $id)
    {
        $r = Review::query()->where('status', 'approved')->findOrFail($id);
        $r->increment('helpful_count');

        return response()->json(['helpful_count' => $r->helpful_count]);
    }

    /* ----- moderation ----- */

    public function adminIndex(Request $request)
    {
        $d = $request->validate([
            'status' => ['nullable', Rule::in(Review::STATUSES)],
            'module' => ['nullable', 'string', 'max:20'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'search' => ['nullable', 'string', 'max:100'],
            'period' => ['nullable', 'in:today,7d,30d,90d,180d,365d,custom'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'in:25,50,100'],
        ]);
        $q = $this->scoped($request->user());
        $since = ['today' => now()->startOfDay(), '7d' => now()->subDays(7), '30d' => now()->subDays(30), '90d' => now()->subDays(90), '180d' => now()->subDays(180), '365d' => now()->subYear()][$d['period'] ?? ''] ?? null;
        $q->when($since, fn ($x) => $x->where('created_at', '>=', $since))
            ->when(($d['period'] ?? null) === 'custom' && ! empty($d['from']), fn ($x) => $x->whereDate('created_at', '>=', $d['from']))
            ->when(($d['period'] ?? null) === 'custom' && ! empty($d['to']), fn ($x) => $x->whereDate('created_at', '<=', $d['to']))
            ->when($d['module'] ?? null, fn ($x, $v) => $x->where('module', $v))
            ->when($d['rating'] ?? null, fn ($x, $v) => $x->where('rating', $v))
            ->when($d['search'] ?? null, fn ($x, $v) => $x->where(fn ($w) => $w->where('subject_name', 'like', "%{$v}%")->orWhere('title', 'like', "%{$v}%")->orWhere('body', 'like', "%{$v}%")->orWhere('display_name', 'like', "%{$v}%")));
        $stats = (clone $q)->selectRaw('status, COUNT(*) c, AVG(rating) a')->groupBy('status')->get()->keyBy('status');
        $page = (clone $q)->when($d['status'] ?? null, fn ($x, $v) => $x->where('status', $v))->latest()->paginate($d['per_page'] ?? 25)
            ->through(fn (Review $r) => $this->ownView($r) + ['booking_id' => $r->booking_id, 'display_name' => $r->display_name]);
        $total = $stats->sum('c');

        return response()->json($page->toArray() + ['stats' => [
            'pending' => (int) ($stats['pending']->c ?? 0),
            'approved' => (int) ($stats['approved']->c ?? 0),
            'rejected' => (int) ($stats['rejected']->c ?? 0),
            'average' => $total ? round($stats->sum(fn ($s) => $s->a * $s->c) / $total, 1) : null,
        ]]);
    }

    public function moderate(Request $request, int $id)
    {
        $r = $this->scoped($request->user())->findOrFail($id);
        $d = $request->validate([
            'status' => ['sometimes', Rule::in(Review::STATUSES)],
            'moderation_note' => ['nullable', 'string', 'max:300'],
            'reply' => ['nullable', 'string', 'max:1500'],
        ]);
        if (array_key_exists('status', $d) && $d['status'] !== $r->status) {
            $r->status = $d['status'];
            $r->moderated_by = $request->user()->id;
            $r->moderated_at = now();
        }
        if (array_key_exists('moderation_note', $d)) {
            $r->moderation_note = $d['moderation_note'];
        }
        if (array_key_exists('reply', $d)) {
            $r->reply = $d['reply'] ?: null;
            $r->replied_at = $r->reply ? now() : null;
        }
        $r->save();

        return response()->json(['data' => $this->ownView($r) + ['display_name' => $r->display_name], 'message' => 'Review updated.']);
    }

    /* ----- helpers ----- */

    protected function scoped(User $user)
    {
        $q = Review::query();
        if ($user->isPlatformStaff()) {
            return $q;
        }
        abort_unless($user->role === User::ROLE_PARTNER_ADMIN, 403, 'Only admins can moderate reviews.');

        return $q->whereIn('tenant_id', $this->tenants->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id)));
    }

    protected function validated(Request $request, string $module): array
    {
        $aspects = Review::aspectsFor($module);
        $d = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:2000'],
            'traveller_type' => ['nullable', Rule::in(Review::TRAVELLER_TYPES)],
            'sub_ratings' => ['nullable', 'array'],
            'sub_ratings.*' => ['integer', 'between:1,5'],
        ]);
        $d['sub_ratings'] = array_intersect_key((array) ($d['sub_ratings'] ?? []), array_flip($aspects)) ?: null;
        $d['body'] = isset($d['body']) ? strip_tags($d['body']) : null;
        $d['title'] = isset($d['title']) ? strip_tags($d['title']) : null;

        return $d;
    }

    /** [subject_key, subject_name]: the thing reviewed, shared across bookings (a package, a hotel, an airline, a bus operator). */
    public function subjectFor(Booking $b): array
    {
        $m = $b->metadata ?? [];
        [$prefix, $name] = match ($b->module) {
            Booking::MODULE_HOLIDAY => ['holiday', $m['package_name'] ?? 'Holiday package'],
            Booking::MODULE_HOTEL => ['hotel', trim(($m['hotel_name'] ?? 'Hotel').(($m['city'] ?? null) ? ', '.$m['city'] : ''))],
            Booking::MODULE_BUS => ['bus', $m['operator_name'] ?? 'Bus operator'],
            Booking::MODULE_FLIGHT => ['flight', $b->segments->first()?->carrier_or_provider ?: 'Airline'],
            default => [$b->module, app(MyBookingsController::class)->summaryFor($b)],
        };
        $key = $b->module === Booking::MODULE_HOLIDAY && ! empty($m['package_slug']) ? 'holiday:'.$m['package_slug'] : $prefix.':'.Str::slug($name);

        return [Str::limit($key, 160, ''), Str::limit($name, 200, '')];
    }

    protected function bookingCard(Booking $b): array
    {
        [, $name] = $this->subjectFor($b);

        return [
            'booking_id' => $b->id, 'booking_code' => $b->booking_code, 'module' => $b->module, 'subject_name' => $name,
            'travel_date' => $b->travel_date_start?->toDateString(), 'aspects' => Review::aspectsFor($b->module),
        ];
    }

    protected function ownView(Review $r): array
    {
        return $r->publicView() + [
            'booking_id' => $r->booking_id, 'module' => $r->module, 'subject_key' => $r->subject_key, 'subject_name' => $r->subject_name,
            'status' => $r->status, 'moderation_note' => $r->moderation_note, 'aspects' => Review::aspectsFor($r->module),
        ];
    }

    protected function label(float $avg): string
    {
        return $avg >= 4.5 ? 'Excellent' : ($avg >= 4 ? 'Very good' : ($avg >= 3.5 ? 'Good' : ($avg >= 3 ? 'Average' : 'Below average')));
    }
}
