<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Domains\PartnerFinance\Services\PartnerInsightsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Release gaps-5 pages (Dec 31 2026), see PartnerInsightsService:
 *   GET  /my-earnings?from=&to=&format=csv            partner: net-net margin per booking (/my-earnings)
 *   GET  /gst-match?month=YYYY-MM                     partner: our invoices to it with the GST split (/gst-match)
 *   POST /gst-match {month, file}                     the same, matched against its GSTR-2B (JSON or CSV)
 *   GET  /credit-suggestions?search=&format=csv       finance: suggested credit limits (/credit-suggestions)
 * Staff pass tenant_id to see a partner's earnings or GST match.
 */
class PartnerInsightsController extends Controller
{
    use Concerns;

    public function __construct(protected PartnerInsightsService $insights) {}

    public function earnings(Request $request)
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'tenant_id' => ['nullable', 'integer'], 'format' => ['nullable', 'in:json,csv']]);
        $user = $request->user();
        $tenant = $this->account($user, $f['tenant_id'] ?? null);
        $from = isset($f['from']) ? Carbon::parse($f['from']) : now()->startOfMonth();
        $to = isset($f['to']) ? Carbon::parse($f['to']) : now();
        abort_if($from->gt($to) || $from->diffInDays($to) > 400, 422, 'Pick a period of up to 13 months.');
        $only = ! $user->isPlatformStaff() && $user->bookings_scope === 'own' ? $user : null;
        $out = $this->insights->earnings($tenant, $from, $to, $only);
        if (($f['format'] ?? null) === 'csv') {
            return $this->csvResponse('earnings-'.$from->toDateString().'-'.$to->toDateString().'.csv', collect($out['data'])->map(fn ($r) => collect($r)->except('id')->all()));
        }

        return response()->json($out + ['meta' => ['account' => $tenant->name, 'from' => $from->toDateString(), 'to' => $to->toDateString()]]);
    }

    public function gstMatch(Request $request)
    {
        $f = $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'tenant_id' => ['nullable', 'integer'],
            'file' => [$request->isMethod('post') ? 'required' : 'nullable', 'file', 'max:5120', 'mimes:json,csv,txt']]);
        $tenant = $this->account($request->user(), $f['tenant_id'] ?? null);
        $month = $f['month'] ?? now()->subMonth()->format('Y-m');
        $twoB = null;
        if ($request->hasFile('file')) {
            $twoB = $this->insights->readTwoB((string) file_get_contents($request->file('file')->getRealPath()),
                \App\Domains\Booking\Services\GstService::gstin(Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('business_registration_no')));
        }

        return response()->json($this->insights->gstMatch($tenant, $month, $twoB));
    }

    public function creditSuggestions(Request $request)
    {
        $this->finance($request->user());
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'format' => ['nullable', 'in:json,csv']]);
        $rows = $this->insights->creditSuggestions($f['search'] ?? null);
        if (($f['format'] ?? null) === 'csv') {
            return $this->csvResponse('credit-suggestions-'.now()->toDateString().'.csv', collect($rows));
        }

        return response()->json(['data' => $rows, 'meta' => ['how' => 'From the last 90 days: average booking spend a month, times how much of a month the credit terms cover, times how on time credit bills were paid. Rounded to ₹5,000, at most double the current limit. Change limits on Credit management (money approvals apply).']]);
    }

    /** The partner account the page is about: the login's own, or any for FyndMyTrip staff. */
    protected function account(User $user, ?int $tenantId): Tenant
    {
        if ($user->isPlatformStaff()) {
            abort_unless($tenantId, 422, 'Pick a partner account.');
            abort_unless($user->hasPermission('payments.offline.review') || $user->hasPermission('booking.view'), 403, 'Missing required permission.');

            return Tenant::query()->findOrFail($tenantId);
        }
        $this->partner($user);
        $tenant = $user->tenant;
        abort_unless($tenant && $tenant->type !== Tenant::TYPE_MASTER, 403, 'This page is for partner accounts.');

        return $tenant;
    }
}
