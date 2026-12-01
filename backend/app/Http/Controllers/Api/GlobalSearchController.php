<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\GroupBookingRequest;
use App\Domains\Booking\Models\HotelGroupBookingRequest;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Concerns\ResolvesTenantScope;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * GET /admin/search?q= — one search box for the whole back office:
 * bookings (code, PNR/supplier reference, email, phone, traveller name),
 * people, accounts, holiday packages, group requests and support tickets,
 * limited to what the signed-in user may see.
 */
class GlobalSearchController extends Controller
{
    use ResolvesTenantScope;

    public function __invoke(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('booking.view') || $user->isPlatformStaff(), 403);
        $q = trim((string) $request->string('q'));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => ['query' => $q, 'groups' => []]]);
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
        $ids = $this->scopeTenantIds($request, $user);
        $own = fn ($query, $col = 'tenant_id') => $ids === null ? $query : $query->whereIn($col, $ids);
        $selfOnly = ! $user->isPlatformStaff() && ! in_array($user->role, [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT], true);
        $groups = [];

        $paxBookingIds = BookingPassenger::query()->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like))
            ->limit(50)->pluck('booking_id');
        $bookings = $own(Booking::withoutTenantScope())
            ->when($selfOnly, fn ($w) => $w->where('created_by_user_id', $user->id))
            ->where(fn ($w) => $w->where('booking_code', 'like', $like)->orWhere('booking_reference', 'like', $like)->orWhere('supplier_booking_ref', 'like', $like)
                ->orWhere('contact_email', 'like', $like)->orWhere('contact_phone', 'like', $like)->orWhereIn('id', $paxBookingIds))
            ->latest('id')->limit(8)->get(['id', 'booking_code', 'module', 'status', 'total_amount', 'currency', 'contact_email', 'travel_date_start', 'created_at']);
        $groups[] = ['type' => 'bookings', 'label' => 'Bookings', 'items' => $bookings->map(fn ($b) => [
            'id' => $b->id, 'title' => $b->booking_code.' · '.ucfirst($b->module), 'subtitle' => ucfirst(str_replace('_', ' ', $b->status)).' · '.$b->currency.' '.number_format((float) $b->total_amount, 0).($b->contact_email ? ' · '.$b->contact_email : ''),
            'link' => '/bookings-desk?open='.$b->id,
        ])];

        if (! $selfOnly) {
            $users = User::query()->when($ids !== null, fn ($w) => $w->whereIn('tenant_id', $ids))
                ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like))
                ->limit(6)->get(['id', 'name', 'email', 'role']);
            $groups[] = ['type' => 'people', 'label' => 'People', 'items' => $users->map(fn ($u) => [
                'id' => $u->id, 'title' => $u->name, 'subtitle' => $u->email.' · '.str_replace('_', ' ', $u->role), 'link' => '/bookings-desk?user_id='.$u->id,
            ])];

            $tenants = Tenant::query()->when($ids !== null, fn ($w) => $w->whereIn('id', $ids))
                ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('custom_domain', 'like', $like))->limit(6)->get(['id', 'name', 'type', 'status']);
            $groups[] = ['type' => 'accounts', 'label' => 'Accounts', 'items' => $tenants->map(fn ($t) => [
                'id' => $t->id, 'title' => $t->name, 'subtitle' => str_replace('_', ' ', (string) $t->type).' · '.$t->status, 'link' => '/analytics?tenant_id='.$t->id,
            ])];

            $groupReqs = GroupBookingRequest::withoutTenantScope()->when($ids !== null, fn ($w) => $w->whereIn('tenant_id', $ids))
                ->where(fn ($w) => $w->where('destination', 'like', $like)->orWhere('origin', 'like', $like)->orWhere('product_name', 'like', $like)->orWhere('contact_name', 'like', $like)->orWhere('contact_email', 'like', $like)
                    ->orWhere('id', ltrim(preg_replace('/^GB/i', '', $q), '0') ?: 0))
                ->latest()->limit(5)->get()->map(fn ($g) => ['id' => $g->id, 'title' => 'GB'.$g->id.' · '.$g->summary(), 'subtitle' => ucfirst(str_replace('_', ' ', $g->status)).' · '.$g->passenger_count.' travellers', 'link' => '/group-bookings?open='.$g->id]);
            $hotelReqs = HotelGroupBookingRequest::withoutTenantScope()->when($ids !== null, fn ($w) => $w->whereIn('tenant_id', $ids))
                ->where(fn ($w) => $w->where('city', 'like', $like)->orWhere('contact_name', 'like', $like)->orWhere('contact_email', 'like', $like))
                ->latest()->limit(3)->get()->map(fn ($g) => ['id' => 'h'.$g->id, 'title' => 'GH'.$g->id.' · Hotels: '.$g->city, 'subtitle' => ucfirst(str_replace('_', ' ', $g->status)).' · '.$g->rooms_requested.' rooms', 'link' => '/hotel-group-bookings?open='.$g->id]);
            $groups[] = ['type' => 'groups', 'label' => 'Group requests', 'items' => $groupReqs->concat($hotelReqs)->values()];
        }

        $packages = HolidayPackage::query()->when(! $user->isPlatformStaff(), fn ($w) => $w->where(fn ($s) => $s->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id)))
            ->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('destination_city', 'like', $like)->orWhere('destination_country', 'like', $like))
            ->limit(5)->get(['id', 'name', 'destination_city', 'destination_country', 'sell_price', 'currency']);
        $groups[] = ['type' => 'packages', 'label' => 'Holiday packages', 'items' => $packages->map(fn ($p) => [
            'id' => $p->id, 'title' => $p->name, 'subtitle' => trim($p->destination_city.', '.$p->destination_country, ', ').' · from '.$p->currency.' '.number_format((float) $p->sell_price, 0),
            'link' => '/admin/holiday-packages',
        ])];

        $tickets = SupportTicket::query()->when($ids !== null, fn ($w) => $w->whereIn('tenant_id', $ids))
            ->when($selfOnly, fn ($w) => $w->where('raised_by_user_id', $user->id))
            ->where(fn ($w) => $w->where('subject', 'like', $like)->orWhere('description', 'like', $like))->latest('id')->limit(5)->get(['id', 'subject', 'status']);
        $groups[] = ['type' => 'tickets', 'label' => 'Support tickets', 'items' => $tickets->map(fn ($t) => [
            'id' => $t->id, 'title' => $t->subject, 'subtitle' => 'Ticket #'.$t->id.' · '.$t->status, 'link' => '/support-tickets',
        ])];

        return response()->json(['data' => ['query' => $q, 'groups' => array_values(array_filter($groups, fn ($g) => count($g['items']) > 0))]]);
    }
}
