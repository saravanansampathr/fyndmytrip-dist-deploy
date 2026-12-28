<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Audit\Models\AuditLog;
use App\Domains\Booking\Models\Booking;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Travellers\Models\PassportScan;
use App\Domains\Travellers\Services\PassportScanService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Optional passport upload for international flights, travel insurance and
 * visas. The device reads the passport (on-device OCR, no paid service) and
 * sends the file plus what it read; this controller re-checks the code strip,
 * stores the file encrypted and returns the details for the traveller to
 * review and correct before booking.
 *
 * Who can open a scan: the person who uploaded it (account, or the one-time
 * token a guest gets back), platform staff, and the white-label partner's
 * own admins/staff for their customers. Everyone else gets 404.
 */
class PassportScanController extends Controller
{
    use ListsRecords;

    public function __construct(private PassportScanService $scans) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.(int) config('passport.max_upload_kb')],
            'module' => ['nullable', 'in:flight,insurance,visa'],
            'ocr_text' => ['nullable', 'string', 'max:20000'],
            'travel_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $file = $request->file('file');
        $mime = $this->scans->sniffMime((string) file_get_contents($file->getRealPath(), false, null, 0, 16));
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'application/pdf'], true), 422, 'Please upload a JPG, PNG, WEBP or HEIC photo, or a PDF.');
        // Same checks as every other upload: no scripts in PDFs, no pixel bombs, virus scan when set up.
        if ($mime !== 'image/heic' && ($problem = \App\Support\Security\UploadGuard::problem($file->getRealPath(), \App\Support\Security\UploadGuard::DOCUMENTS))) {
            abort(422, $problem);
        }

        $user = $request->user('sanctum');
        $tenant = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        [$scan, $token] = $this->scans->store($file, $user, $user?->tenant_id ?? $tenant?->id, $data['module'] ?? null, $data['ocr_text'] ?? null, $data['travel_date'] ?? null);

        return response()->json(['data' => $scan->toApi(), 'token' => $token], 201);
    }

    public function show(Request $request, string $uuid)
    {
        return ['data' => $this->find($request, $uuid)->toApi()];
    }

    /** The traveller confirms (and may correct) the details before the final step. */
    public function update(Request $request, string $uuid)
    {
        $scan = $this->find($request, $uuid);
        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'passport_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 ]+$/'],
            'dob' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', 'in:male,female,other,unspecified'],
            'passport_issue_date' => ['nullable', 'date', 'before_or_equal:today'],
            'passport_expiry_date' => ['nullable', 'date'],
            'issuing_country' => ['nullable', 'string', 'size:2'],
            'nationality' => ['nullable', 'string', 'size:2'],
        ]);
        if (! empty($data['passport_issue_date']) && ! empty($data['passport_expiry_date'])) {
            abort_if($data['passport_issue_date'] >= $data['passport_expiry_date'], 422, 'The date of issue must be before the expiry date.');
        }

        return ['data' => $this->scans->confirm($scan, $data)->toApi()];
    }

    public function file(Request $request, string $uuid)
    {
        $scan = $this->find($request, $uuid);
        $bytes = $this->scans->fileContents($scan);
        abort_if($bytes === null, 404);

        $user = $request->user('sanctum');
        if ($user && (int) $scan->user_id !== (int) $user->id) {
            AuditLog::query()->create([
                'user_id' => $user->id, 'tenant_id' => $scan->tenant_id, 'action' => 'viewed', 'subject_type' => 'PassportScan',
                'subject_id' => $scan->id, 'label' => 'Passport file viewed'.($scan->booking_id ? " (booking #{$scan->booking_id})" : ''), 'ip' => $request->ip(),
            ]);
        }

        return response($bytes, 200, [
            'Content-Type' => $scan->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="passport-'.substr($scan->uuid, 0, 8).($scan->mime === 'application/pdf' ? '.pdf' : '.jpg').'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, string $uuid)
    {
        $this->scans->delete($this->find($request, $uuid));

        return response()->noContent();
    }

    /** Staff list: platform staff see all, a partner's admins/staff their own tenant. */
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(PassportScanService::isStaff($user), 403);
        $q = PassportScan::query()->latest('id');
        if (! $user->isPlatformStaff()) {
            $q->where('tenant_id', $user->tenant_id);
        }
        if ($request->filled('booking_id')) {
            $q->where('booking_id', (int) $request->input('booking_id'));
        }
        if ($request->filled('q')) {
            $ids = Booking::withoutTenantScope()->where('booking_reference', 'like', '%'.trim((string) $request->input('q')).'%')->limit(200)->pluck('id');
            $q->whereIn('booking_id', $ids);
        }
        $this->applyListFilters($q, $request, ['user' => 'user_id']);
        $page = $q->paginate($this->listPerPage($request));
        $refs = Booking::withoutTenantScope()->whereIn('id', $page->pluck('booking_id')->filter())->pluck('booking_reference', 'id');

        return [
            'data' => collect($page->items())->map(fn (PassportScan $s) => $s->toApi() + ['booking_reference' => $refs[$s->booking_id] ?? null])->values(),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                'retention' => ['unlinked_hours' => (int) config('passport.unlinked_hours'), 'days_after_travel' => (int) config('passport.days_after_travel')]],
        ];
    }

    private function find(Request $request, string $uuid): PassportScan
    {
        $scan = PassportScan::query()->where('uuid', $uuid)->first();
        $user = $request->user('sanctum');
        $token = $request->header('X-Passport-Token');
        abort_unless($scan && $this->scans->canView($scan, $user instanceof User ? $user : null, $token ? (string) $token : null), 404);

        return $scan;
    }
}
