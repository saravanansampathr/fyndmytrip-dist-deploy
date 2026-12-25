<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\UploadGuard;

use App\Domains\Cms\Models\MediaFile;
use App\Domains\MobileApps\Models\MobileApp;
use App\Domains\MobileApps\Services\MobileAppService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * White-label partner apps ("Mobile app" in the portal):
 *   GET  /tenants/{t}/mobile-app               branding, store details, checklist, store steps
 *   PUT  /tenants/{t}/mobile-app               save (partner: branding/store fields; staff: also status/steps)
 *   POST /tenants/{t}/mobile-app/assets        upload icon | splash | screenshot (checked for the stores)
 *   DELETE /tenants/{t}/mobile-app/screenshots/{media}
 *   POST /tenants/{t}/mobile-app/submit        partner sends it for build (needs every build item)
 *   GET  /tenants/{t}/mobile-app/build-config  staff only: what mobile/scripts/partner-brand.js uses
 *   GET  /admin/mobile-apps                    staff only: every partner app and its progress
 * CI (no sign-in, X-Build-Token = MOBILE_BUILD_TOKEN):
 *   GET  /mobile-build/{slug-or-uuid}
 * Partners manage only their own white-label account; platform staff any.
 */
class MobileAppController extends Controller
{
    public function __construct(protected MobileAppService $svc)
    {
    }

    public function show(Request $request, Tenant $tenant)
    {
        $this->authorizeAccess($request->user(), $tenant);

        return response()->json($this->payload($tenant, $request->user()));
    }

    public function update(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        $this->authorizeAccess($user, $tenant);
        $app = $this->appFor($tenant);
        $color = ['nullable', 'regex:'.MobileAppService::COLOR_RE];
        $https = ['nullable', 'string', 'max:300', 'url', 'starts_with:https://'];

        $rules = [
            'app_name' => ['sometimes', 'nullable', 'string', 'max:30'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:12'],
            'app_id' => ['sometimes', 'nullable', 'string', 'max:150', 'regex:'.MobileAppService::APP_ID_RE, Rule::unique('mobile_apps', 'app_id')->ignore($app->id ?? 0)],
            'primary_color' => ['sometimes', ...$color],
            'secondary_color' => ['sometimes', ...$color],
            'splash_color' => ['sometimes', ...$color],
            'apple_team_id' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{10}$/'],
            'apple_account_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'apple_access_granted' => ['sometimes', 'boolean'],
            'asc_app_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{6,20}$/'],
            'play_publisher' => ['sometimes', 'in:partner,fyndmytrip'],
            'play_developer_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{10,25}$/'],
            'play_account_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'play_access_granted' => ['sometimes', 'boolean'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:80'],
            'full_description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'keywords' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'privacy_policy_url' => ['sometimes', ...$https],
            'support_url' => ['sometimes', ...$https],
            'marketing_url' => ['sometimes', ...$https],
            'support_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'reviewer_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'reviewer_password' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reviewer_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
        $staffRules = [
            'status' => ['sometimes', Rule::in(array_keys(MobileApp::STATUSES))],
            'steps' => ['sometimes', 'array'],
            'steps.*.status' => ['required_with:steps', Rule::in(MobileApp::STEP_STATES)],
            'steps.*.note' => ['nullable', 'string', 'max:500'],
            'version' => ['sometimes', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
            'build_number' => ['sometimes', 'integer', 'min:0', 'max:2000000000'],
            'app_store_url' => ['sometimes', ...$https],
            'play_store_url' => ['sometimes', ...$https],
            'staff_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
        $staff = $user->isPlatformStaff();
        if (! $staff && array_intersect(array_keys($request->all()), array_keys($staffRules))) {
            abort(403, 'Only the platform team can change the build status and store steps.');
        }
        $data = $request->validate($staff ? $rules + $staffRules : $rules, [
            'app_id.regex' => 'Use lower-case words joined by dots, like com.yourbrand.app.',
            'app_id.unique' => 'Another app already uses this app ID.',
            'apple_team_id.regex' => 'The Apple Team ID has 10 letters and numbers.',
            'play_developer_id.regex' => 'The Play developer account ID is a long number (in the Play Console address).',
            '*.starts_with' => 'Use an https:// link.',
        ]);

        if (isset($data['app_id']) && str_starts_with((string) $data['app_id'], MobileAppService::RESERVED_ID_PREFIX)) {
            abort(422, 'Partner apps need their own app ID, not one starting with '.MobileAppService::RESERVED_ID_PREFIX.'.');
        }
        if (isset($data['app_name']) && stripos((string) $data['app_name'], 'fyndmytrip') !== false) {
            abort(422, 'Your app must use your own brand name. The stores remove apps that use another company\'s name.');
        }
        // The App ID is fixed once a store build exists.
        if ($app->exists && array_key_exists('app_id', $data) && $data['app_id'] !== $app->app_id && $app->build_number > 0 && $app->app_id) {
            abort(422, 'The app ID cannot change after a store build: the stores tie the app to it for ever.');
        }
        if (isset($data['apple_team_id'])) {
            $data['apple_team_id'] = strtoupper($data['apple_team_id']);
        }
        if (isset($data['app_id'])) {
            $data['app_id'] = strtolower($data['app_id']);
        }
        if (array_key_exists('reviewer_password', $data) && ($data['reviewer_password'] === null || $data['reviewer_password'] === '')) {
            unset($data['reviewer_password']); // blank = keep the saved one
        }
        if (isset($data['steps'])) {
            $steps = $app->steps ?? [];
            foreach ($data['steps'] as $key => $s) {
                if (! array_key_exists($key, MobileApp::STEPS)) {
                    continue;
                }
                $changed = ($steps[$key]['status'] ?? 'todo') !== $s['status'];
                $steps[$key] = ['status' => $s['status'], 'note' => $s['note'] ?? null, 'at' => $changed ? now()->toIso8601String() : ($steps[$key]['at'] ?? null)];
            }
            $data['steps'] = $steps;
        }
        if (($data['status'] ?? null) === 'live' && ! $app->live_at) {
            $data['live_at'] = now();
        }
        // Partner ticks mirror the store steps.
        if (! $staff) {
            $steps = $app->steps ?? [];
            foreach (['apple_access_granted' => 'apple_access', 'play_access_granted' => 'play_access'] as $f => $step) {
                if (array_key_exists($f, $data) && ($steps[$step]['status'] ?? 'todo') !== 'done') {
                    $steps[$step] = ['status' => $data[$f] ? 'in_progress' : 'todo', 'note' => $data[$f] ? 'Partner says access was given; we will confirm.' : null, 'at' => now()->toIso8601String()];
                }
            }
            $data['steps'] = $steps;
            // A partner editing a live or in-review app sends it back for a new build.
            if (in_array($app->status, ['submitted', 'building', 'testing', 'in_review', 'live'], true)
                && collect(['app_name', 'primary_color', 'secondary_color', 'splash_color'])->contains(fn ($f) => array_key_exists($f, $data) && strtolower((string) $data[$f]) !== strtolower((string) $app->{$f}))
                && ! str_contains((string) $app->staff_note, 'Partner changed branding on '.now()->toDateString())) {
                $data['staff_note'] = trim(($app->staff_note ? $app->staff_note."\n" : '').'Partner changed branding on '.now()->toDateString().': a new build is needed.');
            }
        }

        $app->fill($data);
        if (! $app->exists && $app->app_id && MobileApp::query()->where('app_id', $app->app_id)->exists()) {
            $app->app_id = null; // the suggested ID is taken: the partner picks one
        }
        $app->save();

        return response()->json(['message' => 'Saved.'] + $this->payload($tenant, $user));
    }

    public function upload(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        $this->authorizeAccess($user, $tenant);
        $data = $request->validate([
            'kind' => ['required', 'in:icon,splash,screenshot'],
            'file' => ['required', 'file', 'max:8192', 'mimes:png,jpg,jpeg', UploadGuard::rule(UploadGuard::IMAGES)],
        ]);
        $app = $this->appFor($tenant);
        $file = UploadGuard::clean($request->file('file'));
        $info = $this->svc->imageInfo($file->getRealPath());
        if (! $info) {
            abort(422, 'Upload a PNG or JPEG image.');
        }
        $problems = $this->svc->imageProblems($data['kind'], $info);
        if ($problems) {
            return response()->json(['message' => $problems[0], 'errors' => ['file' => $problems]], 422);
        }
        if ($data['kind'] === 'screenshot' && count($app->screenshots ?? []) >= 16) {
            abort(422, 'Up to 16 screenshots. Remove one first.');
        }
        $m = $this->svc->storeMedia($file, $tenant, $user);
        if ($data['kind'] === 'screenshot') {
            $fits = $this->svc->screenshotFits($info['width'], $info['height']);
            $shots = $app->screenshots ?? [];
            $shots[] = ['id' => $m->id, 'url' => $m->url(), 'width' => $info['width'], 'height' => $info['height']] + $fits;
            $app->screenshots = $shots;
        } else {
            $app->{$data['kind'].'_media_id'} = $m->id;
        }
        $app->save();

        return response()->json(['message' => 'Uploaded.', 'media' => ['id' => $m->id, 'url' => $m->url()] + $info] + $this->payload($tenant, $user), 201);
    }

    public function removeScreenshot(Request $request, Tenant $tenant, int $media)
    {
        $user = $request->user();
        $this->authorizeAccess($user, $tenant);
        $app = $this->appFor($tenant);
        $shots = collect($app->screenshots ?? []);
        abort_unless($shots->contains('id', $media), 404);
        $app->screenshots = $shots->reject(fn ($s) => $s['id'] === $media)->values()->all();
        $app->save();
        $m = MediaFile::query()->where('tenant_id', $tenant->id)->find($media);
        if ($m) {
            Storage::disk('local')->delete($m->path);
            $m->delete();
        }

        return response()->json(['message' => 'Removed.'] + $this->payload($tenant, $user));
    }

    public function submit(Request $request, Tenant $tenant)
    {
        $user = $request->user();
        $this->authorizeAccess($user, $tenant);
        $app = $this->appFor($tenant);
        $ready = $this->svc->readiness($this->svc->checklist($app, $tenant));
        if (! $ready['build_ready']) {
            return response()->json(['message' => 'Finish these first: '.implode(', ', $ready['missing_for_build']).'.', 'missing' => $ready['missing_for_build']], 422);
        }
        if (in_array($app->status, ['submitted', 'building'], true)) {
            abort(422, 'This app is already waiting for a build.');
        }
        $app->status = 'submitted';
        $app->submitted_at = now();
        $app->save();

        return response()->json(['message' => 'Sent. We will build a test version and share it with you on TestFlight and Google Play internal testing.'] + $this->payload($tenant, $user));
    }

    public function buildConfig(Request $request, Tenant $tenant)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);
        $app = MobileApp::query()->where('tenant_id', $tenant->id)->firstOrFail();

        return response()->json(['data' => $this->svc->buildConfig($app, $tenant)]);
    }

    /** For the GitHub build: the X-Build-Token header must equal MOBILE_BUILD_TOKEN. */
    public function ciBuildConfig(Request $request, string $key)
    {
        $token = (string) config('services.mobile_build.token');
        abort_if($token === '' || strlen($token) < 24, 404);
        abort_unless(hash_equals($token, (string) $request->header('X-Build-Token')), 401, 'Wrong build token.');
        $tenant = Tenant::query()->where('uuid', $key)->orWhere('subdomain', $key)->first();
        $app = $tenant ? MobileApp::query()->where('tenant_id', $tenant->id)->first() : null;
        if (! $app) {
            // Also match the slug built from the app name.
            foreach (MobileApp::query()->with('tenant')->get() as $a) {
                if ($a->tenant && $this->svc->buildConfig($a, $a->tenant)['slug'] === $key) {
                    $app = $a;
                    $tenant = $a->tenant;
                    break;
                }
            }
        }
        abort_unless($app && $tenant, 404, 'No app for this partner.');

        return response()->json(['data' => $this->svc->buildConfig($app, $tenant)]);
    }

    public function index(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);
        $tenants = Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->orderBy('name')->get();
        $apps = MobileApp::query()->whereIn('tenant_id', $tenants->pluck('id'))->get()->keyBy('tenant_id');
        $rows = $tenants->map(function (Tenant $t) use ($apps) {
            $app = $apps->get($t->id);
            $ready = $app ? $this->svc->readiness($this->svc->checklist($app, $t)) : null;

            return [
                'tenant_id' => $t->id, 'tenant_name' => $t->name, 'domain' => $this->svc->storefrontHost($t),
                'has_app' => (bool) $app, 'app_name' => $app?->app_name, 'app_id' => $app?->app_id,
                'status' => $app?->status ?? 'not_started', 'status_label' => $app ? (MobileApp::STATUSES[$app->status] ?? $app->status) : 'Not started',
                'ready_done' => $ready['done'] ?? 0, 'ready_total' => $ready['total'] ?? 0, 'build_ready' => $ready['build_ready'] ?? false, 'store_ready' => $ready['store_ready'] ?? false,
                'version' => $app?->version, 'build_number' => $app?->build_number, 'submitted_at' => $app?->submitted_at, 'updated_at' => $app?->updated_at,
            ];
        });
        $count = fn ($s) => $rows->where('status', $s)->count();

        return response()->json(['data' => $rows->values(), 'stats' => [
            'partners' => $rows->count(), 'started' => $rows->where('has_app', true)->count(), 'waiting_build' => $count('submitted'),
            'in_progress' => $count('building') + $count('testing') + $count('in_review'), 'live' => $count('live'),
        ]]);
    }

    protected function appFor(Tenant $tenant): MobileApp
    {
        return MobileApp::query()->firstOrNew(['tenant_id' => $tenant->id], $this->svc->defaults($tenant));
    }

    protected function payload(Tenant $tenant, User $user): array
    {
        $app = $this->appFor($tenant);
        $items = $this->svc->checklist($app, $tenant);
        $icon = $app->icon_media_id ? MediaFile::query()->find($app->icon_media_id) : null;
        $splash = $app->splash_media_id ? MediaFile::query()->find($app->splash_media_id) : null;
        $data = $app->toArray();
        unset($data['reviewer_password']);
        $data += [
            'saved' => $app->exists,
            'has_reviewer_password' => filled($app->getAttributes()['reviewer_password'] ?? null),
            'icon_url' => $icon?->url(),
            'splash_url' => $splash?->url(),
            'status_label' => MobileApp::STATUSES[$app->status ?? 'draft'] ?? $app->status,
            'step_list' => $app->stepList(),
            'storefront_host' => $this->svc->storefrontHost($tenant),
            'tenant_name' => $tenant->name,
            'logo_url' => $tenant->logo_url,
        ];

        return [
            'data' => $data,
            'checklist' => $items,
            'readiness' => $this->svc->readiness($items),
            'statuses' => MobileApp::STATUSES,
            'can_manage_build' => $user->isPlatformStaff(),
        ];
    }

    protected function authorizeAccess(User $user, Tenant $tenant): void
    {
        abort_unless($tenant->type === Tenant::TYPE_WHITE_LABEL, 422, 'Branded apps are for white-label partners.');
        if ($user->isPlatformStaff()) {
            return;
        }
        abort_unless($user->role === User::ROLE_PARTNER_ADMIN && $user->tenant_id === $tenant->id, 403, 'You can manage only your own app.');
    }
}
