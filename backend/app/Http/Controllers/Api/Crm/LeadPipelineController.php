<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domains\Booking\Models\Booking;
use App\Domains\Crm\Models\LeadActivity;
use App\Domains\Crm\Models\PaymentRequest;
use App\Domains\Crm\Services\LeadPipelineService;
use App\Domains\Crm\Services\PaymentRequestService;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Quotes\Models\Quote;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRM → Leads → one lead: everything the lead gave, its history, owner,
 * follow-up, stage, quote, payment requests and the booking it became.
 * The rules live in LeadPipelineService; this controller checks input only.
 */
class LeadPipelineController extends Controller
{
    public function __construct(protected LeadPipelineService $pipeline, protected PaymentRequestService $requests)
    {
    }

    /** A lead added by staff (a call, a walk-in, a referral). */
    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(LeadPipelineService::canUse($user), 403);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'email' => ['nullable', 'email', 'max:191', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:30', 'required_without:email'],
            'subject' => ['nullable', 'string', 'max:191'],
            'module' => ['nullable', Rule::in(Tenant::ALL_MODULES)],
            'estimated_value' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:5000'],
            'tenant_id' => ['nullable', 'integer'],
        ]);
        $tenantId = $user->isPlatformStaff() && ! empty($d['tenant_id']) ? Tenant::query()->findOrFail($d['tenant_id'])->id : $user->tenant_id;
        $lead = Lead::query()->create([
            'tenant_id' => $tenantId, 'source' => Lead::SOURCE_MANUAL, 'subject' => $d['subject'] ?? null, 'name' => $d['name'],
            'email' => strtolower((string) ($d['email'] ?? '')), 'phone' => $d['phone'] ?? null, 'module' => $d['module'] ?? null,
            'estimated_value' => $d['estimated_value'] ?? null, 'stage' => Lead::STAGE_NEW, 'assigned_to' => $user->id,
        ]);
        $this->pipeline->log($lead, $user, 'note', 'Lead added by hand'.(! empty($d['note']) ? ': '.$d['note'] : ''));

        return response()->json(['data' => $this->full($lead->fresh(), $user), 'message' => 'Lead added.'], 201);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();

        return response()->json(['data' => $this->full($this->pipeline->find($user, $id), $user)]);
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $lead = $this->pipeline->find($user, $id);
        $d = $request->validate([
            'stage' => ['sometimes', Rule::in(LeadPipelineService::MANUAL_STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:191'],
            'assigned_to' => ['sometimes', 'nullable', 'integer'],
            'follow_up_at' => ['sometimes', 'nullable', 'date'],
            'follow_up_note' => ['nullable', 'string', 'max:300'],
            'module' => ['sometimes', 'nullable', Rule::in(Tenant::ALL_MODULES)],
            'estimated_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'details' => ['sometimes', 'array'],
            'details.travel_date' => ['nullable', 'date'],
            'details.return_date' => ['nullable', 'date'],
            'details.travellers' => ['nullable', 'integer', 'min:1', 'max:500'],
            'details.destination' => ['nullable', 'string', 'max:191'],
            'details.budget' => ['nullable', 'numeric', 'min:0'],
            'details.requirements' => ['nullable', 'string', 'max:3000'],
        ]);
        $lead = $this->pipeline->update($lead, $user, $d);

        return response()->json(['data' => $this->full($lead, $user), 'message' => 'Lead updated.']);
    }

    public function note(Request $request, int $id)
    {
        $user = $request->user();
        $lead = $this->pipeline->find($user, $id);
        $d = $request->validate(['kind' => ['required', Rule::in(LeadActivity::MANUAL_KINDS)], 'body' => ['required', 'string', 'max:5000']]);
        $this->pipeline->note($lead, $user, $d['kind'], $d['body']);

        return response()->json(['data' => $this->full($lead->fresh(), $user), 'message' => 'Saved on the lead.'], 201);
    }

    /** Lead → prospect: the trip is real and worth quoting. */
    public function convert(Request $request, int $id)
    {
        $user = $request->user();
        $lead = $this->pipeline->find($user, $id);
        abort_if($lead->isClosed(), 422, 'This lead is closed. Reopen it by changing its stage first.');
        $d = $request->validate([
            'module' => ['required', Rule::in(Tenant::ALL_MODULES)],
            'estimated_value' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'assigned_to' => ['nullable', 'integer'],
            'follow_up_at' => ['nullable', 'date'],
            'details' => ['nullable', 'array'],
        ]);
        $lead = $this->pipeline->update($lead, $user, array_filter($d, fn ($v) => $v !== null) + ['stage' => Lead::STAGE_PROSPECT]);

        return response()->json(['data' => $this->full($lead, $user), 'message' => 'Now a prospect.']);
    }

    public function quote(Request $request, int $id)
    {
        $user = $request->user();
        $lead = $this->pipeline->find($user, $id);
        $d = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.title' => ['required', 'string', 'max:191'],
            'items.*.module' => ['nullable', Rule::in(Tenant::ALL_MODULES)],
            'items.*.travel_date' => ['nullable', 'date'],
            'items.*.pax' => ['nullable', 'integer', 'min:1', 'max:500'],
            'items.*.pass_through' => ['nullable', 'numeric', 'min:0'],
            'items.*.supplier_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.service_charge' => ['required', 'numeric', 'min:0'],
        ]);
        $quote = $this->pipeline->createQuote($lead, $user, $d['title'], $d['items'], $d['valid_until'] ?? null, $d['notes'] ?? null);

        return response()->json(['data' => $this->full($lead->fresh(), $user), 'quote_id' => $quote->id, 'message' => "Quote {$quote->code} saved as a draft. Open it in Quotes to share or send."], 201);
    }

    protected function full(Lead $lead, $user): array
    {
        $lead->loadMissing('assignee:id,name');
        $quote = $lead->quote_id ? Quote::query()->withoutGlobalScopes()->find($lead->quote_id) : null;
        $booking = $lead->booking_id ? Booking::withoutTenantScope()->find($lead->booking_id) : null;
        $tz = config('app.display_timezone', 'Asia/Kolkata');
        $suggest = null;
        if (in_array($lead->source, [Lead::SOURCE_VISA_CHECKLIST, Lead::SOURCE_VISA_APPLY], true) && $lead->subject_ref) {
            $suggest = $this->requests->visaPrice($lead->subject_ref, (int) (($lead->details['travellers'] ?? null) ?: 1));
        }

        return $lead->toArray() + [
            'stage_label' => LeadPipelineService::stageLabel($lead->stage),
            'module_guess' => $lead->module ?: LeadPipelineService::moduleFor($lead),
            'activities' => $lead->activities()->with('user:id,name')->limit(200)->get()->map(fn (LeadActivity $a) => [
                'id' => $a->id, 'kind' => $a->kind, 'body' => $a->body, 'by' => $a->user?->name ?? 'System', 'at' => $a->created_at?->toIso8601String(),
            ]),
            'quote' => $quote ? ['id' => $quote->id, 'code' => $quote->code, 'status' => $quote->effectiveStatus(), 'sell_total' => $quote->sell_total, 'share_url' => $quote->shareUrl()] : null,
            'payment_requests' => $lead->paymentRequests()->with('booking:id,booking_code,status')->get()->map(fn (PaymentRequest $r) => PaymentRequestController::row($r)),
            'booking' => $booking ? ['id' => $booking->id, 'booking_code' => $booking->booking_code, 'status' => $booking->status, 'total_amount' => $booking->total_amount] : null,
            'assignable' => $this->pipeline->assignable($user, $lead),
            'stages' => collect(LeadPipelineService::MANUAL_STAGES)->map(fn ($s) => ['value' => $s, 'label' => LeadPipelineService::stageLabel($s)])->values(),
            'payment_suggestion' => $suggest,
            'follow_up_local' => $lead->follow_up_at?->timezone($tz)->format('Y-m-d\TH:i'),
        ];
    }
}
