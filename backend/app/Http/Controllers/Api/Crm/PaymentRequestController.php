<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domains\Crm\Models\PaymentRequest;
use App\Domains\Crm\Services\LeadPipelineService;
use App\Domains\Crm\Services\PaymentRequestService;
use App\Domains\Quotes\Models\Quote;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRM → Payment requests: make, send, follow and cancel payment links.
 * FyndMyTrip staff see every account's requests; a white-label partner admin its own.
 */
class PaymentRequestController extends Controller
{
    public function __construct(protected PaymentRequestService $requests, protected LeadPipelineService $pipeline)
    {
    }

    public function index(Request $request)
    {
        $user = $this->staff($request);
        $q = $this->visible($user)->with('booking:id,booking_code,status', 'creator:id,name')
            ->when($request->filled('status') && $request->query('status') !== 'all', function ($q) use ($request) {
                $s = (string) $request->query('status');
                $s === 'open' ? $q->whereIn('status', PaymentRequest::OPEN) : $q->where('status', $s);
            })
            ->when($request->filled('lead_id'), fn ($q) => $q->where('lead_id', $request->integer('lead_id')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->string('to')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $t = '%'.$request->string('q').'%';
                $q->where(fn ($s) => $s->where('code', 'like', $t)->orWhere('customer_name', 'like', $t)->orWhere('customer_email', 'like', $t)->orWhere('customer_phone', 'like', $t)->orWhere('title', 'like', $t));
            });
        $totals = (clone $q)->reorder()->selectRaw('status, count(*) as n, sum(total_amount) as amount')->groupBy('status')->get()->keyBy('status');
        $rows = $q->orderByDesc('id')->paginate(max(1, min($request->integer('per_page', 25), 200)));

        return response()->json(['data' => collect($rows->items())->map(fn ($r) => self::row($r)), 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(), 'total' => $rows->total(), 'totals' => $totals]);
    }

    public function store(Request $request)
    {
        $user = $this->staff($request);
        $d = $request->validate([
            'lead_id' => ['nullable', 'integer'],
            'quote_id' => ['nullable', 'integer'],
            'tenant_id' => ['nullable', 'integer'],
            'module' => ['required', Rule::in(Tenant::ALL_MODULES)],
            'title' => ['required', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:3000'],
            'customer_name' => ['required', 'string', 'max:191'],
            'customer_email' => ['nullable', 'email', 'max:191'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'travel_date' => ['nullable', 'date'],
            'travellers' => ['nullable', 'integer', 'min:1', 'max:200'],
            'traveller_names' => ['nullable', 'array', 'max:200'],
            'traveller_names.*' => ['string', 'max:150'],
            'pass_through_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pass_through_label' => ['nullable', 'string', 'max:120'],
            'supplier_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'service_charge' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'send' => ['nullable', 'array'],
            'send.*' => [Rule::in(['email', 'whatsapp', 'sms'])],
        ]);
        $lead = ! empty($d['lead_id']) ? $this->pipeline->find($user, (int) $d['lead_id']) : null;
        if (! empty($d['quote_id'])) {
            $quote = Quote::query()->withoutGlobalScopes()->findOrFail($d['quote_id']);
            abort_unless($user->isPlatformStaff() || (int) $quote->tenant_id === (int) $user->tenant_id, 403);
        }
        $pr = $this->requests->create($user, $d, $lead);
        $sent = ! empty($d['send']) ? $this->requests->send($pr, $user, $d['send']) : [];

        return response()->json(['data' => self::row($pr->fresh(['booking']), true), 'sent' => $sent, 'message' => "Payment request {$pr->code} made for ".PaymentRequestService::inr((float) $pr->total_amount).'.'], 201);
    }

    public function show(Request $request, int $id)
    {
        $pr = $this->visible($this->staff($request))->with('booking', 'creator:id,name', 'lead:id,name,stage')->findOrFail($id);

        return response()->json(['data' => self::row($pr, true) + ['lines' => $this->requests->lines($pr), 'whatsapp_link' => $pr->isOpen() ? $this->requests->whatsAppLink($pr) : null]]);
    }

    public function send(Request $request, int $id)
    {
        $user = $this->staff($request);
        $pr = $this->visible($user)->findOrFail($id);
        $d = $request->validate(['channels' => ['required', 'array', 'min:1'], 'channels.*' => [Rule::in(['email', 'whatsapp', 'sms'])]]);
        $result = $this->requests->send($pr, $user, $d['channels']);
        $words = ['sent' => 'sent', 'failed' => 'could not be sent (see Admin settings → Messages log)', 'no_provider' => 'has no provider connected', 'no_contact' => 'has no address or number'];

        return response()->json(['data' => self::row($pr->fresh(['booking']), true), 'sent' => $result,
            'message' => collect($result)->map(fn ($r, $ch) => ucfirst($ch === 'sms' ? 'SMS' : $ch).' '.($words[$r['status']] ?? $r['status']))->implode('. ').'.']);
    }

    public function cancel(Request $request, int $id)
    {
        $user = $this->staff($request);
        $pr = $this->visible($user)->findOrFail($id);
        $d = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $pr = $this->requests->cancel($pr, $user, $d['reason'] ?? null);

        return response()->json(['data' => self::row($pr->fresh(['booking']), true), 'message' => "Payment request {$pr->code} cancelled. Its held booking was released."]);
    }

    /** GST rate on our service charge per service (Tax settings; visa from the visa settings), for the form's live total. */
    public function formOptions(Request $request)
    {
        $this->staff($request);

        return response()->json(['data' => [
            'gst_rates' => collect(Tenant::ALL_MODULES)->mapWithKeys(fn ($m) => [$m => $this->requests->gstRate($m)]),
            'modules' => Tenant::ALL_MODULES,
            'default_expiry_days' => 3,
        ]]);
    }

    /** Embassy fee and our service charge for a country from the visa catalogue, to fill the form. */
    public function visaPrice(Request $request)
    {
        $this->staff($request);
        $d = $request->validate(['country' => ['required', 'string', 'size:2'], 'travellers' => ['nullable', 'integer', 'min:1', 'max:200']]);

        return response()->json(['data' => $this->requests->visaPrice($d['country'], (int) ($d['travellers'] ?? 1))]);
    }

    public static function row(PaymentRequest $r, bool $withLink = false): array
    {
        $out = [
            'id' => $r->id, 'code' => $r->code, 'lead_id' => $r->lead_id, 'quote_id' => $r->quote_id, 'module' => $r->module, 'title' => $r->title,
            'description' => $r->description, 'customer_name' => $r->customer_name, 'customer_email' => $r->customer_email, 'customer_phone' => $r->customer_phone,
            'travel_date' => $r->travel_date?->toDateString(), 'travellers' => $r->travellers, 'currency' => $r->currency,
            'pass_through_amount' => $r->pass_through_amount, 'pass_through_label' => $r->pass_through_label, 'supplier_cost' => $r->supplier_cost,
            'service_charge' => $r->service_charge, 'gst_rate' => $r->gst_rate, 'gst_amount' => $r->gst_amount, 'total_amount' => $r->total_amount,
            'status' => $r->status !== PaymentRequest::STATUS_PAID && in_array($r->status, PaymentRequest::OPEN, true) && $r->isPastExpiry() ? PaymentRequest::STATUS_EXPIRED : $r->status,
            'sent_channels' => $r->sent_channels ?? [], 'sent_at' => $r->sent_at?->toIso8601String(), 'viewed_at' => $r->viewed_at?->toIso8601String(),
            'paid_at' => $r->paid_at?->toIso8601String(), 'expires_at' => $r->expires_at?->toIso8601String(), 'created_at' => $r->created_at?->toIso8601String(),
            'created_by' => $r->relationLoaded('creator') ? $r->creator?->name : null,
            'booking' => $r->booking ? ['id' => $r->booking->id, 'booking_code' => $r->booking->booking_code, 'status' => $r->booking->status] : null,
        ];
        if ($withLink) {
            $out['pay_url'] = $r->payUrl();
        }

        return $out;
    }

    protected function visible(User $user)
    {
        return PaymentRequest::query()->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id));
    }

    protected function staff(Request $request): User
    {
        $user = $request->user();
        abort_unless(LeadPipelineService::canUse($user), 403, 'Only staff and partner admins can use payment requests.');

        return $user;
    }
}
