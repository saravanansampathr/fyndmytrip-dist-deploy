<?php

namespace App\Http\Controllers\Api;

use App\Domains\Holiday\Models\HolidayEnquiry;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * Holiday enquiries: a traveller asks for a customised version of a
 * package (places added or removed, more or fewer nights). It lands in
 * the CRM, where the holiday desk sends a revised quote and confirms.
 */
class HolidayEnquiryController extends Controller
{
    public function customise(Request $request, string $slug)
    {
        $package = HolidayPackage::query()
            ->where('slug', $slug)
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->firstOrFail();
        abort_unless(app(HolidayPackageSearchController::class)->isVisibleTo($package, $request->user()), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['required', 'string', 'max:20'],
            'travel_date' => ['nullable', 'date', 'after_or_equal:today'],
            'adults' => ['required', 'integer', 'min:1', 'max:50'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'nights' => ['required', 'integer', 'min:1', 'max:60'],
            'places' => ['array', 'max:20'],
            'places.*.name' => ['required', 'string', 'max:100'],
            'places.*.change' => ['required', 'in:keep,add,remove'],
            'places.*.nights' => ['nullable', 'integer', 'min:0', 'max:30'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $places = array_values(array_map(fn ($p) => [
            'name' => trim($p['name']), 'change' => $p['change'],
            'nights' => isset($p['nights']) ? (int) $p['nights'] : null,
        ], $data['places'] ?? []));
        $changed = (int) $data['nights'] !== (int) $package->duration_nights
            || collect($places)->contains(fn ($p) => $p['change'] !== 'keep' || $p['nights'] !== null)
            || filled($data['message'] ?? null);
        abort_unless($changed, 422, 'Change a place, the number of nights or add a note so we know what to quote.');

        $enquiry = HolidayEnquiry::query()->create([
            'tenant_id' => $package->tenant_id ?? app(TenantContext::class)->get()?->id,
            'holiday_package_id' => $package->id,
            'user_id' => $request->user()?->id,
            'kind' => HolidayEnquiry::KIND_CUSTOMISE,
            'status' => 'new',
            'package_name' => $package->name,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'travel_date' => $data['travel_date'] ?? null,
            'adults' => $data['adults'],
            'children' => $data['children'] ?? 0,
            'original_nights' => $package->duration_nights,
            'requested_nights' => $data['nights'],
            'requested_changes' => ['places' => $places],
            'message' => $data['message'] ?? null,
        ]);

        $this->mailTraveller($enquiry, $package);

        return response()->json([
            'reference' => $enquiry->reference,
            'changes' => $enquiry->changeLines(),
            'message' => "Request {$enquiry->reference} received. Our holiday desk will send your revised quote to {$enquiry->email}.",
        ], 201);
    }

    /** CRM list: newest first, by status, kind or a name/email/package search. */
    public function index(Request $request)
    {
        $user = $this->staff($request);
        $rows = HolidayEnquiry::query()
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->when($request->filled('status') && $request->query('status') !== 'all', fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('kind') && $request->query('kind') !== 'all', fn ($q) => $q->where('kind', $request->string('kind')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $t = '%'.$request->string('q').'%';
                $q->where(fn ($s) => $s->where('name', 'like', $t)->orWhere('email', 'like', $t)->orWhere('phone', 'like', $t)
                    ->orWhere('package_name', 'like', $t)->orWhere('reference', 'like', $t));
            })
            ->with('package:id,slug,name,duration_nights,duration_days,route_summary,sell_price,currency')
            ->orderByDesc('created_at')
            ->paginate(max(1, min($request->integer('per_page', 25), 200)));
        $rows->getCollection()->each(fn (HolidayEnquiry $e) => $e->setAttribute('change_lines', $e->changeLines()));

        $counts = HolidayEnquiry::query()
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json($rows->toArray() + ['counts' => $counts]);
    }

    /** Move an enquiry on: quoted (with the amount), confirmed or closed, plus a desk note. */
    public function update(Request $request, HolidayEnquiry $holidayEnquiry)
    {
        $user = $this->staff($request);
        abort_if(! $user->isPlatformStaff() && $holidayEnquiry->tenant_id !== $user->tenant_id, 403);
        $data = $request->validate([
            'status' => ['sometimes', 'in:'.implode(',', HolidayEnquiry::STATUSES)],
            'staff_note' => ['nullable', 'string', 'max:2000'],
            'quoted_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        if (($data['status'] ?? null) === 'quoted' && $holidayEnquiry->quoted_at === null) {
            $data['quoted_at'] = now();
        }
        if (($data['status'] ?? null) === 'confirmed' && $holidayEnquiry->confirmed_at === null) {
            $data['confirmed_at'] = now();
        }
        $holidayEnquiry->update($data);
        $holidayEnquiry->setAttribute('change_lines', $holidayEnquiry->changeLines());

        return response()->json(['data' => $holidayEnquiry]);
    }

    private function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ($user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN), 403);

        return $user;
    }

    private function mailTraveller(HolidayEnquiry $e, HolidayPackage $package): void
    {
        $tenant = $package->tenant ?? app(TenantContext::class)->get();
        $brand = \App\Support\TenantMailBranding::brandName($tenant);
        $support = $tenant?->support_email ?? 'care@fyndmytrip.com';
        $lines = ["Hi {$e->name},", '', "We have your request to customise {$package->name} (reference {$e->reference}).", ''];
        foreach ($e->changeLines() as $l) {
            $lines[] = "  • {$l}";
        }
        if ($e->message) {
            $lines[] = "  • Note: {$e->message}";
        }
        $lines[] = '';
        $lines[] = 'Our holiday desk will send your revised quote shortly. You can confirm the booking once you are happy with it.';
        $lines[] = '';
        $lines[] = "— {$brand}";
        try {
            Mail::raw(implode("\n", $lines), function ($m) use ($e, $package, $support, $brand) {
                $m->to($e->email)->replyTo($support)->subject("Your customised quote request: {$package->name}")
                    ->from(config('mail.from.address'), $brand);
            });
        } catch (\Throwable $ex) {
            report($ex);
        }
    }
}
