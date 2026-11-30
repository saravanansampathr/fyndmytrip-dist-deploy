<?php

namespace App\Http\Controllers\Api;

use App\Domains\Automation\Models\AutomationRule;
use App\Domains\Automation\Models\AutomationRun;
use App\Domains\Automation\Services\AutomationEngine;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Admin › Automations: booking automation rules (trigger → conditions →
 * action), one-click templates, a dry-run preview, "run now", and the log
 * of everything the automations did.
 */
class AutomationController extends Controller
{
    /** Built-in jobs that already run on the server schedule. */
    public const SYSTEM = [
        ['name' => 'Release unpaid holds', 'schedule' => 'Every 5 minutes', 'detail' => 'Cancels held bookings not paid within the hold time in Admin settings and releases seats.'],
        ['name' => 'Payment-pending reminders', 'schedule' => 'Every 5 minutes', 'detail' => 'Emails customers whose booking is held but not paid.'],
        ['name' => 'Payment reconciliation', 'schedule' => 'Every 10 minutes', 'detail' => 'Matches gateway payments with bookings and fixes missed confirmations.'],
        ['name' => 'Ticketing deadline alerts', 'schedule' => 'Hourly', 'detail' => 'Warns staff before airline ticketing deadlines.'],
        ['name' => 'Abandoned search emails', 'schedule' => 'Hourly', 'detail' => 'Brings back customers who searched but did not book (only with marketing consent).'],
        ['name' => 'Trip reminders', 'schedule' => 'Daily 09:00', 'detail' => 'Sends travellers their trip details before they travel.'],
        ['name' => 'Fare alerts', 'schedule' => 'Every 6 hours', 'detail' => 'Tells customers when a watched fare drops.'],
        ['name' => 'Scheduled reports', 'schedule' => 'Daily 02:00', 'detail' => 'Emails the reports set up under Reports.'],
        ['name' => 'Your automation rules', 'schedule' => 'Every 5 minutes', 'detail' => 'Runs the active rules on this page.'],
    ];

    public function __construct(protected AutomationEngine $engine) {}

    protected function authorizeAdmin(User $user): void
    {
        abort_unless($user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN, 403, 'Only admins can manage automations.');
    }

    protected function scopeIds(User $user): ?array
    {
        return $user->isPlatformStaff() ? null
            : app(TenantService::class)->getDescendantIdsRobust(Tenant::query()->findOrFail($user->tenant_id));
    }

    protected function rules(User $user)
    {
        return AutomationRule::query()->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id));
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $this->authorizeAdmin($user);
        $ids = $this->scopeIds($user);
        $runs = AutomationRun::query()->when($ids !== null, fn ($q) => $q->whereIn('tenant_id', $ids))
            ->with('rule:id,name');
        $week = (clone $runs)->where('created_at', '>=', now()->subDays(7));

        return response()->json(['data' => [
            'rules' => $this->rules($user)->orderByDesc('is_active')->orderBy('name')->get(),
            'triggers' => collect(AutomationEngine::TRIGGERS)->map(fn ($t, $k) => ['key' => $k, 'label' => $t[0], 'help' => $t[1], 'defaults' => (object) $t[2]])->values(),
            'actions' => collect(AutomationEngine::ACTIONS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
            'templates' => AutomationEngine::TEMPLATES,
            'system' => self::SYSTEM,
            'stats' => [
                'actions_7d' => (clone $week)->count(),
                'alerts_7d' => (clone $week)->where('outcome', 'alert')->count(),
                'done_7d' => (clone $week)->where('outcome', 'done')->count(),
                'failed_7d' => (clone $week)->where('outcome', 'failed')->count(),
                'active_rules' => $this->rules($user)->where('is_active', true)->count(),
            ],
            'recent' => (clone $runs)->latest('id')->limit(30)->get(),
        ]]);
    }

    public function runs(Request $request)
    {
        $user = $request->user();
        $this->authorizeAdmin($user);
        $ids = $this->scopeIds($user);
        $q = AutomationRun::query()->when($ids !== null, fn ($w) => $w->whereIn('tenant_id', $ids))
            ->when($request->filled('outcome'), fn ($w) => $w->where('outcome', $request->string('outcome')))
            ->when($request->filled('trigger'), fn ($w) => $w->where('trigger', $request->string('trigger')))
            ->when($request->filled('rule_id'), fn ($w) => $w->where('automation_rule_id', $request->integer('rule_id')))
            ->when($request->filled('q'), fn ($w) => $w->where(fn ($s) => $s->where('subject_label', 'like', '%'.$request->string('q').'%')->orWhere('message', 'like', '%'.$request->string('q').'%')))
            ->with('rule:id,name')->latest('id');

        return response()->json($q->paginate(in_array($request->integer('per_page', 25), [25, 50, 100], true) ? $request->integer('per_page', 25) : 25));
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'trigger' => ['required', 'in:'.implode(',', array_keys(AutomationEngine::TRIGGERS))],
            'conditions' => ['nullable', 'array'],
            'conditions.minutes' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'conditions.hours' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'conditions.days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'conditions.threshold' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'conditions.min_bookings' => ['nullable', 'integer', 'min:1'],
            'conditions.z' => ['nullable', 'numeric', 'min:0.5', 'max:10'],
            'conditions.min_amount' => ['nullable', 'numeric', 'min:0'],
            'conditions.module' => ['nullable', 'array'],
            'conditions.channel' => ['nullable', 'array'],
            'action' => ['required', 'in:'.implode(',', array_keys(AutomationEngine::ACTIONS))],
            'action_params' => ['nullable', 'array'],
            'action_params.event' => ['nullable', 'string', 'max:60'],
            'is_active' => ['boolean'],
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $this->authorizeAdmin($user);
        $data = $this->validated($request);
        abort_if($data['action'] === 'auto_cancel_hold' && $data['trigger'] !== 'hold_expiring', 422, 'Cancelling a hold only works with the "Held booking not paid" trigger.');
        $rule = AutomationRule::query()->create($data + ['tenant_id' => $user->isPlatformStaff() ? null : $user->tenant_id, 'created_by_user_id' => $user->id]);

        return response()->json(['data' => $rule], 201);
    }

    public function update(Request $request, AutomationRule $automation)
    {
        $user = $request->user();
        $this->authorizeOwn($user, $automation);
        if ($request->keys() === ['is_active']) {
            $automation->update($request->validate(['is_active' => ['required', 'boolean']]));
        } else {
            $data = $this->validated($request);
            abort_if($data['action'] === 'auto_cancel_hold' && $data['trigger'] !== 'hold_expiring', 422, 'Cancelling a hold only works with the "Held booking not paid" trigger.');
            $automation->update($data);
        }

        return response()->json(['data' => $automation->fresh()]);
    }

    public function destroy(Request $request, AutomationRule $automation)
    {
        $this->authorizeOwn($request->user(), $automation);
        $automation->delete();

        return response()->json(null, 204);
    }

    public function preview(Request $request, AutomationRule $automation)
    {
        $this->authorizeOwn($request->user(), $automation);
        $res = $this->engine->run($automation, dryRun: true)[0] ?? ['matches' => []];

        return response()->json(['data' => ['count' => count($res['matches']), 'matches' => collect($res['matches'])->take(50)->map(fn ($m) => collect($m)->except('booking'))->values()]]);
    }

    public function runNow(Request $request)
    {
        $user = $request->user();
        $this->authorizeAdmin($user);
        $res = [];
        foreach ($this->rules($user)->where('is_active', true)->get() as $rule) {
            $res = array_merge($res, $this->engine->run($rule));
        }

        return response()->json(['data' => ['rules' => count($res), 'actions' => collect($res)->sum(fn ($r) => count($r['matches']))]]);
    }

    protected function authorizeOwn(User $user, AutomationRule $rule): void
    {
        $this->authorizeAdmin($user);
        abort_unless($user->isPlatformStaff() || $rule->tenant_id === $user->tenant_id, 403, 'That rule belongs to another account.');
    }
}
