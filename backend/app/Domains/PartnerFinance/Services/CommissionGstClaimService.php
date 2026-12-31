<?php

namespace App\Domains\PartnerFinance\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\GstService;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\PartnerFinance\Models\CommissionGstClaim;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Claim GST" on commission (gap 29 of the TripJack comparison).
 *
 * A GST-registered agent that earns commission from FyndMyTrip is giving
 * FyndMyTrip a service, so it raises a GST invoice on FyndMyTrip for that
 * commission. Each month this service lists, per partner with a valid GSTIN,
 * the commission (gross, before TDS) credited in that month, less commission
 * taken back in that month on earlier months' bookings, and the GST on it
 * (IGST, or CGST + SGST when the partner is in our home state). The partner
 * uploads its invoice; finance checks it; approving pays the GST into the
 * partner's wallet (money approvals apply, kind gst_claim).
 *
 * Everything is off until Partner finance settings → GST on commission is
 * switched on (the treatment is for the CA to confirm).
 */
class CommissionGstClaimService
{
    public function __construct(protected SettingsService $settings, protected WalletService $wallets, protected TaxService $tax) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->value('finance', 'commission_gst_claim.enabled', false);
    }

    public function rate(): float
    {
        return (float) $this->settings->value('finance', 'commission_gst_claim.rate', 18);
    }

    public function ourGstin(): ?string
    {
        return GstService::gstin(Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('business_registration_no'));
    }

    /**
     * Builds (or refreshes) the open statements for one month. A statement that the
     * partner already submitted, or that was approved, is never changed.
     *
     * @return int how many statements were written
     */
    public function buildMonth(string $period): int
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $rate = $this->rate();
        $ours = $this->ourGstin();
        $made = 0;

        // Commission credited this month, per partner.
        $credits = CommissionCredit::query()->whereBetween('commission_credits.created_at', [$start, $end])
            ->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->get(['commission_credits.*', 'bookings.tenant_id as partner_tenant_id', 'bookings.metadata as booking_metadata']);
        // Commission taken back this month on bookings credited in an earlier month.
        $reversals = CommissionCredit::query()->whereBetween('commission_credits.reversed_at', [$start, $end])
            ->where('commission_credits.created_at', '<', $start)
            ->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->get(['commission_credits.*', 'bookings.tenant_id as partner_tenant_id']);

        $tenantIds = $credits->pluck('partner_tenant_id')->merge($reversals->pluck('partner_tenant_id'))->unique()->filter();
        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            $gstin = GstService::gstin($tenant->business_registration_no);
            if (! $gstin) {
                continue; // not GST-registered: nothing to claim
            }
            $mine = $credits->where('partner_tenant_id', $tenant->id);
            $commission = $mine->reduce(fn (BigDecimal $c, $r) => $c->plus($this->grossStillOwed($r)), BigDecimal::zero());
            $adjust = $reversals->where('partner_tenant_id', $tenant->id)
                ->reduce(fn (BigDecimal $c, $r) => $c->plus((string) ($r->gross_amount ?? $r->amount)), BigDecimal::zero());
            $taxable = $commission->minus($adjust);
            if ($taxable->isNegative()) {
                $taxable = BigDecimal::zero();
            }
            $gst = $taxable->multipliedBy((string) $rate)->dividedBy(100, 2, RoundingMode::HALF_UP);
            $inter = $ours === null ? substr($gstin, 0, 2) !== $this->tax->homeState() : substr($gstin, 0, 2) !== substr($ours, 0, 2);
            $half = $gst->dividedBy(2, 2, RoundingMode::HALF_UP);

            $claim = CommissionGstClaim::query()->firstOrNew(['tenant_id' => $tenant->id, 'period' => $period]);
            if ($claim->exists && ! in_array($claim->status, [CommissionGstClaim::STATUS_OPEN, CommissionGstClaim::STATUS_REJECTED], true)) {
                continue;
            }
            $claim->fill([
                'booking_count' => $mine->count(),
                'commission_amount' => (string) $commission->toScale(2),
                'adjustment_amount' => (string) $adjust->toScale(2),
                'taxable_value' => (string) $taxable->toScale(2),
                'gst_rate' => $rate,
                'igst_amount' => $inter ? (string) $gst : '0.00',
                'cgst_amount' => $inter ? '0.00' : (string) $half,
                'sgst_amount' => $inter ? '0.00' : (string) $gst->minus($half),
                'gst_amount' => (string) $gst,
                'partner_gstin' => $gstin,
                'our_gstin' => $ours,
                'status' => $claim->status ?: CommissionGstClaim::STATUS_OPEN,
            ])->save();
            $made++;
        }

        return $made;
    }

    /** Gross commission still standing on one credit (less what was taken back). */
    protected function grossStillOwed($credit): BigDecimal
    {
        $gross = BigDecimal::of((string) ($credit->gross_amount ?? $credit->amount));
        $net = BigDecimal::of((string) $credit->amount);
        if ($credit->reversed_at) {
            return BigDecimal::zero();
        }
        $meta = is_array($credit->booking_metadata) ? $credit->booking_metadata : (json_decode((string) $credit->booking_metadata, true) ?: []);
        $partial = BigDecimal::of((string) ($meta['commission_reversed_partial'] ?? '0'));
        if ($partial->isGreaterThan(0) && $net->isGreaterThan(0)) {
            // Travellers cancelled on their own: the same share of the gross goes.
            $gross = $gross->minus($gross->multipliedBy($partial)->dividedBy($net, 2, RoundingMode::HALF_UP));
        }

        return $gross->isNegative() ? BigDecimal::zero() : $gross;
    }

    /** The partner's own invoice for the claim. */
    public function submitInvoice(CommissionGstClaim $claim, User $by, array $data, UploadedFile $file): CommissionGstClaim
    {
        abort_unless($claim->acceptsInvoice(), 422, 'This statement is already with our finance team.');
        abort_if((float) $claim->gst_amount <= 0, 422, 'There is no GST to claim for this month.');
        abort_unless(bccomp((string) $data['gst_amount'], (string) $claim->gst_amount, 2) === 0, 422,
            'The GST on your invoice must match the statement: '.$claim->gst_amount.'. If you think the statement is wrong, raise a support ticket.');
        abort_if(CommissionGstClaim::query()->where('tenant_id', $claim->tenant_id)->where('id', '!=', $claim->id)
            ->whereRaw('UPPER(invoice_number) = ?', [strtoupper($data['invoice_number'])])->whereIn('status', [CommissionGstClaim::STATUS_SUBMITTED, CommissionGstClaim::STATUS_APPROVED])->exists(), 422,
            'You have already used this invoice number for another month.');

        $file = \App\Support\Security\UploadGuard::clean($file);
        $path = $file->storeAs("gst-claims/{$claim->tenant_id}", Str::uuid().'.'.($file->guessExtension() ?: 'bin'), 'local');
        if ($claim->invoice_path && $claim->invoice_path !== $path) {
            Storage::disk('local')->delete($claim->invoice_path);
        }
        $claim->update([
            'invoice_number' => strtoupper(trim($data['invoice_number'])), 'invoice_date' => $data['invoice_date'],
            'invoice_path' => $path, 'invoice_filename' => mb_substr($file->getClientOriginalName(), 0, 200),
            'status' => CommissionGstClaim::STATUS_SUBMITTED, 'submitted_at' => now(), 'submitted_by_user_id' => $by->id,
            'rejection_reason' => null,
        ]);

        return $claim->fresh();
    }

    /** Pays the GST into the partner's commission wallet. Called directly or from money approvals. */
    public function approve(CommissionGstClaim $claim, User $by): CommissionGstClaim
    {
        return DB::transaction(function () use ($claim, $by) {
            $c = CommissionGstClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            abort_unless($c->status === CommissionGstClaim::STATUS_SUBMITTED, 422, 'Only a submitted invoice can be approved.');
            $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $c->tenant_id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $c->tenant_id]);
            $entry = $this->wallets->credit($wallet, (string) $c->gst_amount, WalletLedgerEntry::REF_GST_CLAIM, $c->id,
                "GST on commission for {$c->period} (your invoice {$c->invoice_number})", $by->id);
            $c->update(['status' => CommissionGstClaim::STATUS_APPROVED, 'reviewed_by_user_id' => $by->id, 'reviewed_at' => now(),
                'wallet_ledger_entry_id' => $entry->id, 'paid_at' => now()]);

            return $c->fresh();
        });
    }

    public function reject(CommissionGstClaim $claim, User $by, string $reason): CommissionGstClaim
    {
        abort_unless($claim->status === CommissionGstClaim::STATUS_SUBMITTED, 422, 'Only a submitted invoice can be turned down.');
        $claim->update(['status' => CommissionGstClaim::STATUS_REJECTED, 'reviewed_by_user_id' => $by->id, 'reviewed_at' => now(),
            'rejection_reason' => mb_substr($reason, 0, 255)]);

        return $claim->fresh();
    }

    /** Bookings behind one statement, for the partner to check against its books. */
    public function lines(CommissionGstClaim $claim): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $claim->period.'-01')->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $rows = CommissionCredit::query()->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->where('bookings.tenant_id', $claim->tenant_id)
            ->where(fn ($q) => $q->whereBetween('commission_credits.created_at', [$start, $end])
                ->orWhere(fn ($r) => $r->whereBetween('commission_credits.reversed_at', [$start, $end])->where('commission_credits.created_at', '<', $start)))
            ->orderBy('commission_credits.created_at')
            ->get(['commission_credits.*', 'bookings.booking_reference', 'bookings.booking_code', 'bookings.module', 'bookings.metadata as booking_metadata']);

        return $rows->map(function ($r) use ($start) {
            $earlier = Carbon::parse($r->created_at)->lt($start);

            return [
                'booking' => $r->booking_code ?: $r->booking_reference,
                'module' => $r->module,
                'credited_on' => Carbon::parse($r->created_at)->toDateString(),
                'commission' => $earlier ? 0.0 : (float) (string) $this->grossStillOwed($r),
                'taken_back' => $earlier ? (float) ($r->gross_amount ?? $r->amount) : 0.0,
                'tds' => $earlier ? 0.0 : (float) $r->tds_amount,
            ];
        })->all();
    }

    public function view(CommissionGstClaim $c, bool $staff = false): array
    {
        return [
            'id' => $c->id, 'tenant_id' => $c->tenant_id, 'partner' => $c->relationLoaded('tenant') ? $c->tenant?->name : null,
            'period' => $c->period, 'month' => Carbon::createFromFormat('Y-m-d', $c->period.'-01')->format('M Y'),
            'booking_count' => $c->booking_count, 'commission_amount' => (string) $c->commission_amount,
            'adjustment_amount' => (string) $c->adjustment_amount, 'taxable_value' => (string) $c->taxable_value,
            'gst_rate' => (float) $c->gst_rate, 'igst_amount' => (string) $c->igst_amount, 'cgst_amount' => (string) $c->cgst_amount,
            'sgst_amount' => (string) $c->sgst_amount, 'gst_amount' => (string) $c->gst_amount,
            'partner_gstin' => $c->partner_gstin, 'our_gstin' => $c->our_gstin, 'status' => $c->status,
            'invoice_number' => $c->invoice_number, 'invoice_date' => $c->invoice_date?->toDateString(),
            'has_invoice' => (bool) $c->invoice_path, 'submitted_at' => $c->submitted_at?->toIso8601String(),
            'reviewed_at' => $c->reviewed_at?->toIso8601String(), 'rejection_reason' => $c->rejection_reason,
            'paid_at' => $c->paid_at?->toIso8601String(),
            'reviewed_by' => $staff && $c->relationLoaded('reviewedBy') ? $c->reviewedBy?->name : null,
        ];
    }
}
