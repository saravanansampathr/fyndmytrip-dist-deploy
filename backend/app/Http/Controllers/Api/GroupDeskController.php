<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\GroupBookingRequest;
use App\Domains\Booking\Models\GroupEnquiry;
use App\Domains\Booking\Models\HotelGroupBookingRequest;
use App\Http\Controllers\Concerns\FiltersByDateRangePreset;
use App\Http\Controllers\Concerns\ResolvesTenantScope;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Group bookings for every service.
 *
 * - /group-enquiries: group requests for bus, holidays, visa, cabs,
 *   cruises, activities, insurance, trains and anything else: request →
 *   quote → accept → confirm (or reject / cancel / expire).
 * - /group-desk: one list of every group request — flights and hotels
 *   (their own staff-quoted flows) plus the enquiries above — with search,
 *   filters, date presets and pagination.
 */
class GroupDeskController extends Controller
{
    use FiltersByDateRangePreset, ResolvesTenantScope;

    protected function canManage(User $user): bool
    {
        return $user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN
            || $user->hasPermission('group_booking.manage');
    }

    protected function canRequest(User $user): bool
    {
        return $this->canManage($user) || $user->hasPermission('group_booking.request')
            || in_array($user->role, [User::ROLE_CUSTOMER, User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_STAFF_USER], true);
    }

    /** GET /group-desk — every group request (flights, hotels, everything else). */
    public function desk(Request $request)
    {
        $user = $request->user();
        abort_unless($this->canRequest($user), 403, 'You cannot see group bookings.');
        $manage = $this->canManage($user);
        $tenantIds = $manage ? $this->scopeTenantIds($request, $user) : null;
        [$from, $to, $preset] = $this->resolveDateRangePreset($request, 'year');
        $q = trim((string) $request->string('q'));
        $module = (string) $request->string('module');
        $status = (string) $request->string('status');

        $scope = function ($query) use ($manage, $tenantIds, $user, $from, $to) {
            $query->whereBetween('created_at', [$from, $to]);
            if (! $manage) {
                $query->where('requested_by_user_id', $user->id);
            } elseif ($tenantIds !== null) {
                $query->whereIn('tenant_id', $tenantIds);
            }

            return $query;
        };

        $rows = collect();
        if ($module === '' || $module === 'flight') {
            $rows = $rows->merge($scope(GroupBookingRequest::withoutTenantScope())->limit(2000)->get()->map(fn ($g) => [
                'kind' => 'flight', 'id' => $g->id, 'module' => 'flight', 'reference' => 'GF'.$g->id,
                'title' => trim($g->origin.' → '.$g->destination), 'travel_date' => optional($g->depart_date)->toDateString(),
                'pax' => (int) $g->passenger_count, 'status' => $g->status, 'stage' => $this->stage($g->status),
                'quoted_total' => $g->quoted_total_fare, 'contact_name' => $g->contact_name, 'contact_email' => $g->contact_email,
                'tenant_id' => $g->tenant_id, 'created_at' => $g->created_at?->toIso8601String(),
            ]));
        }
        if ($module === '' || $module === 'hotel') {
            $rows = $rows->merge($scope(HotelGroupBookingRequest::withoutTenantScope())->limit(2000)->get()->map(fn ($g) => [
                'kind' => 'hotel', 'id' => $g->id, 'module' => 'hotel', 'reference' => 'GH'.$g->id,
                'title' => trim($g->city.' · '.$g->rooms_requested.' rooms'), 'travel_date' => optional($g->check_in_date)->toDateString(),
                'pax' => (int) $g->guest_count, 'status' => $g->status, 'stage' => $this->stage($g->status),
                'quoted_total' => $g->quoted_total_fare, 'contact_name' => $g->contact_name, 'contact_email' => $g->contact_email,
                'tenant_id' => $g->tenant_id, 'created_at' => $g->created_at?->toIso8601String(),
            ]));
        }
        if (! in_array($module, ['flight', 'hotel'], true)) {
            $rows = $rows->merge($scope(GroupEnquiry::query())->when($module !== '', fn ($w) => $w->where('module', $module))
                ->limit(5000)->get()->map(fn (GroupEnquiry $g) => [
                    'kind' => 'enquiry', 'id' => $g->id, 'module' => $g->module, 'reference' => $g->reference,
                    'title' => $g->title, 'travel_date' => optional($g->travel_date)->toDateString(),
                    'pax' => $g->paxCount(), 'status' => $g->status, 'stage' => $this->stage($g->status),
                    'quoted_total' => $g->quoted_total, 'contact_name' => $g->contact_name, 'contact_email' => $g->contact_email,
                    'tenant_id' => $g->tenant_id, 'created_at' => $g->created_at?->toIso8601String(),
                ]));
        }

        $names = \App\Domains\Tenancy\Models\Tenant::query()->whereIn('id', $rows->pluck('tenant_id')->filter()->unique())->pluck('name', 'id');
        $rows = $rows->map(fn ($r) => $r + ['account' => $names[$r['tenant_id']] ?? null]);

        if ($q !== '') {
            $needle = mb_strtolower($q);
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [$r['reference'], $r['title'], $r['contact_name'], $r['contact_email'], $r['account']])), $needle));
        }
        $stageCounts = $rows->countBy('stage');
        $moduleCounts = $rows->countBy('module');
        if ($status !== '') {
            $rows = $rows->filter(fn ($r) => $r['stage'] === $status || $r['status'] === $status);
        }

        $sort = in_array($request->string('sort')->toString(), ['created_at', 'travel_date', 'pax', 'quoted_total'], true) ? $request->string('sort')->toString() : 'created_at';
        $rows = $rows->sortBy(fn ($r) => $r[$sort] ?? '', SORT_REGULAR, $request->string('dir')->toString() !== 'asc')->values();

        return response()->json($this->paginate($rows, $request) + ['meta_extra' => [
            'stages' => $stageCounts, 'modules' => $moduleCounts, 'can_manage' => $manage,
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'preset' => $preset],
        ]]);
    }

    /** Request lifecycles differ per service; the desk groups them into five stages. */
    protected function stage(string $status): string
    {
        return match ($status) {
            'pending_quote', 'new' => 'new',
            'quoted' => 'quoted',
            'deposit_paid', 'name_list_submitted', 'rooming_list_submitted', 'accepted' => 'accepted',
            'finalized', 'confirmed' => 'confirmed',
            default => 'closed',
        };
    }

    protected function paginate(Collection $rows, Request $request): array
    {
        $per = in_array($request->integer('per_page', 25), [10, 25, 50, 100], true) ? $request->integer('per_page', 25) : 25;
        $total = $rows->count();
        $last = max(1, (int) ceil($total / $per));
        $page = min(max(1, $request->integer('page', 1)), $last);

        return ['data' => $rows->forPage($page, $per)->values(), 'meta' => ['current_page' => $page, 'last_page' => $last, 'per_page' => $per, 'total' => $total]];
    }

    // ---- enquiries for any service ------------------------------------------

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($this->canRequest($user), 403);
        $manage = $this->canManage($user);
        $tenantIds = $manage ? $this->scopeTenantIds($request, $user) : null;
        $q = GroupEnquiry::query()
            ->when(! $manage, fn ($w) => $w->where('requested_by_user_id', $user->id))
            ->when($manage && $tenantIds !== null, fn ($w) => $w->whereIn('tenant_id', $tenantIds))
            ->when($request->filled('module'), fn ($w) => $w->where('module', $request->string('module')))
            ->when($request->filled('status'), fn ($w) => $w->where('status', $request->string('status')))
            ->orderByDesc('created_at');

        return response()->json($q->paginate(min($request->integer('per_page', 25), 100)));
    }

    public function show(Request $request, GroupEnquiry $groupEnquiry)
    {
        $this->authorizeSee($request->user(), $groupEnquiry);

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($this->canRequest($user), 403, 'You cannot request group bookings.');
        $data = $request->validate([
            'module' => ['required', 'in:'.implode(',', GroupEnquiry::MODULES)],
            'title' => ['nullable', 'string', 'max:191'],
            'origin' => ['nullable', 'string', 'max:120'],
            'destination' => ['nullable', 'string', 'max:120'],
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'return_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:travel_date'],
            'adults' => ['required', 'integer', 'min:1', 'max:999'],
            'children' => ['nullable', 'integer', 'min:0', 'max:999'],
            'infants' => ['nullable', 'integer', 'min:0', 'max:999'],
            'budget_amount' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'details' => ['nullable', 'array'],
            'contact_name' => ['required', 'string', 'max:191'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_if((int) $data['adults'] + (int) ($data['children'] ?? 0) + (int) ($data['infants'] ?? 0) < 2, 422, 'A group booking needs at least 2 travellers.');
        $e = new GroupEnquiry($data + ['children' => 0, 'infants' => 0]);
        $e->title = $data['title'] ?? trim(ucfirst($data['module']).' group'.(! empty($data['destination']) ? ' to '.$data['destination'] : ''));
        $e->tenant_id = $user->tenant_id;
        $e->requested_by_user_id = $user->id;
        $e->status = GroupEnquiry::STATUS_NEW;
        $e->log('requested', $user, $data['remarks'] ?? null);
        $e->save();

        return response()->json(['data' => $this->present($e)], 201);
    }

    public function quote(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeManage($user, $groupEnquiry);
        abort_unless(in_array($groupEnquiry->status, ['new', 'quoted'], true), 422, 'Only new or quoted requests can be quoted.');
        $data = $request->validate([
            'quoted_per_person' => ['nullable', 'numeric', 'min:0'],
            'quoted_total' => ['nullable', 'numeric', 'min:0'],
            'quote_valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'quote_remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_if(empty($data['quoted_per_person']) && empty($data['quoted_total']), 422, 'Enter a price per person or a total.');
        $pax = max(1, $groupEnquiry->paxCount());
        $per = $data['quoted_per_person'] ?? round((float) $data['quoted_total'] / $pax, 2);
        $total = $data['quoted_total'] ?? round((float) $per * $pax, 2);
        $groupEnquiry->fill(['quoted_per_person' => $per, 'quoted_total' => $total, 'quote_valid_until' => $data['quote_valid_until'],
            'quote_remarks' => $data['quote_remarks'] ?? null, 'quoted_by_user_id' => $user->id, 'quoted_at' => now(), 'status' => GroupEnquiry::STATUS_QUOTED]);
        $groupEnquiry->log('quoted', $user, 'Total '.$total);
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function accept(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeSee($user, $groupEnquiry);
        abort_unless($groupEnquiry->status === GroupEnquiry::STATUS_QUOTED, 422, 'Only a quoted request can be accepted.');
        abort_if($groupEnquiry->quote_valid_until && $groupEnquiry->quote_valid_until->lt(now()->startOfDay()), 422, 'This quote has expired. Ask for a new quote.');
        $groupEnquiry->fill(['status' => GroupEnquiry::STATUS_ACCEPTED, 'accepted_at' => now()]);
        $groupEnquiry->log('accepted', $user);
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function confirm(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeManage($user, $groupEnquiry);
        abort_unless(in_array($groupEnquiry->status, ['quoted', 'accepted'], true), 422, 'Only a quoted or accepted request can be confirmed.');
        $data = $request->validate(['booking_reference' => ['nullable', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:1000']]);
        $groupEnquiry->fill(['status' => GroupEnquiry::STATUS_CONFIRMED, 'confirmed_at' => now(), 'booking_reference' => $data['booking_reference'] ?? null]);
        $groupEnquiry->log('confirmed', $user, $data['note'] ?? null);
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function reject(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeManage($user, $groupEnquiry);
        abort_if(in_array($groupEnquiry->status, ['confirmed', 'cancelled', 'rejected'], true), 422, 'This request is already closed.');
        $note = $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null;
        $groupEnquiry->status = GroupEnquiry::STATUS_REJECTED;
        $groupEnquiry->log('rejected', $user, $note);
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function cancel(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeSee($user, $groupEnquiry);
        abort_if(in_array($groupEnquiry->status, ['confirmed', 'cancelled', 'rejected'], true), 422, 'This request is already closed.');
        $groupEnquiry->status = GroupEnquiry::STATUS_CANCELLED;
        $groupEnquiry->log('cancelled', $user, $request->input('note'));
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    public function assign(Request $request, GroupEnquiry $groupEnquiry)
    {
        $user = $request->user();
        $this->authorizeManage($user, $groupEnquiry);
        $data = $request->validate(['assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'], 'priority' => ['nullable', 'in:low,normal,high,urgent']]);
        if (array_key_exists('assigned_to_user_id', $data)) {
            $groupEnquiry->assigned_to_user_id = $data['assigned_to_user_id'];
        }
        if (! empty($data['priority'])) {
            $groupEnquiry->priority = $data['priority'];
        }
        $groupEnquiry->log('updated', $user);
        $groupEnquiry->save();

        return response()->json(['data' => $this->present($groupEnquiry)]);
    }

    protected function present(GroupEnquiry $e): array
    {
        $e->loadMissing(['tenant:id,name', 'requestedBy:id,name,email', 'assignedTo:id,name']);

        return $e->toArray() + ['pax' => $e->paxCount(), 'stage' => $this->stage($e->status)];
    }

    protected function authorizeSee(User $user, GroupEnquiry $e): void
    {
        if ($e->requested_by_user_id === $user->id) {
            return;
        }
        $this->authorizeManage($user, $e);
    }

    protected function authorizeManage(User $user, GroupEnquiry $e): void
    {
        abort_unless($this->canManage($user), 403, 'Only admins can manage group requests.');
        if ($user->isPlatformStaff()) {
            return;
        }
        $ids = app(\App\Domains\Tenancy\Services\TenantService::class)->getDescendantIdsRobust(\App\Domains\Tenancy\Models\Tenant::query()->findOrFail($user->tenant_id));
        abort_unless(in_array($e->tenant_id, $ids, true), 403, 'That request belongs to another account.');
    }
}
