<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\UploadGuard;

use App\Domains\Approvals\Services\MoneyApprovalService;
use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Payments\Models\OfflinePaymentAttachment;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Payments\Services\OfflinePaymentService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Http\Resources\OfflinePaymentRequestResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * "Capture offline payment request from partners, Agents, API, Whitelable
 * ... After making payment they will request in their login with mode of
 * payment, Amount, Date of transaction, Transaction ref num and remarks,
 * Attachments, So it will come as pending in our account in crm we will
 * verify and approve or reject." See OfflinePaymentRequest/Service.
 */
class OfflinePaymentController extends Controller
{
    use ListsRecords;

    public function __construct(
        protected OfflinePaymentService $offlinePaymentService,
        protected TenantService $tenantService,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $this->authorizeView($user);

        $canReview = $user->hasPermission('payments.offline.review');
        $tenantIds = $canReview ? $this->resolveTenantIds($request, $user) : null;

        // withoutTenantScope() because OfflinePaymentRequest carries
        // BelongsToTenant — a reviewer who isn't platform staff (now
        // includes Partner Admin) is NOT bypassed by ResolveTenant
        // middleware, so the model's own global scope would silently pin
        // every query to their exact tenant_id and the whereIn() below
        // could never widen it back out to their descendant tenants.
        // Mirrors MyBookingsController::index()'s identical fix for Booking,
        // which carries the same trait.
        $query = OfflinePaymentRequest::withoutTenantScope()
            ->when($tenantIds !== null, fn ($q) => $q->whereIn('tenant_id', $tenantIds))
            // A submitter without review rights only ever sees their own
            // claims — reviewers (staff, and now partner_admin within their
            // own hierarchy) see the tenant scope resolved above, same
            // visibility model as SupportTicketController.
            ->when(! $canReview, fn ($q) => $q->where('requested_by_user_id', $user->id))
            ->when($request->filled('payment_mode'), fn ($q) => $q->where('payment_mode', $request->string('payment_mode')))
            ->with(['requestedBy:id,name,email', 'reviewedBy:id,name', 'attachments'])
            ->orderByDesc('created_at');
        $this->applyListFilters($query, $request, ['user' => 'requested_by_user_id', 'search' => ['transaction_ref_number', 'remarks', 'payment_mode', 'requestedBy.name', 'requestedBy.email']]);

        $requests = $query->paginate($this->listPerPage($request));

        return OfflinePaymentRequestResource::collection($requests);
    }

    /**
     * What the deposit form offers: the payment types and FyndMyTrip's own bank
     * accounts the partner may have paid into (Partner finance settings →
     * Our bank accounts). Never any secret: only the labels staff typed.
     */
    public function formOptions(Request $request)
    {
        $this->authorizeView($request->user());

        return response()->json(['data' => [
            'modes' => OfflinePaymentRequest::MODES,
            'our_bank_accounts' => array_values(array_filter((array) app(\App\Domains\Settings\Services\SettingsService::class)->value('finance', 'our_bank_accounts', []), 'is_string')),
        ]]);
    }

    public function show(Request $request, int $offlinePayment)
    {
        $offlinePaymentModel = $this->resolveForAccess($request, $request->user(), $offlinePayment);

        return new OfflinePaymentRequestResource($offlinePaymentModel->load(['requestedBy:id,name,email', 'reviewedBy:id,name', 'attachments']));
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('payments.offline.submit'), 403, 'Missing required permission: payments.offline.submit');

        $data = $request->validate([
            'payment_mode' => ['required', Rule::in(OfflinePaymentRequest::MODES)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'transaction_date' => ['required', 'date', 'before_or_equal:today'],
            'transaction_ref_number' => ['required', 'string', 'max:100'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            // Fuller deposit form (Dec 31 2026, gaps-1), like TripJack's deposit request.
            'bank_name' => ['nullable', 'string', 'max:80'],
            'branch' => ['nullable', 'string', 'max:80'],
            'our_bank_account' => ['nullable', 'string', 'max:80'],
            'cheque_number' => [Rule::requiredIf(fn () => $request->input('payment_mode') === OfflinePaymentRequest::MODE_CHEQUE), 'nullable', 'string', 'max:20'],
            'cheque_date' => [Rule::requiredIf(fn () => $request->input('payment_mode') === OfflinePaymentRequest::MODE_CHEQUE), 'nullable', 'date'],
            'card_last4' => [Rule::requiredIf(fn () => $request->input('payment_mode') === OfflinePaymentRequest::MODE_CARD), 'nullable', 'digits:4'],
            'booking_reference' => ['nullable', 'string', 'max:40'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:5120', UploadGuard::rule(UploadGuard::DOCUMENTS)], // 5MB each
        ]);

        $wallet = Wallet::query()->firstOrCreate([
            'tenant_id' => $user->tenant_id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $user->id,
        ]);

        $offlinePayment = $this->offlinePaymentService->submit($user, $wallet, $data, $request->file('attachments', []));

        return new OfflinePaymentRequestResource($offlinePayment);
    }

    public function approve(Request $request, int $offlinePayment)
    {
        $offlinePaymentModel = $this->resolveForReview($request, $request->user(), $offlinePayment);
        abort_unless($offlinePaymentModel->isPending(), 422, 'This request has already been reviewed.');

        $label = 'Deposit '.$offlinePaymentModel->payment_mode.' ref '.$offlinePaymentModel->transaction_ref_number.' into wallet #'.$offlinePaymentModel->wallet_id;
        if ($pending = app(MoneyApprovalService::class)->intercept($request->user(), 'wallet_deposit', 'offline_payment', $offlinePaymentModel->id,
            $offlinePaymentModel->tenant_id, (string) $offlinePaymentModel->amount, $label, [])) {
            return $pending;
        }

        $offlinePaymentModel = $this->offlinePaymentService->approve($offlinePaymentModel, $request->user());

        return new OfflinePaymentRequestResource($offlinePaymentModel->load(['requestedBy:id,name,email', 'reviewedBy:id,name']));
    }

    public function reject(Request $request, int $offlinePayment)
    {
        $offlinePaymentModel = $this->resolveForReview($request, $request->user(), $offlinePayment);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $offlinePaymentModel = $this->offlinePaymentService->reject($offlinePaymentModel, $request->user(), $data['reason']);

        return new OfflinePaymentRequestResource($offlinePaymentModel->load(['requestedBy:id,name,email', 'reviewedBy:id,name']));
    }

    public function downloadAttachment(Request $request, int $offlinePayment, int $attachment)
    {
        $offlinePaymentModel = $this->resolveForAccess($request, $request->user(), $offlinePayment);

        $attachmentModel = OfflinePaymentAttachment::query()->findOrFail($attachment);
        abort_unless($attachmentModel->offline_payment_request_id === $offlinePaymentModel->id, 404);

        abort_unless(Storage::disk('local')->exists($attachmentModel->disk_path), 404, 'Attachment file is missing.');

        return Storage::disk('local')->download($attachmentModel->disk_path, $attachmentModel->original_filename);
    }

    protected function authorizeView(User $user): void
    {
        abort_unless(
            $user->hasPermission('payments.offline.submit') || $user->hasPermission('payments.offline.review'),
            403,
            'Missing required permission: payments.offline.submit or payments.offline.review',
        );
    }

    /**
     * Resolves a single request for read access: the submitter can always
     * see their own; anyone else needs payments.offline.review AND the
     * request's tenant to fall inside their own hierarchy (unrestricted for
     * platform staff — see resolveTenantIds()).
     */
    protected function resolveForAccess(Request $request, User $user, int $id): OfflinePaymentRequest
    {
        $offlinePayment = OfflinePaymentRequest::withoutTenantScope()->findOrFail($id);

        if ($offlinePayment->requested_by_user_id === $user->id) {
            return $offlinePayment;
        }

        abort_unless($user->hasPermission('payments.offline.review'), 403, 'Missing required permission: payments.offline.review');
        $this->assertWithinReviewScope($request, $user, $offlinePayment);

        return $offlinePayment;
    }

    /** Resolves a single request for approve/reject: review permission is mandatory, no submitter-owns-it exception. */
    protected function resolveForReview(Request $request, User $user, int $id): OfflinePaymentRequest
    {
        abort_unless($user->hasPermission('payments.offline.review'), 403, 'Missing required permission: payments.offline.review');

        $offlinePayment = OfflinePaymentRequest::withoutTenantScope()->findOrFail($id);
        $this->assertWithinReviewScope($request, $user, $offlinePayment);

        // Approving puts real spending money in a wallet, and wallet money
        // buys tickets that FyndMyTrip pays the airline/hotel for. So only
        // FyndMyTrip's own finance team (who can see the money arrive in
        // our bank) approves, and nobody ever approves their own request.
        // A partner or agent with the review right could otherwise submit
        // a deposit for itself (or its agents) and approve it: free money.
        abort_if((int) $offlinePayment->requested_by_user_id === (int) $user->id, 403, 'You cannot review your own payment request.');
        abort_unless($user->isPlatformStaff(), 403, 'Offline payments are verified and approved by the FyndMyTrip finance team.');

        return $offlinePayment;
    }

    /**
     * "Approving claims from their own Agents/Sub-Agents" — a reviewer who
     * isn't platform staff (e.g. Partner Admin) may only act on requests
     * whose tenant sits inside their own tenant's descendant hierarchy,
     * never another Whitelabel's.
     */
    protected function assertWithinReviewScope(Request $request, User $user, OfflinePaymentRequest $offlinePayment): void
    {
        $tenantIds = $this->resolveTenantIds($request, $user);

        abort_unless($tenantIds === null || in_array($offlinePayment->tenant_id, $tenantIds, true), 403, 'That request is outside your scope.');
    }

    /** Same hierarchy-scoping pattern as SupportTicketController::resolveTenantIds(). */
    protected function resolveTenantIds(Request $request, User $user): ?array
    {
        $requestedTenantId = $request->filled('tenant_id') ? $request->integer('tenant_id') : null;

        if ($user->isPlatformStaff()) {
            if ($requestedTenantId === null) {
                return null;
            }

            $tenant = Tenant::query()->findOrFail($requestedTenantId);

            return $this->tenantService->getDescendantIdsRobust($tenant);
        }

        $ownTenant = Tenant::query()->findOrFail($user->tenant_id);

        return $this->tenantService->getDescendantIdsRobust($ownTenant);
    }
}
