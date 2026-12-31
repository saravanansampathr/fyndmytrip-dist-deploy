<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Domains\Approvals\Services\MoneyApprovalService;
use App\Domains\PartnerFinance\Models\CommissionGstClaim;
use App\Domains\PartnerFinance\Services\CommissionGstClaimService;
use App\Http\Controllers\Controller;
use App\Support\Security\UploadGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * GST on commission ("Claim GST"), page /gst-claims.
 *
 * Partner:  GET  /gst-claims                    its monthly statements
 *           GET  /gst-claims/{claim}            one statement with its bookings
 *           POST /gst-claims/{claim}/invoice    upload its GST invoice (number, date, GST, PDF/picture)
 * Finance:  GET  /gst-claims?status=submitted   every partner's statements
 *           POST /gst-claims/build              build or refresh a month's statements
 *           POST /gst-claims/{claim}/approve    pay the GST into the partner's wallet (money approvals)
 *           POST /gst-claims/{claim}/reject     turn it down with a reason (partner can upload again)
 * Both:     GET  /gst-claims/{claim}/invoice    the uploaded invoice
 *           GET  /gst-claims?format=csv         the list as CSV (finance: the input tax credit register)
 */
class CommissionGstClaimController extends Controller
{
    use Concerns;

    public function __construct(protected CommissionGstClaimService $claims, protected MoneyApprovalService $approvals) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $finance = $this->isFinance($user);
        if (! $finance) {
            $this->partner($user);
        }
        $data = $request->validate([
            'status' => ['nullable', 'in:open,submitted,approved,rejected,all'],
            'period' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'tenant_id' => ['nullable', 'integer'],
            'format' => ['nullable', 'in:json,csv'],
        ]);

        $q = CommissionGstClaim::query()->with(['tenant:id,name', 'reviewedBy:id,name'])->orderByDesc('period')->orderBy('id')
            ->when(! $finance, fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->when($finance && ! empty($data['tenant_id']), fn ($q) => $q->where('tenant_id', $data['tenant_id']))
            ->when(! empty($data['period']), fn ($q) => $q->where('period', $data['period']))
            ->when(($data['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $data['status']));
        $rows = $q->limit(500)->get()->map(fn (CommissionGstClaim $c) => $this->claims->view($c, $finance));

        if (($data['format'] ?? null) === 'csv') {
            return $this->csvResponse('gst-on-commission.csv', $rows->map(fn ($r) => [
                'month' => $r['month'], 'partner' => $r['partner'], 'partner_gstin' => $r['partner_gstin'], 'invoice_number' => $r['invoice_number'],
                'invoice_date' => $r['invoice_date'], 'taxable_value' => $r['taxable_value'], 'igst' => $r['igst_amount'], 'cgst' => $r['cgst_amount'],
                'sgst' => $r['sgst_amount'], 'gst' => $r['gst_amount'], 'status' => $r['status'], 'paid_at' => $r['paid_at'],
            ]));
        }

        return response()->json(['data' => $rows, 'meta' => [
            'enabled' => $this->claims->enabled(), 'rate' => $this->claims->rate(), 'our_gstin' => $this->claims->ourGstin(),
            'finance' => $finance, 'own_gstin' => $finance ? null : \App\Domains\Booking\Services\GstService::gstin($user->tenant?->business_registration_no),
        ]]);
    }

    public function show(Request $request, CommissionGstClaim $claim)
    {
        $finance = $this->canSee($request, $claim);

        return response()->json(['data' => $this->claims->view($claim->load(['tenant:id,name', 'reviewedBy:id,name']), $finance) + ['lines' => $this->claims->lines($claim)]]);
    }

    public function build(Request $request)
    {
        $this->finance($request->user());
        abort_unless($this->claims->enabled(), 422, 'Switch on GST on commission in Partner finance settings first.');
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-\d{2}$/']]);
        abort_if($data['period'] >= now()->format('Y-m'), 422, 'A month can be built once it has ended.');

        return response()->json(['message' => 'Statements written: '.$this->claims->buildMonth($data['period']).'.']);
    }

    public function uploadInvoice(Request $request, CommissionGstClaim $claim)
    {
        $user = $request->user();
        $this->partner($user);
        abort_unless((int) $claim->tenant_id === (int) $user->tenant_id, 404);
        abort_unless($this->claims->enabled(), 422, 'GST on commission is not switched on yet.');
        $data = $request->validate([
            'invoice_number' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9\/-]+$/'],
            'invoice_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$claim->period.'-01'],
            'gst_amount' => ['required', 'numeric', 'min:0'],
            'invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120', UploadGuard::rule(UploadGuard::DOCUMENTS)],
        ]);

        $claim = $this->claims->submitInvoice($claim, $user, $data, $request->file('invoice'));

        return response()->json(['message' => 'Invoice sent. Our finance team checks it and pays the GST into your wallet.', 'data' => $this->claims->view($claim)]);
    }

    public function invoice(Request $request, CommissionGstClaim $claim)
    {
        $this->canSee($request, $claim);
        abort_unless($claim->invoice_path && Storage::disk('local')->exists($claim->invoice_path), 404, 'No invoice uploaded.');

        return Storage::disk('local')->download($claim->invoice_path, $claim->invoice_filename ?: 'gst-invoice-'.$claim->period);
    }

    public function approve(Request $request, CommissionGstClaim $claim)
    {
        $user = $request->user();
        $this->finance($user);
        abort_unless($claim->status === CommissionGstClaim::STATUS_SUBMITTED, 422, 'Only a submitted invoice can be approved.');
        $label = 'GST on commission '.$claim->period.' for '.($claim->tenant?->name ?? 'partner #'.$claim->tenant_id).' (invoice '.$claim->invoice_number.')';
        if ($pending = $this->approvals->intercept($user, 'gst_claim', 'commission_gst_claim', $claim->id, $claim->tenant_id, (string) $claim->gst_amount, $label, [])) {
            return $pending;
        }
        $claim = $this->claims->approve($claim, $user);

        return response()->json(['message' => 'GST of '.$claim->gst_amount.' paid into the partner\'s wallet.', 'data' => $this->claims->view($claim, true)]);
    }

    public function reject(Request $request, CommissionGstClaim $claim)
    {
        $user = $request->user();
        $this->finance($user);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $claim = $this->claims->reject($claim, $user, $data['reason']);

        return response()->json(['message' => 'Turned down. The partner sees your reason and can upload a corrected invoice.', 'data' => $this->claims->view($claim, true)]);
    }

    /** True for finance; a partner sees only its own statements. */
    protected function canSee(Request $request, CommissionGstClaim $claim): bool
    {
        $user = $request->user();
        if ($this->isFinance($user)) {
            return true;
        }
        $this->partner($user);
        abort_unless((int) $claim->tenant_id === (int) $user->tenant_id, 404);

        return false;
    }
}
