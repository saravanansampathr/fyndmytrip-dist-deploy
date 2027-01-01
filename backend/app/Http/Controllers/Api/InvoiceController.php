<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PdfBranding;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * Platform Roadmap Phase 7's final bullet — "Invoices, generated per
 * booking, per user. Every ticketed booking generates an invoice addressed
 * to whoever is responsible for it — the agent, the B2B partner, the
 * whitelabel operator, the API caller, or the direct customer — visible
 * under that user's own login, not just to staff."
 *
 * One generic controller for all eight Product Modules, same reasoning as
 * ReportsController::bookingDetail() — Booking's docblock: "A single
 * generic booking schema serves all eight Product Modules... Module-
 * specific detail lives in the module ENUM plus the metadata JSON column,
 * not per-module table forks" — rather than adding an invoice action to
 * each of the seven existing per-module booking controllers.
 *
 * Generated on-demand (never stored), exactly like every other booking PDF
 * (ticket/voucher/policy) — no invoices table, no migration. The invoice
 * number is derived from the booking's own id rather than a counter table,
 * the same zero-migration approach booking_code itself already uses.
 *
 * Authorization mirrors MyBookingsController exactly (not the looser scope
 * the per-module ticket/voucher endpoints rely on): a customer sees only
 * their own bookings (created_by_user_id), never their tenant's other
 * customers'; everyone else sees their own tenant plus whatever sits below
 * it via TenantService::getDescendantIdsRobust(); platform staff see every
 * tenant unless they narrow with ?tenant_id=. This is what makes the
 * invoice "visible under that user's own login" a real guarantee rather
 * than an accident of the tenant global scope.
 */
class InvoiceController extends Controller
{
    /** Modules whose paid bookings end at 'confirmed' (fulfilled by ops), not 'ticketed'. */
    public const CONFIRM_ONLY_MODULES = [Booking::MODULE_HOLIDAY, Booking::MODULE_VISA];

    public function __construct(protected TenantService $tenantService)
    {
    }

    public function show(Request $request, int $booking)
    {
        $user = $request->user();

        // Deliberately not using implicit route-model binding — same
        // reasoning as ReportsController::bookingDetail(): Booking's
        // default global scope is tenant-scoped to the *acting* tenant,
        // which would 404 a platform-staff or parent-tenant viewer trying
        // to reach a booking that belongs to a tenant further down their
        // own hierarchy. Authorization below replaces the scope instead
        // of relying on it.
        $bookingModel = Booking::withoutTenantScope()
            ->with(['tenant', 'createdBy', 'statusHistory'])
            ->findOrFail($booking);

        $this->authorizeInvoiceAccess($request, $user, $bookingModel);

        if ($bookingModel->isImported()) {
            $old = $bookingModel->metadata['legacy']['invoice_number'] ?? null;

            return response()->json([
                'message' => 'This booking was made on our old website and was invoiced there'.($old ? " (invoice no. {$old})" : '').'. Please raise a support ticket if you need a copy.',
                'legacy_invoice_number' => $old,
            ], 409);
        }

        // An invoice only exists once a booking has actually been
        // ticketed — checked (and dated) from status history rather than
        // just the current status, since a later cancellation/refund
        // shouldn't erase the invoice for a booking that WAS ticketed,
        // and the invoice date must stay fixed to when that happened
        // rather than drifting to "now" on every later view.
        $ticketedAt = $bookingModel->statusHistory->firstWhere('to_status', Booking::STATUS_TICKETED)?->created_at;

        if ($ticketedAt === null && in_array($bookingModel->module, self::CONFIRM_ONLY_MODULES, true)) {
            // Packages and visas are paid -> 'confirmed' and never 'ticketed'.
            $ticketedAt = $bookingModel->statusHistory->firstWhere('to_status', Booking::STATUS_CONFIRMED)?->created_at;
        }

        if ($ticketedAt === null && $bookingModel->status === Booking::STATUS_TICKETED) {
            // No recorded transition row (older data) but the booking is
            // currently ticketed — fall back to its own updated_at rather
            // than refusing the invoice outright.
            $ticketedAt = $bookingModel->updated_at;
        }

        abort_if($ticketedAt === null, 404, 'No invoice is available for this booking yet.');

        // Same price lines as the e-ticket (App\Support\CustomerFare):
        // a direct customer sees Base Fare (our markup and its GST folded
        // in) plus the airline's tax breakup; a B2B partner also sees our
        // Convenience fee and the GST on it, to claim input tax credit.
        $issuingTenant = $bookingModel->tenant;
        [$billTo, $billToLabel] = $this->resolveBillTo($bookingModel);
        // On a partner booking the partner is the buyer (bill-to), so we
        // (the master account) are the seller: never use the partner's own
        // GSTIN as the seller's, or CGST/SGST vs IGST comes out wrong.
        $sellerReg = \App\Support\CustomerFare::isB2B($bookingModel) ? null : $issuingTenant?->business_registration_no;
        if (! \App\Domains\Booking\Services\GstService::gstin($sellerReg)) {
            $sellerReg = Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('business_registration_no');
        }
        $taxService = app(\App\Domains\Settings\Services\TaxService::class);
        [, $gst] = \App\Support\CustomerFare::splitFee($bookingModel);
        $gstRate = null;
        if (\App\Support\CustomerFare::packageGst($bookingModel) > 0) {
            $gst = \App\Support\CustomerFare::packageGst($bookingModel);
            $gstRate = (float) $bookingModel->metadata['package_gst_rate'];
        }
        $gstDetails = app(\App\Domains\Booking\Services\GstService::class)->breakdown($bookingModel->module, $gst, $sellerReg, $billTo['registration_no'] ?? null, $gstRate);

        $lineItems = [];
        foreach (\App\Support\CustomerFare::rows($bookingModel, 'Base Fare', $sellerReg, $billTo['registration_no'] ?? null) as $row) {
            if (str_starts_with($row['label'], 'TCS')) {
                $row['label'] = 'TCS on overseas tour package ('.($bookingModel->metadata['tcs_rate'] ?? '').'%)'.(! empty($bookingModel->metadata['tcs_pan']) ? ' · PAN '.$bookingModel->metadata['tcs_pan'] : '');
            }
            $lineItems[] = $row;
        }

        // The invoice number comes from the GST series (one unbroken run
        // per financial year), issued the first time it's needed.
        $document = $taxService->invoiceFor($bookingModel, \Carbon\Carbon::parse($ticketedAt));
        $creditNote = null;
        if ($request->query('document') === 'credit_note') {
            $creditNote = \App\Domains\Settings\Models\InvoiceDocument::query()
                ->where('original_invoice_id', $document->id)
                ->when($request->query('number'), fn ($q, $n) => $q->where('number', $n))
                ->latest('id')->first();
            abort_if(! $creditNote, 404, 'No credit note has been issued for this booking.');
            $cnTax = (float) $creditNote->tax_amount;
            $cnTcs = (float) $creditNote->tcs_amount;
            $lineItems = [['label' => 'Value credited'.(! empty($creditNote->details['reason']) ? ' ('.$creditNote->details['reason'].')' : ''), 'amount' => round((float) $creditNote->amount - $cnTax - $cnTcs, 2)]];
            foreach (app(\App\Domains\Booking\Services\GstService::class)->breakdown($bookingModel->module, $cnTax, $sellerReg, $billTo['registration_no'] ?? null, $gstRate)['lines'] as $line) {
                $lineItems[] = $line;
            }
            if ($cnTcs > 0) {
                $lineItems[] = ['label' => 'TCS reversed', 'amount' => $cnTcs];
            }
        }

        // Two invoices for partner bookings (agents, sub-agents, white-label,
        // API partners): ?copy=customer is what THEIR customer pays (the
        // partner's own markup and our fee folded into the fare, issued in
        // the partner's name); ?copy=partner is the partner's own invoice
        // from us with the fee, GST, commission earned and TDS.
        $copy = $creditNote ? null : $request->query('copy');
        $documentTitle = null;
        $totalLabel = null;
        $summaryRows = [];
        $footNote = null;
        if (! $creditNote && \App\Support\CustomerFare::passThrough($bookingModel) > 0) {
            // Pure agent (Rule 33, CGST Rules): the embassy / visa fee is paid on the customer's behalf.
            $footNote = \App\Support\CustomerFare::passThroughLabel($bookingModel).' is collected and paid on your behalf as a pure agent, at actual cost, and is not part of our taxable value. GST is charged on our service charge only.';
        }
        $total = $creditNote ? (float) $creditNote->amount : (float) $bookingModel->total_amount;
        $invoiceNumber = $creditNote ? $creditNote->number : $document->number;
        $brandName = $issuingTenant?->legal_name ?? $issuingTenant?->name ?? 'FyndMyTrip';
        $logo = PdfBranding::resolveLogo($issuingTenant);
        $brandTenant = $issuingTenant;
        if (in_array($copy, ['customer', 'partner'], true) && \App\Support\CustomerFare::isB2B($bookingModel)) {
            abort_if($user->role === User::ROLE_CUSTOMER, 403, 'Only the partner can download this copy.');
            $own = app(\App\Domains\Pricing\Services\OwnMarkupService::class)->forBooking($bookingModel);
            $ownAmount = (float) $own['amount'];
            $ownDiscount = (float) app(\App\Domains\Pricing\Services\OwnMarkupService::class)->discountFor($bookingModel);
            $credit = \App\Domains\Commission\Models\CommissionCredit::query()->where('booking_id', $bookingModel->id)->first();
            $commissionGross = (float) ($credit?->gross_amount ?? $credit?->amount ?? 0);
            $tdsAmount = (float) ($credit?->tds_amount ?? 0);
            $commissionNet = (float) ($credit?->amount ?? 0);

            if ($copy === 'customer') {
                // The traveller's invoice: B2C display rule — one Base Fare with
                // every markup (ours and the partner's) and our GST inside it,
                // plus the airline's own taxes. Issued by the partner.
                // The partner's discount to their customer shows on the Discount line.
                $lineItems = \App\Support\CustomerFare::travellerRows($bookingModel, 'Base Fare', true);
                $total = \App\Support\CustomerFare::travellerTotal($bookingModel);
                $lead = $bookingModel->passengers()->orderBy('id')->first();
                $billTo = [
                    'name' => $lead ? trim(($lead->name ?: trim(($lead->first_name ?? '').' '.($lead->last_name ?? '')))) : 'Traveller',
                    'email' => $bookingModel->contact_email,
                    'phone' => $bookingModel->contact_phone,
                    'address' => null,
                    'registration_no' => null,
                ];
                $billToLabel = 'Customer';
                $partnerGstin = \App\Domains\Booking\Services\GstService::gstin($issuingTenant?->business_registration_no);
                $gstDetails = ['seller_gstin' => $partnerGstin, 'buyer_gstin' => null, 'place_of_supply' => null, 'sac' => $gstDetails['sac'], 'inter_state' => false, 'lines' => []];
                $documentTitle = 'Invoice';
                // The partner's own logo only; never ours on their customer's invoice.
                $logo = $issuingTenant?->logo_url ? PdfBranding::resolveLogo($issuingTenant) : null;
                $invoiceNumber = 'CI-'.($bookingModel->booking_code ?? $bookingModel->booking_reference);
                $footNote = 'Fare includes all service charges and applicable taxes.';
            } else {
                // The partner's invoice from us: fare, airline taxes, our fee
                // with GST (input tax credit), then commission and TDS.
                $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
                $brandTenant = $master ?? $issuingTenant;
                $brandName = $master?->legal_name ?? $master?->name ?? 'FyndMyTrip';
                $logo = PdfBranding::resolveLogo($brandTenant);
                $documentTitle = 'Partner Invoice';
                $totalLabel = 'Total Amount (amount payable)';
                $tdsRate = $credit?->tds_rate;
                $summaryRows = [
                    ['label' => 'Commission earned', 'amount' => $commissionGross],
                    ['label' => 'Less TDS u/s 194H'.($tdsRate ? ' @ '.rtrim(rtrim(number_format((float) $tdsRate, 2), '0'), '.').'%' : '').($credit?->pan ? ' (PAN '.$credit->pan.')' : ''), 'amount' => -$tdsAmount],
                    ['label' => 'Net commission credited to your wallet', 'amount' => $commissionNet],
                    ['label' => 'Your net cost for this booking', 'amount' => round((float) $bookingModel->total_amount - $commissionNet, 2), 'strong' => true],
                    ['label' => 'Your markup to the customer', 'amount' => $ownAmount],
                    ...($ownDiscount > 0 ? [['label' => 'Less your discount to the customer', 'amount' => -$ownDiscount]] : []),
                    ['label' => 'Customer invoice total', 'amount' => \App\Support\CustomerFare::travellerTotal($bookingModel)],
                    ['label' => 'Your earning on this booking (markup + net commission)', 'amount' => round($ownAmount - $ownDiscount + $commissionNet, 2), 'strong' => true],
                ];
                $footNote = $credit ? null : 'No commission has been credited for this booking yet (it is credited when the booking is ticketed and a commission rule applies).';
            }
        }

        $pdf = Pdf::loadView('pdf.invoice', [
            'booking' => $bookingModel,
            'invoiceNumber' => $invoiceNumber,
            'documentTitle' => $documentTitle,
            'totalLabel' => $totalLabel,
            'summaryRows' => $summaryRows,
            'footNote' => $footNote,
            // The customer copy is the partner's document: no FyndMyTrip contact fallbacks.
            'partnerIssued' => $documentTitle === 'Invoice',
            'invoiceDate' => ($creditNote ? $creditNote->issued_at : $document->issued_at)->format('d M Y'),
            'creditNote' => $creditNote,
            'originalInvoiceNumber' => $document->number,
            'brandName' => $brandName,
            'logo' => $logo,
            'tenant' => $brandTenant,
            'socialLinks' => PdfBranding::socialLinks($issuingTenant),
            'qrDataUri' => PdfBranding::qrDataUri($issuingTenant),
            'playStoreUrl' => PdfBranding::appLinks($issuingTenant)['play_store_url'],
            'appStoreUrl' => PdfBranding::appLinks($issuingTenant)['app_store_url'],
            'generatedAt' => now()->format('d M Y, h:i A'),
            'billTo' => $billTo,
            'billToLabel' => $billToLabel,
            'gst' => $gstDetails,
            'lineItems' => $lineItems,
            'total' => $total,
            // Paid by card in the customer's own currency: show what was charged.
            'foreignCharge' => \App\Domains\Payments\Models\PaymentTransaction::query()
                ->where('booking_id', $bookingModel->id)->where('status', 'success')
                ->whereNotNull('charge_currency')->where('charge_currency', '!=', $bookingModel->currency)
                ->latest('id')->first(),
        ])->setPaper('a4');

        $filename = ($bookingModel->booking_code ?? $bookingModel->booking_reference).($creditNote ? '-credit-note.pdf' : ($documentTitle === 'Partner Invoice' ? '-partner-invoice.pdf' : ($documentTitle === 'Invoice' ? '-customer-invoice.pdf' : '-invoice.pdf')));

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /** Mirrors MyBookingsController::index()'s exact scoping rule. */
    protected function authorizeInvoiceAccess(Request $request, User $user, Booking $booking): void
    {
        if ($user->role === User::ROLE_CUSTOMER) {
            abort_unless($booking->created_by_user_id === $user->id, 403, 'That invoice is not available under your account.');

            return;
        }

        $requestedTenantId = $request->filled('tenant_id') ? $request->integer('tenant_id') : null;

        if ($user->isPlatformStaff()) {
            if ($requestedTenantId === null) {
                return;
            }

            $tenant = Tenant::query()->findOrFail($requestedTenantId);
            $tenantIds = $this->tenantService->getDescendantIdsRobust($tenant);
        } else {
            $ownTenant = Tenant::query()->findOrFail($user->tenant_id);
            $tenantIds = $this->tenantService->getDescendantIdsRobust($ownTenant);
        }

        abort_unless(in_array($booking->tenant_id, $tenantIds, true), 403, 'That invoice is outside your account scope.');
    }

    /**
     * Who this invoice is addressed to — the roadmap bullet's own wording:
     * "the agent, the B2B partner, the whitelabel operator, the API
     * caller, or the direct customer". Booking::channel (snapshotted at
     * creation from the booking tenant's Tenant::type) already carries
     * exactly this distinction: CHANNEL_DIRECT bills the individual
     * customer who bought it; every other channel bills the booking's own
     * tenant — the agent/sub-agent/white-label/API-partner entity that
     * actually stands between the platform and the traveller.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    protected function resolveBillTo(Booking $booking): array
    {
        if ($booking->channel === Booking::CHANNEL_DIRECT || $booking->channel === null) {
            $customer = $booking->createdBy;

            return [[
                'name' => $customer?->name ?? 'Guest customer',
                'email' => $booking->contact_email ?? $customer?->email,
                'phone' => $booking->contact_phone ?? $customer?->phone,
                'address' => null,
                'registration_no' => null,
            ], 'Customer'];
        }

        $tenant = $booking->tenant;

        $channelLabels = [
            Booking::CHANNEL_AGENT => 'Agent',
            Booking::CHANNEL_SUB_AGENT => 'Sub-agent',
            Booking::CHANNEL_WHITE_LABEL => 'White-label operator',
            Booking::CHANNEL_API_PARTNER => 'API partner',
        ];

        return [[
            'name' => $tenant?->legal_name ?? $tenant?->name ?? 'Partner account',
            'email' => $tenant?->support_email,
            'phone' => $tenant?->support_phone,
            'address' => $tenant?->business_address,
            'registration_no' => $tenant?->business_registration_no,
        ], $channelLabels[$booking->channel] ?? 'Partner'];
    }
}
