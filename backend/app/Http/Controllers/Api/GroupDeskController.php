<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\GroupBookingRequest;
use App\Domains\Booking\Models\HotelGroupBookingRequest;
use App\Http\Controllers\Concerns\FiltersByDateRangePreset;
use App\Http\Controllers\Concerns\ResolvesTenantScope;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /group-desk: one list of every group request — group booking
 * requests for every service (flights, buses, holidays, visas, cabs,
 * cruises, activities, insurance, other) and hotel group requests (their
 * own rooming-list flow) — with search, filters, date presets, stage
 * counts and pagination. Quoting, deposits, name lists and finalising stay
 * on each request's own page (/group-bookings?open={id}, /hotel-group-bookings?open={id}).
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
        if ($module !== 'hotel') {
            $rows = $rows->merge($scope(GroupBookingRequest::withoutTenantScope())->when($module !== '', fn ($w) => $w->where('module', $module))
                ->limit(5000)->get()->map(fn (GroupBookingRequest $g) => [
                    'kind' => 'group', 'id' => $g->id, 'module' => $g->module ?: 'flight', 'reference' => 'GB'.$g->id,
                    'title' => $g->summary(), 'travel_date' => optional($g->depart_date)->toDateString(),
                    'pax' => (int) $g->passenger_count, 'status' => $g->status, 'stage' => $this->stage($g->status),
                    'quoted_total' => $g->quoted_total_fare, 'contact_name' => $g->contact_name, 'contact_email' => $g->contact_email,
                    'tenant_id' => $g->tenant_id, 'created_at' => $g->created_at?->toIso8601String(),
                    'link' => '/group-bookings?open='.$g->id,
                ]));
        }
        if ($module === '' || $module === 'hotel') {
            $rows = $rows->merge($scope(HotelGroupBookingRequest::withoutTenantScope())->limit(2000)->get()->map(fn ($g) => [
                'kind' => 'hotel', 'id' => $g->id, 'module' => 'hotel', 'reference' => 'GH'.$g->id,
                'title' => trim($g->city.' · '.$g->rooms_requested.' rooms'), 'travel_date' => optional($g->check_in_date)->toDateString(),
                'pax' => (int) $g->guest_count, 'status' => $g->status, 'stage' => $this->stage($g->status),
                'quoted_total' => $g->quoted_total_fare, 'contact_name' => $g->contact_name, 'contact_email' => $g->contact_email,
                'tenant_id' => $g->tenant_id, 'created_at' => $g->created_at?->toIso8601String(),
                'link' => '/hotel-group-bookings?open='.$g->id,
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
            'pending_quote' => 'new',
            'quoted' => 'quoted',
            'deposit_paid', 'name_list_submitted', 'rooming_list_submitted' => 'accepted',
            'finalized' => 'confirmed',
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
}
