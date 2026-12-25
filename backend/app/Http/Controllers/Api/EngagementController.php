<?php

namespace App\Http\Controllers\Api;

use App\Domains\Engagement\Models\EngagementAnnouncement;
use App\Domains\Engagement\Models\EngagementMessage;
use App\Domains\Engagement\Services\EngagementService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → Customer journeys. Platform staff run FyndMyTrip's journey (and
 * see every partner's choice); a white-label partner admin follows it,
 * runs its own timings, or switches it off, and sends announcements to its
 * own customers and agents. Plus the two public tracking endpoints.
 */
class EngagementController extends Controller
{
    public function __construct(protected EngagementService $engagement, protected SettingsService $settings) {}

    /* ------------------------------------------------------------ public */

    /** The button in every journey email: count the click, go to the page. */
    public function click(string $token)
    {
        $to = $this->engagement->recordClick($token);

        return redirect()->away($to ?: rtrim((string) config('app.frontend_url'), '/').'/', 302, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function open(string $token)
    {
        $this->engagement->recordOpen($token);

        return response(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store']);
    }

    /* ------------------------------------------------------------- admin */

    public function show(Request $request)
    {
        $brand = $this->scope($request);
        $master = ! $brand;
        $c = $this->engagement->settings();
        $tenantIds = $master ? null : [$brand->id];

        $steps = [];
        foreach ($this->engagement->stepsFor($brand) as $key => $cfg) {
            $def = EngagementService::STEPS[$key];
            $steps[] = ['key' => $key, 'label' => $def['label'], 'about' => $def['about'], 'trigger' => $def['trigger'], 'marketing' => $def['marketing'],
                'coupon' => ! empty($def['coupon']), 'ai' => ! empty($def['ai']), 'events' => array_values($def['events'])] + $cfg;
        }

        return response()->json(['data' => [
            'scope' => $master ? ['type' => 'master', 'name' => 'FyndMyTrip'] : ['type' => 'partner', 'id' => $brand->id, 'name' => $brand->name],
            'mode' => $this->engagement->modeFor($brand),
            'may_run_own' => (bool) ($c['partners_may_run_own'] ?? true),
            'enabled' => (bool) ($c['enabled'] ?? true),
            'settings' => $master ? array_diff_key($c, ['steps' => 1]) : null,
            'steps' => $steps,
            'stats' => $this->engagement->stats($tenantIds),
            'announcements' => EngagementAnnouncement::query()->when(! $master, fn ($q) => $q->where('tenant_id', $brand->id))
                ->orderByDesc('id')->limit(50)->get(),
            'recent' => EngagementMessage::query()->when(! $master, fn ($q) => $q->where('tenant_id', $brand->id))->orderByDesc('id')->limit(40)->get()
                ->map(fn ($m) => ['id' => $m->id, 'step' => $m->step, 'sent_at' => $m->sent_at, 'opened' => (bool) $m->opened_at, 'clicked' => (bool) $m->clicked_at,
                    'booked' => (bool) $m->converted_at, 'revenue' => $m->revenue, 'ai' => $m->ai_written,
                    'to' => $this->mask((string) User::query()->whereKey($m->user_id)->value('email'))]),
            'partners' => $master ? Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->get(['id', 'name', 'config'])
                ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'mode' => $this->engagement->modeFor($t)])->values() : [],
            'services' => EngagementService::SERVICES,
            'ai_connected' => app(\App\Domains\Automation\Services\AiProvider::class)->enabled(),
            'in_send_window' => $this->engagement->inSendWindow(now()),
        ]]);
    }

    public function update(Request $request)
    {
        $brand = $this->scope($request);
        $stepKeys = array_keys(EngagementService::STEPS);
        $d = $request->validate([
            'mode' => ['nullable', Rule::in([EngagementService::MODE_MASTER, EngagementService::MODE_OWN, EngagementService::MODE_OFF])],
            'steps' => ['nullable', 'array'],
            'steps.*' => ['array'],
            'steps.*.enabled' => ['nullable', 'boolean'],
            'steps.*.days' => ['nullable', 'integer', 'min:0', 'max:730'],
            'steps.*.cooldown' => ['nullable', 'integer', 'min:1', 'max:730'],
            'steps.*.audience' => ['nullable', Rule::in(['all', 'customers', 'agents'])],
            'steps.*.coupon_code' => ['nullable', 'string', 'max:64'],
            'steps.*.path' => ['nullable', 'string', 'max:300', 'regex:~^(/(?![/\\\\])[^\s]*|https://[^\s]+)?$~'],
            'settings' => ['nullable', 'array'],
            'settings.enabled' => ['nullable', 'boolean'],
            'settings.send_from_hour' => ['nullable', 'integer', 'min:0', 'max:23'],
            'settings.send_until_hour' => ['nullable', 'integer', 'min:1', 'max:24'],
            'settings.timezone' => ['nullable', 'timezone'],
            'settings.max_marketing_per_week' => ['nullable', 'integer', 'min:0', 'max:14'],
            'settings.attribution_days' => ['nullable', 'integer', 'min:1', 'max:60'],
            'settings.batch_size' => ['nullable', 'integer', 'min:10', 'max:5000'],
            'settings.auto_announce_coupons' => ['nullable', 'boolean'],
            'settings.use_ai' => ['nullable', 'boolean'],
            'settings.partners_may_run_own' => ['nullable', 'boolean'],
            'settings.agent_signup.mode' => ['nullable', Rule::in(['instant', 'approval'])],
            'settings.agent_signup.book_before_verification' => ['nullable', 'boolean'],
        ]);
        $steps = collect($d['steps'] ?? [])->only($stepKeys)->map(fn ($s) => array_filter(
            array_intersect_key($s, array_flip(['enabled', 'days', 'cooldown', 'audience', 'coupon_code', 'path'])),
            fn ($v) => $v !== null))->map(function ($s) {
                if (isset($s['coupon_code'])) {
                    $s['coupon_code'] = strtoupper(trim($s['coupon_code']));
                }

                return $s;
            })->all();

        if (! $brand) {
            $put = $d['settings'] ?? [];
            if ($steps) {
                $put['steps'] = $steps;
            }
            if ($put) {
                $this->settings->put('engagement', $put, $request->user()->id);
            }
        } else {
            $config = $brand->config ?? [];
            $cur = (array) ($config['engagement'] ?? []);
            if (! empty($d['mode'])) {
                abort_if($d['mode'] === EngagementService::MODE_OWN && ! ($this->engagement->settings()['partners_may_run_own'] ?? true), 422,
                    'Running your own journey is not allowed by the platform.');
                $cur['mode'] = $d['mode'];
            }
            if ($steps) {
                $cur['steps'] = array_replace_recursive((array) ($cur['steps'] ?? []), $steps);
            }
            $config['engagement'] = $cur;
            $brand->forceFill(['config' => $config])->save();
        }

        return $this->show($request);
    }

    /** Sends one step to the admin's own email to see how it looks. */
    public function test(Request $request)
    {
        $brand = $this->scope($request);
        $d = $request->validate(['step' => ['required', Rule::in(array_keys(EngagementService::STEPS))], 'as' => ['nullable', Rule::in(['customer', 'agent'])]]);
        $me = $request->user();
        $as = $d['as'] ?? 'customer';
        if (! isset(EngagementService::STEPS[$d['step']]['events'][$as])) {
            $as = array_key_first(EngagementService::STEPS[$d['step']]['events']);
        }
        $u = $me->replicate();
        $u->id = $me->id;
        $u->role = $as === 'agent' ? User::ROLE_AGENT : User::ROLE_CUSTOMER;
        $msg = $this->engagement->sendStep($u, $d['step'], true, null, $me->email, $brand ?? Tenant::query()->where('type', Tenant::TYPE_MASTER)->first());
        abort_unless($msg, 422, 'The email could not be sent. Check that this message is switched on in Admin settings → Messages and that mail is set up.');
        // A test is not a real send: keep it out of the results.
        $msg->delete();

        return response()->json(['message' => "Sent to {$me->email}."]);
    }

    public function audience(Request $request)
    {
        $brand = $this->scope($request);
        $d = $this->announcementRules($request, true);

        return response()->json(['data' => ['count' => $this->engagement->announcementAudience(['tenant_id' => $brand?->id] + $d)->count()]]);
    }

    public function storeAnnouncement(Request $request)
    {
        $brand = $this->scope($request);
        $d = $this->announcementRules($request);
        $a = EngagementAnnouncement::query()->create(['tenant_id' => $brand?->id, 'created_by' => $request->user()->id, 'status' => 'draft'] + $d);

        return response()->json(['data' => $a], 201);
    }

    public function updateAnnouncement(Request $request, int $id)
    {
        $a = $this->announcement($request, $id);
        abort_unless(in_array($a->status, ['draft', 'scheduled'], true), 422, 'This announcement has already gone out.');
        $a->update($this->announcementRules($request));

        return response()->json(['data' => $a->fresh()]);
    }

    public function destroyAnnouncement(Request $request, int $id)
    {
        $a = $this->announcement($request, $id);
        abort_unless(in_array($a->status, ['draft', 'scheduled'], true), 422, 'This announcement has already gone out.');
        $a->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** Send now (first batch right away, the rest on the next runs) or at send_at. */
    public function sendAnnouncement(Request $request, int $id)
    {
        $a = $this->announcement($request, $id);
        abort_unless(in_array($a->status, ['draft', 'scheduled'], true), 422, 'This announcement has already gone out.');
        $d = $request->validate(['send_at' => ['nullable', 'date', 'after:now']]);
        $a->update(['status' => 'scheduled', 'send_at' => $d['send_at'] ?? now()]);
        if (empty($d['send_at'])) {
            $this->engagement->sendAnnouncement($a, 200);
        }

        return response()->json(['data' => $a->fresh(), 'message' => empty($d['send_at']) ? 'Sending now.' : 'Scheduled.']);
    }

    public function runNow(Request $request)
    {
        abort_unless($request->user()->isPlatformStaff(), 403);

        return response()->json(['data' => $this->engagement->run(null, true)]);
    }

    /* ----------------------------------------------------------- helpers */

    /** null = FyndMyTrip's own journey (platform staff); else the partner's brand. */
    protected function scope(Request $request): ?Tenant
    {
        $u = $request->user();
        if ($u->isPlatformStaff()) {
            $id = (int) $request->input('tenant_id', 0);

            return $id ? Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->findOrFail($id) : null;
        }
        abort_unless($u->role === User::ROLE_PARTNER_ADMIN && $u->tenant?->type === Tenant::TYPE_WHITE_LABEL, 403);

        return $u->tenant;
    }

    protected function announcement(Request $request, int $id): EngagementAnnouncement
    {
        $brand = $this->scope($request);

        return EngagementAnnouncement::query()->when($brand, fn ($q) => $q->where('tenant_id', $brand->id), fn ($q) => $q->whereNull('tenant_id'))->findOrFail($id);
    }

    protected function announcementRules(Request $request, bool $countOnly = false): array
    {
        $rules = [
            'audience' => ['nullable', Rule::in(EngagementAnnouncement::AUDIENCES)],
            'interest' => ['nullable', Rule::in(EngagementService::SERVICES)],
            'activity' => ['nullable', Rule::in(EngagementAnnouncement::ACTIVITIES)],
        ];
        if (! $countOnly) {
            $rules += [
                'kind' => ['required', Rule::in(EngagementAnnouncement::KINDS)],
                'title' => ['required', 'string', 'max:150'],
                'body' => ['required', 'string', 'max:3000'],
                'coupon_code' => ['nullable', 'string', 'max:64'],
                'cta_label' => ['nullable', 'string', 'max:28'],
                'cta_path' => ['nullable', 'string', 'max:300', 'regex:~^(/(?![/\\\\])[^\s]*|https://[^\s]+)$~'],
            ];
        }
        $d = $request->validate($rules);
        $d['audience'] = $d['audience'] ?? 'all';
        $d['activity'] = $d['activity'] ?? 'any';
        if (isset($d['coupon_code'])) {
            $d['coupon_code'] = strtoupper(trim($d['coupon_code'])) ?: null;
        }

        return $d;
    }

    protected function mask(string $e): string
    {
        [$a, $b] = array_pad(explode('@', $e, 2), 2, '');

        return $b ? mb_substr($a, 0, 2).'•••@'.$b : $e;
    }
}
