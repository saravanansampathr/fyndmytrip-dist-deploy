<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\SafeFile;
use App\Support\Security\UploadGuard;
use Illuminate\Support\Str;
use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Cms\Models\MediaFile;
use App\Domains\Kyc\Models\AgentApplication;
use App\Domains\Kyc\Models\KycDocument;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Domains\Notifications\Services\BrandedMail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Travel agents sign themselves up (company details, PAN, GSTIN and KYC
 * documents); platform staff (or the white-label partner whose site they
 * signed up on) approve or reject. Approval creates the agent account and
 * its login with the password the agent chose.
 */
class AgentApplicationController extends Controller
{
    use ListsRecords;

    public function store(Request $request)
    {
        $site = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        $parent = $site && in_array($site->type, [Tenant::TYPE_MASTER, Tenant::TYPE_WHITE_LABEL], true) ? $site : Tenant::query()->where('type', Tenant::TYPE_MASTER)->firstOrFail();
        // 'instant' (default): the account is created now and documents are
        // checked after; 'approval': staff approve before any account exists.
        $instant = app(\App\Domains\Settings\Services\SettingsService::class)->value('engagement', 'agent_signup.mode', 'instant') !== 'approval';

        $d = $request->validate([
            'company_name' => ['required', 'string', 'max:191', \App\Support\Security\SafeText::NAME],
            'contact_name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8', 'max:100'],
            'pan' => ['required', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Za-z]{5}\d{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/'],
            'address' => ['required', 'string', 'max:1000'],
            'city' => ['required', 'string', 'max:100'],
            'state' => ['required', 'string', 'max:100'],
            'consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
            // Instant accounts may add documents later (Business verification).
            'documents' => [$instant ? 'nullable' : 'required', 'array', 'max:5'],
            // Only the named document types below; any other key is refused (it used
            // to be stored with whatever type the uploader chose).
            'documents.*' => ['file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
            'documents.pan' => [$instant ? 'nullable' : 'required', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
            'documents.gst' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
            'documents.id_proof' => [$instant ? 'nullable' : 'required', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
            'documents.address_proof' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
            'documents.iata' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
        ], ['consent.accepted' => 'Please agree to the terms and privacy policy.']);

        // Accounts are per brand (see BrandAccess): the same email may be a
        // customer of another brand, but not already an account of this one.
        $brands = app(\App\Domains\Tenancy\Services\BrandAccess::class);
        $taken = User::query()->with('tenant')->where('email', $d['email'])->get()->contains(fn (User $u) => $brands->sameBrand($u->tenant, $parent));
        abort_if($taken || AgentApplication::query()->where('email', $d['email'])->where('parent_tenant_id', $parent->id)->where('status', 'pending')->exists(),
            422, 'An account or application with this email already exists. Sign in, or use another email.');

        $app = DB::transaction(function () use ($d, $parent, $request) {
            $app = AgentApplication::query()->create([
                'parent_tenant_id' => $parent->id, 'company_name' => $d['company_name'], 'contact_name' => $d['contact_name'],
                'email' => strtolower($d['email']), 'phone' => $d['phone'], 'pan' => strtoupper($d['pan']), 'gstin' => isset($d['gstin']) ? strtoupper($d['gstin']) : null,
                'address' => $d['address'], 'city' => $d['city'], 'state' => $d['state'], 'password_hash' => Hash::make($d['password']), 'status' => 'pending',
            ]);
            foreach (collect($request->file('documents', []))->only(array_keys(KycDocument::TYPES)) as $type => $file) {
                $file = UploadGuard::clean($file);
                $path = $file->storeAs('kyc/'.$app->id, Str::uuid().'.'.UploadGuard::extensionFor($file->getRealPath()), 'local');
                $m = MediaFile::query()->create(['tenant_id' => null, 'path' => $path, 'original_name' => $file->getClientOriginalName(), 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'is_public' => false]);
                KycDocument::query()->create(['agent_application_id' => $app->id, 'type' => $type, 'media_file_id' => $m->id]);
            }

            return $app;
        });

        if ($instant) {
            [$tenant, $agent] = DB::transaction(fn () => $this->createAgentAccount($app->fresh('documents'), null, false));
            $agent->forceFill(['signup_type' => 'agent', 'terms_accepted_at' => now(), 'marketing_consent' => (bool) ($d['marketing_consent'] ?? false)])->save();
            $privacy = app(\App\Domains\Privacy\Services\PrivacyService::class);
            $privacy->log($agent, 'terms', true, $request);
            if ($agent->marketing_consent) {
                $privacy->setMarketing($agent, true, $request);
            }
            $this->alertStaff($app, true);
            $engagement = app(\App\Domains\Engagement\Services\EngagementService::class);
            dispatch(fn () => $engagement->welcome($agent))->afterResponse();

            return response()->json([
                'data' => ['id' => $app->id, 'status' => $app->status, 'instant' => true, 'verification' => data_get($tenant->config, 'signup.kyc')],
                'user' => new \App\Http\Resources\UserResource($agent->fresh()),
                'token' => $agent->issueApiToken(),
                'message' => 'Your partner account is ready. Finish business verification to start booking.',
            ], 201);
        }

        $this->alertStaff($app, false);

        return response()->json(['data' => ['id' => $app->id, 'status' => $app->status], 'message' => 'Thank you. We will check your documents and email you when your account is ready, usually within one working day.'], 201);
    }

    protected function alertStaff(AgentApplication $app, bool $instant): void
    {
        try {
            app(NotificationService::class)->alertStaff('staff_alert', [
                'booking_code' => 'Agent sign-up', 'reason' => $instant
                    ? "New agent account {$app->company_name} ({$app->email}) created instantly. Check its documents in Admin settings → Agent sign-ups; it cannot book until verified."
                    : "New agent application from {$app->company_name} ({$app->email}). Review it in Admin settings → Agent sign-ups.",
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * The agent's own account (tenant under the brand they signed up on +
     * login). $verified: documents already checked (staff approval).
     *
     * @return array{0: Tenant, 1: User}
     */
    protected function createAgentAccount(AgentApplication $app, ?User $reviewer, bool $verified, array $expiry = []): array
    {
        $tenant = app(TenantService::class)->createTenant([
            'type' => Tenant::TYPE_AGENT, 'name' => $app->company_name, 'status' => Tenant::STATUS_ACTIVE,
            'business_registration_no' => $app->gstin, 'pan' => $app->pan,
            'support_email' => $app->email, 'support_phone' => $app->phone,
            'business_address' => trim($app->address."\n".$app->city.', '.$app->state),
        ], Tenant::query()->findOrFail($app->parent_tenant_id));
        if (! $verified) {
            $tenant->forceFill(['config' => array_merge($tenant->config ?? [], ['signup' => ['instant' => true, 'kyc' => $this->kycStateFor($app)]])])->save();
        }
        $agent = User::query()->create([
            'tenant_id' => $tenant->id, 'name' => $app->contact_name, 'email' => $app->email, 'phone' => $app->phone,
            'password_hash' => $app->password_hash, 'role' => User::ROLE_AGENT, 'status' => User::STATUS_ACTIVE,
        ]);
        foreach ($app->documents as $doc) {
            $doc->update(['tenant_id' => $tenant->id] + ($verified ? ['status' => 'verified', 'expires_on' => $expiry[$doc->type] ?? $doc->expires_on] : []));
        }
        $app->update(['tenant_id' => $tenant->id, 'user_id' => $agent->id]
            + ($verified ? ['status' => 'approved', 'reviewed_by' => $reviewer?->id, 'reviewed_at' => now()] : []));

        return [$tenant, $agent];
    }

    /** awaiting_documents until PAN and ID proof are in, then pending (staff check). */
    protected function kycStateFor(AgentApplication $app): string
    {
        $types = $app->documents()->pluck('type')->all();

        return in_array('pan', $types, true) && in_array('id_proof', $types, true) ? 'pending' : 'awaiting_documents';
    }

    /** Business verification for an agent who signed up instantly. */
    public function verification(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === User::ROLE_AGENT && $user->tenant, 403);
        $user->load('tenant'); // read the agency's current state
        $app = AgentApplication::query()->where('tenant_id', $user->tenant_id)->latest('id')->first();
        $state = data_get($user->tenant->config, 'signup.kyc') ?? 'verified';
        $docs = KycDocument::query()->where('tenant_id', $user->tenant_id)->latest('id')->get()->unique('type')->values();
        $canBook = $state === 'verified' || (bool) app(\App\Domains\Settings\Services\SettingsService::class)->value('engagement', 'agent_signup.book_before_verification', false);

        return response()->json(['data' => [
            'status' => $state, 'can_book' => $canBook, 'company_name' => $user->tenant->name,
            'pan' => $user->tenant->pan, 'gstin' => $user->tenant->business_registration_no,
            'rejection_reason' => $state === 'rejected' ? $app?->rejection_reason : null,
            'required' => ['pan', 'id_proof'],
            'types' => collect(KycDocument::TYPES)->except('other')->map(fn ($label, $type) => ['type' => $type, 'label' => $label, 'required' => in_array($type, ['pan', 'id_proof'], true)])->values(),
            'documents' => $docs->map(fn ($d) => ['id' => $d->id, 'type' => $d->type, 'label' => KycDocument::TYPES[$d->type] ?? $d->type, 'status' => $d->status ?: 'pending', 'uploaded_at' => $d->created_at]),
        ]]);
    }

    public function uploadVerification(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === User::ROLE_AGENT && $user->tenant, 403);
        $user->load('tenant');
        $state = data_get($user->tenant->config, 'signup.kyc');
        abort_unless(in_array($state, ['awaiting_documents', 'pending', 'rejected'], true), 422, 'Your business is already verified.');
        $request->validate([
            'documents' => ['required', 'array', 'min:1'],
            'documents.*' => ['file', 'max:5120', 'mimes:pdf,jpg,jpeg,png', UploadGuard::rule(UploadGuard::DOCUMENTS)],
        ]);
        $files = collect($request->file('documents', []))->only(array_keys(KycDocument::TYPES));
        abort_if($files->isEmpty(), 422, 'Choose at least one document.');
        $app = AgentApplication::query()->where('tenant_id', $user->tenant_id)->latest('id')->firstOrFail();
        DB::transaction(function () use ($files, $app, $user) {
            foreach ($files as $type => $file) {
                $file = UploadGuard::clean($file);
                $path = $file->storeAs('kyc/'.$app->id, Str::uuid().'.'.UploadGuard::extensionFor($file->getRealPath()), 'local');
                $m = MediaFile::query()->create(['tenant_id' => null, 'path' => $path, 'original_name' => $file->getClientOriginalName(), 'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'is_public' => false]);
                KycDocument::query()->create(['agent_application_id' => $app->id, 'tenant_id' => $user->tenant_id, 'type' => $type, 'media_file_id' => $m->id]);
            }
            $next = $this->kycStateFor($app);
            $app->update(['status' => 'pending', 'rejection_reason' => null]);
            $t = $user->tenant;
            $t->forceFill(['config' => array_replace_recursive($t->config ?? [], ['signup' => ['kyc' => $next]])])->save();
        });
        if (data_get($user->tenant->fresh()->config, 'signup.kyc') === 'pending') {
            $this->alertStaff($app->fresh(), true);
        }

        return $this->verification($request);
    }

    public function index(Request $request)
    {
        if (! $request->has('status')) {
            $request->query->set('status', 'pending');
        }
        $q = $this->scoped($request->user())->withCount('documents')->latest('id');
        $this->applyListFilters($q, $request, ['search' => ['company_name', 'contact_name', 'email', 'phone', 'pan', 'gstin', 'city']]);

        return $this->listResponse($q, $request);
    }

    public function show(Request $request, int $id)
    {
        $app = $this->scoped($request->user())->with('documents')->findOrFail($id);

        return response()->json(['data' => $app->toArray() + ['document_list' => $app->documents->map(fn ($doc) => [
            'id' => $doc->id, 'type' => $doc->type, 'label' => KycDocument::TYPES[$doc->type] ?? $doc->type, 'status' => $doc->status,
            'expires_on' => $doc->expires_on?->toDateString(), 'file_url' => url("/api/admin/kyc-documents/{$doc->id}/file"),
        ])]]);
    }

    public function approve(Request $request, int $id)
    {
        $user = $request->user();
        $app = $this->scoped($user)->where('status', 'pending')->findOrFail($id);
        $d = $request->validate(['credit_limit' => ['nullable', 'numeric', 'min:0'], 'expiry' => ['nullable', 'array'], 'expiry.*' => ['nullable', 'date']]);

        // Signed up instantly: the account exists, approving verifies it.
        if ($app->tenant_id && ($tenant = Tenant::query()->find($app->tenant_id))) {
            abort_if(data_get($tenant->config, 'signup.kyc') === 'awaiting_documents', 422, 'PAN and ID proof have not been uploaded yet.');
            DB::transaction(function () use ($app, $tenant, $user, $d) {
                KycDocument::query()->where('tenant_id', $tenant->id)->get()->each(fn ($doc) => $doc->update(['status' => 'verified', 'expires_on' => $d['expiry'][$doc->type] ?? $doc->expires_on]));
                $app->update(['status' => 'approved', 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
                $tenant->forceFill(['config' => array_replace_recursive($tenant->config ?? [], ['signup' => ['kyc' => 'verified', 'verified_at' => now()->toIso8601String()]])])->save();
            });
            $this->mailApplicant($app, 'Your business is verified', "Hello {$app->contact_name},\n\nGood news: {$app->company_name} is verified. You can now book flights, hotels, buses and holidays at partner fares and earn commission on every booking.\n\nThank you.");

            return response()->json(['data' => ['tenant_id' => $tenant->id, 'user_id' => $app->user_id], 'message' => 'Verified. The agent can book now.']);
        }

        [$tenant, $agent] = DB::transaction(fn () => $this->createAgentAccount($app, $user, true, (array) ($d['expiry'] ?? [])));
        $agent->forceFill(['signup_type' => 'agent'])->save();

        $this->mailApplicant($app, 'Your agent account is ready', "Hello {$app->contact_name},\n\nYour agent account for {$app->company_name} is approved. Sign in with {$app->email} and the password you chose when you applied.\n\nThank you.");
        app(\App\Domains\Engagement\Services\EngagementService::class)->welcome($agent);

        return response()->json(['data' => ['tenant_id' => $tenant->id, 'user_id' => $agent->id], 'message' => 'Approved. The agent can sign in now.']);
    }

    public function reject(Request $request, int $id)
    {
        $user = $request->user();
        $app = $this->scoped($user)->where('status', 'pending')->findOrFail($id);
        $d = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $app->update(['status' => 'rejected', 'rejection_reason' => $d['reason'], 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
        if ($app->tenant_id && ($tenant = Tenant::query()->find($app->tenant_id))) {
            $tenant->forceFill(['config' => array_replace_recursive($tenant->config ?? [], ['signup' => ['kyc' => 'rejected']])])->save();
            KycDocument::query()->where('tenant_id', $tenant->id)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'verified'))->update(['status' => 'rejected']);
            $this->mailApplicant($app, 'About your business verification', "Hello {$app->contact_name},\n\nWe could not verify {$app->company_name} yet:\n\n{$d['reason']}\n\nSign in and open Business verification to upload the corrected documents. Your account stays open in the meantime.");

            return response()->json(['message' => 'Rejected. The agent has been emailed the reason and can upload new documents.']);
        }
        $this->mailApplicant($app, 'About your agent application', "Hello {$app->contact_name},\n\nWe could not approve your agent application for {$app->company_name}:\n\n{$d['reason']}\n\nYou are welcome to apply again with the corrected details.");

        return response()->json(['message' => 'Rejected. The applicant has been emailed the reason.']);
    }

    /** A KYC document, to staff or the partner reviewing it (never public). */
    public function file(Request $request, int $doc)
    {
        $user = $request->user();
        $d = KycDocument::query()->with('file')->findOrFail($doc);
        $allowed = $user->isPlatformStaff()
            || ($d->agent_application_id && $this->scoped($user)->whereKey($d->agent_application_id)->exists())
            || ($d->tenant_id && $user->role === User::ROLE_PARTNER_ADMIN && in_array($d->tenant_id, app(TenantService::class)->getDescendantIdsRobust($user->tenant), true));
        abort_unless($allowed && $d->file && Storage::disk('local')->exists($d->file->path), 404);

        // Type from the bytes; only pictures and PDFs open in the browser (SafeFile).
        return SafeFile::response(Storage::disk('local')->path($d->file->path), $d->file->original_name);
    }

    protected function scoped(User $user)
    {
        if ($user->isPlatformStaff()) {
            return AgentApplication::query();
        }
        abort_unless($user->role === User::ROLE_PARTNER_ADMIN, 403);

        return AgentApplication::query()->where('parent_tenant_id', $user->tenant_id);
    }

    /** From the brand the agent applied to (the partner, or FyndMyTrip). */
    protected function mailApplicant(AgentApplication $app, string $subject, string $body): void
    {
        try {
            $brand = $app->parent_tenant_id ? Tenant::query()->find($app->parent_tenant_id) : null;
            BrandedMail::send($app->email, $subject, $body, $brand, ['event' => 'agent_application']);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
