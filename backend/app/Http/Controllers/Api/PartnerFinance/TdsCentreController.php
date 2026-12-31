<?php

namespace App\Http\Controllers\Api\PartnerFinance;

use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\PartnerFinance\Models\TdsCertificate;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\Security\UploadGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * TDS centre, page /tds-centre (gaps-1).
 *
 * Partner:  GET /tds-centre?financial_year=2026-27   commission, TDS and paid per quarter, with its certificate
 *           GET /tds-centre?financial_year=…&quarter=Q3&format=csv   the bookings behind one quarter
 * Finance:  GET /tds-centre/partners?financial_year=…&quarter=Q3   every partner with TDS in the quarter, certificate or not
 *           POST /tds-centre/certificates                          upload one partner's certificate (replaces an earlier one)
 * Both:     GET /tds-centre/certificates/{certificate}            the certificate file
 *
 * The TDS itself comes from commission_credits (CommissionService::tdsFor). Certificates are
 * Form 16A, or Form 131 under the Income-tax Act 2025, downloaded from TRACES by finance.
 */
class TdsCentreController extends Controller
{
    use Concerns;

    public function index(Request $request)
    {
        $user = $request->user();
        $this->partner($user);
        $data = $request->validate([
            'financial_year' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'quarter' => ['nullable', 'in:Q1,Q2,Q3,Q4'],
            'format' => ['nullable', 'in:json,csv'],
        ]);
        $fy = $data['financial_year'] ?? TaxService::financialYear(now());

        if (($data['format'] ?? null) === 'csv' && ! empty($data['quarter'])) {
            [$from, $to] = self::quarterRange($fy, $data['quarter']);

            return $this->csvResponse("tds-{$fy}-{$data['quarter']}.csv", $this->lines($user->tenant_id, $from, $to));
        }

        $certs = TdsCertificate::query()->where('tenant_id', $user->tenant_id)->where('financial_year', $fy)->get()->keyBy('quarter');
        $quarters = collect(TdsCertificate::QUARTERS)->map(function ($q) use ($fy, $user, $certs) {
            [$from, $to] = self::quarterRange($fy, $q);
            $t = $this->totals($user->tenant_id, $from, $to);
            $c = $certs->get($q);

            return ['quarter' => $q, 'from' => $from->toDateString(), 'to' => $to->toDateString()] + $t + [
                'certificate' => $c ? ['id' => $c->id, 'form' => $c->form, 'number' => $c->certificate_number, 'uploaded_at' => $c->created_at?->toIso8601String()] : null,
                'certificate_due' => self::certificateDue($fy, $q),
            ];
        });

        return response()->json(['data' => $quarters, 'meta' => [
            'financial_year' => $fy, 'pan' => $user->tenant?->pan, 'tds' => app(\App\Domains\Settings\Services\SettingsService::class)->value('tax', 'tds', []),
        ]]);
    }

    public function partners(Request $request)
    {
        $this->finance($request->user());
        $data = $request->validate([
            'financial_year' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'quarter' => ['required', 'in:Q1,Q2,Q3,Q4'],
        ]);
        [$from, $to] = self::quarterRange($data['financial_year'], $data['quarter']);
        $byTenant = CommissionCredit::query()->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->whereBetween('commission_credits.created_at', [$from, $to])->where('commission_credits.tds_amount', '>', 0)
            ->selectRaw('bookings.tenant_id as tid, SUM(commission_credits.tds_amount) as tds, SUM(COALESCE(commission_credits.gross_amount, commission_credits.amount)) as gross, MAX(commission_credits.pan) as pan')
            ->groupBy('bookings.tenant_id')->get();
        $tenants = Tenant::query()->whereIn('id', $byTenant->pluck('tid'))->get(['id', 'name', 'pan'])->keyBy('id');
        $certs = TdsCertificate::query()->whereIn('tenant_id', $byTenant->pluck('tid'))->where('financial_year', $data['financial_year'])
            ->where('quarter', $data['quarter'])->get()->keyBy('tenant_id');

        return response()->json(['data' => $byTenant->map(fn ($r) => [
            'tenant_id' => (int) $r->tid, 'partner' => $tenants->get($r->tid)?->name, 'pan' => $r->pan ?: $tenants->get($r->tid)?->pan,
            'commission' => round((float) $r->gross, 2), 'tds' => round((float) $r->tds, 2),
            'certificate' => ($c = $certs->get($r->tid)) ? ['id' => $c->id, 'form' => $c->form, 'number' => $c->certificate_number, 'downloaded_at' => $c->downloaded_at?->toIso8601String()] : null,
        ])->values(), 'meta' => ['certificate_due' => self::certificateDue($data['financial_year'], $data['quarter'])]]);
    }

    public function upload(Request $request)
    {
        $user = $request->user();
        $this->finance($user);
        $data = $request->validate([
            'tenant_id' => ['required', 'integer', 'exists:tenants,id'],
            'financial_year' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'quarter' => ['required', 'in:Q1,Q2,Q3,Q4'],
            'form' => ['required', 'in:16A,131'],
            'certificate_number' => ['nullable', 'string', 'max:40'],
            'tds_amount' => ['nullable', 'numeric', 'min:0'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:5120', UploadGuard::rule(UploadGuard::DOCUMENTS)],
        ]);
        $file = UploadGuard::clean($request->file('file'));
        $path = $file->storeAs("tds-certificates/{$data['tenant_id']}", Str::uuid().'.pdf', 'local');
        $old = TdsCertificate::query()->where('tenant_id', $data['tenant_id'])->where('financial_year', $data['financial_year'])->where('quarter', $data['quarter'])->first();
        if ($old) {
            Storage::disk('local')->delete($old->file_path);
        }
        $cert = TdsCertificate::query()->updateOrCreate(
            ['tenant_id' => $data['tenant_id'], 'financial_year' => $data['financial_year'], 'quarter' => $data['quarter']],
            ['form' => $data['form'], 'certificate_number' => $data['certificate_number'] ?? null, 'tds_amount' => $data['tds_amount'] ?? null,
                'file_path' => $path, 'original_filename' => mb_substr($file->getClientOriginalName(), 0, 200), 'uploaded_by_user_id' => $user->id, 'downloaded_at' => null],
        );

        return response()->json(['message' => 'Certificate saved. The partner can download it from its TDS centre.', 'data' => ['id' => $cert->id]]);
    }

    public function download(Request $request, TdsCertificate $certificate)
    {
        $user = $request->user();
        if (! $this->isFinance($user)) {
            $this->partner($user);
            abort_unless((int) $certificate->tenant_id === (int) $user->tenant_id, 404);
            $certificate->forceFill(['downloaded_at' => $certificate->downloaded_at ?? now()])->save();
        }
        abort_unless(Storage::disk('local')->exists($certificate->file_path), 404, 'The file is missing.');

        return Storage::disk('local')->download($certificate->file_path, "TDS-certificate-{$certificate->financial_year}-{$certificate->quarter}.pdf");
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public static function quarterRange(string $fy, string $quarter): array
    {
        $start = (int) substr($fy, 0, 4);
        $first = match ($quarter) {
            'Q1' => Carbon::create($start, 4, 1),
            'Q2' => Carbon::create($start, 7, 1),
            'Q3' => Carbon::create($start, 10, 1),
            default => Carbon::create($start + 1, 1, 1),
        };

        return [$first->copy()->startOfDay(), $first->copy()->addMonths(2)->endOfMonth()];
    }

    /** TRACES makes the certificate available 15 days after the quarterly TDS return is due. */
    public static function certificateDue(string $fy, string $quarter): string
    {
        $start = (int) substr($fy, 0, 4);

        return match ($quarter) {
            'Q1' => "{$start}-08-15",
            'Q2' => "{$start}-11-15",
            'Q3' => ($start + 1).'-02-15',
            default => ($start + 1).'-06-15',
        };
    }

    protected function totals(int $tenantId, Carbon $from, Carbon $to): array
    {
        $r = CommissionCredit::query()->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->where('bookings.tenant_id', $tenantId)->whereBetween('commission_credits.created_at', [$from, $to])
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(COALESCE(commission_credits.gross_amount, commission_credits.amount)),0) as gross, COALESCE(SUM(commission_credits.tds_amount),0) as tds, COALESCE(SUM(commission_credits.amount),0) as net')
            ->first();

        return ['bookings' => (int) $r->n, 'commission' => round((float) $r->gross, 2), 'tds' => round((float) $r->tds, 2), 'paid_to_wallet' => round((float) $r->net, 2)];
    }

    protected function lines(int $tenantId, Carbon $from, Carbon $to)
    {
        return CommissionCredit::query()->join('bookings', 'bookings.id', '=', 'commission_credits.booking_id')
            ->where('bookings.tenant_id', $tenantId)->whereBetween('commission_credits.created_at', [$from, $to])
            ->orderBy('commission_credits.created_at')
            ->get(['commission_credits.*', 'bookings.booking_code', 'bookings.booking_reference'])
            ->map(fn ($c) => [
                'date' => Carbon::parse($c->created_at)->toDateString(), 'booking' => $c->booking_code ?: $c->booking_reference,
                'commission' => round((float) ($c->gross_amount ?? $c->amount), 2), 'tds_rate' => (float) $c->tds_rate,
                'tds' => round((float) $c->tds_amount, 2), 'paid_to_wallet' => round((float) $c->amount, 2), 'pan' => $c->pan,
            ]);
    }
}
