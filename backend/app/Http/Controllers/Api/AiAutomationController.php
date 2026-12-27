<?php

namespace App\Http\Controllers\Api;

use App\Domains\Automation\Models\WorkflowRule;
use App\Domains\Automation\Models\WorkflowRun;
use App\Domains\Automation\Services\AiProvider;
use App\Domains\Automation\Services\AskDataService;
use App\Domains\Automation\Services\WorkflowEngine;
use App\Domains\Automation\Services\AutoTicketingService;
use App\Domains\Automation\Services\BriefingService;
use App\Domains\Automation\Services\InsightsService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin → AI & automation (platform staff): insights and forecasts, the
 * auto-ticketing robot, workflow rules, "Ask your data" and the optional
 * bring-your-own AI connection.
 */
class AiAutomationController extends Controller
{
    public function __construct(protected SettingsService $settings, protected WorkflowEngine $engine) {}

    public function overview(Request $request, InsightsService $insights, BriefingService $briefing, AiProvider $ai)
    {
        $this->staff($request->user());
        $o = $insights->overview();
        $o['briefing'] = $briefing->build($o, $request->user()->id);

        return response()->json(['data' => [
            'insights' => $o,
            'settings' => $this->settings->get('automation'),
            'ai' => $ai->publicConfig(),
            'queue' => $this->queue(),
            'runs' => $this->recentRuns(),
            'examples' => AskDataService::examples(),
        ]]);
    }

    public function updateSettings(Request $request)
    {
        $user = $this->staff($request->user());
        $data = $request->validate([
            'auto_ticketing' => ['sometimes', 'array'],
            'auto_ticketing.enabled' => ['sometimes', 'boolean'],
            'auto_ticketing.max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'auto_ticketing.retry_minutes' => ['sometimes', 'array', 'min:1', 'max:10'],
            'auto_ticketing.retry_minutes.*' => ['integer', 'min:0', 'max:1440'],
            'auto_ticketing.stuck_after_minutes' => ['sometimes', 'integer', 'min:2', 'max:1440'],
            'auto_ticketing.give_up_action' => ['sometimes', Rule::in(['alert', 'refund'])],
            'workflows_enabled' => ['sometimes', 'boolean'],
            'smart_ranking' => ['sometimes', 'boolean'],
            'daily_briefing' => ['sometimes', 'array'],
            'daily_briefing.enabled' => ['sometimes', 'boolean'],
            'daily_briefing.hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
        ]);

        return response()->json(['data' => $this->settings->put('automation', $data, $user->id)]);
    }

    /**
     * Saves the AI services, in the order they are tried. Older screens send a
     * single provider (provider, model, base_url, api_key); that still works.
     */
    public function updateProvider(Request $request, AiProvider $ai)
    {
        $user = $this->staff($request->user(), true);
        $data = $request->validate([
            'connections' => ['sometimes', 'array', 'max:'.AiProvider::MAX_CONNECTIONS],
            'connections.*.id' => ['nullable', 'string', 'max:16'],
            'connections.*.preset' => ['required', Rule::in(array_keys(AiProvider::PRESETS))],
            'connections.*.model' => ['nullable', 'string', 'max:100'],
            'connections.*.base_url' => ['nullable', 'url:http,https', 'max:255'],
            'connections.*.api_key' => ['nullable', 'string', 'max:500'],
            'connections.*.on' => ['sometimes', 'boolean'],
            'provider' => ['required_without:connections', Rule::in(AiProvider::PROVIDERS)],
            'model' => ['nullable', 'string', 'max:100'],
            'base_url' => ['nullable', 'url:http,https', 'max:255'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'use_for_chat' => ['sometimes', 'boolean'],
            'use_for_insights' => ['sometimes', 'boolean'],
        ]);
        foreach ((array) $request->input('connections', []) as $i => $row) {
            // An absent api_key keeps the saved key; validation turns '' into null, so read the raw input.
            if (is_array($row) && array_key_exists('api_key', $row)) {
                $data['connections'][$i]['api_key'] = (string) ($row['api_key'] ?? '');
            } else {
                unset($data['connections'][$i]['api_key']);
            }
            if (($data['connections'][$i]['preset'] ?? '') === 'custom' && empty($data['connections'][$i]['base_url'])) {
                abort(422, 'Add the API address for "Other OpenAI-style service".');
            }
        }
        if (! array_key_exists('connections', $data)) {
            $data['model'] = (string) ($data['model'] ?? '');
            $data['base_url'] = (string) ($data['base_url'] ?? '');
            if (! array_key_exists('api_key', $request->all())) {
                unset($data['api_key']);
            }
        }

        return response()->json(['data' => $ai->save($data, $user->id)]);
    }

    /** Tries each AI service once and says which ones answer. */
    public function testProvider(Request $request, AiProvider $ai)
    {
        $user = $this->staff($request->user(), true);
        if (! $ai->enabled()) {
            return response()->json(['ok' => false, 'message' => 'No AI connection is set up. Everything keeps working with the built-in rules.', 'results' => []], 422);
        }
        $results = $ai->testAll($user->id);
        $ok = collect($results)->where('ok', true)->count();
        $message = count($results) === 1
            ? $results[0]['message']
            : "{$ok} of ".count($results).' AI services answered. '.collect($results)->map(fn ($r) => $r['label'].': '.($r['ok'] ? 'connected' : $r['message']))->implode(' ');

        return response()->json(['ok' => $ok > 0, 'message' => $message, 'results' => $results], $ok > 0 ? 200 : 422);
    }

    public function ask(Request $request, AskDataService $ask)
    {
        $user = $this->staff($request->user());
        $data = $request->validate(['question' => ['required', 'string', 'min:3', 'max:300']]);

        return response()->json(['data' => $ask->ask($data['question'], $user->id)]);
    }

    public function briefing(Request $request, BriefingService $briefing)
    {
        $user = $this->staff($request->user());

        return response()->json(['data' => $briefing->build(null, $user->id)]);
    }

    public function runNow(Request $request, AutoTicketingService $ticketing)
    {
        $this->staff($request->user());
        $t = $ticketing->run();
        $n = $this->engine->runTimed();

        return response()->json(['data' => $t + ['rule_actions' => $n, 'queue' => $this->queue(), 'runs' => $this->recentRuns()]]);
    }

    // ---- workflow rules ------------------------------------------------------

    public function rules(Request $request)
    {
        $this->staff($request->user());

        $rules = WorkflowRule::query()->orderByDesc('is_enabled')->orderBy('id')->get();

        return response()->json(['data' => $rules, 'meta' => [
            'total' => $rules->count(),
            'triggers' => WorkflowEngine::TRIGGERS,
            'actions' => WorkflowEngine::ACTIONS,
            'recipes' => collect(WorkflowEngine::recipes())->map(fn ($r) => ['recipe' => $r['recipe'], 'name' => $r['name'], 'trigger' => $r['trigger'],
                'installed' => WorkflowRule::query()->where('recipe', $r['recipe'])->exists()])->values(),
            'placeholders' => ['customer_name', 'booking_code', 'service', 'amount', 'currency', 'travel_date', 'manage_url', 'brand_name', 'support_phone'],
        ]]);
    }

    public function storeRule(Request $request)
    {
        $user = $this->staff($request->user());
        if ($request->filled('recipe')) {
            $recipe = collect(WorkflowEngine::recipes())->firstWhere('recipe', $request->input('recipe'));
            abort_unless($recipe, 422, 'Unknown recipe.');
            $rule = WorkflowRule::query()->create($recipe + ['is_enabled' => (bool) $request->boolean('enable'), 'created_by' => $user->id]);

            return response()->json(['data' => $rule], 201);
        }
        $rule = WorkflowRule::query()->create($this->validated($request) + ['created_by' => $user->id]);

        return response()->json(['data' => $rule], 201);
    }

    public function updateRule(Request $request, int $rule)
    {
        $this->staff($request->user());
        $model = WorkflowRule::query()->findOrFail($rule);
        if ($request->keys() === ['is_enabled']) {
            $model->update(['is_enabled' => $request->boolean('is_enabled')]);
        } else {
            $model->update($this->validated($request));
        }

        return response()->json(['data' => $model->fresh()]);
    }

    public function destroyRule(Request $request, int $rule)
    {
        $this->staff($request->user());
        WorkflowRule::query()->findOrFail($rule)->delete();

        return response()->json(['ok' => true]);
    }

    public function previewRule(Request $request, int $rule)
    {
        $this->staff($request->user());

        return response()->json(['data' => $this->engine->preview(WorkflowRule::query()->findOrFail($rule), (int) $request->input('days', 30))]);
    }

    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'trigger' => ['required', Rule::in(array_keys(WorkflowEngine::TRIGGERS))],
            'is_enabled' => ['sometimes', 'boolean'],
            'conditions' => ['nullable', 'array'],
            'conditions.modules' => ['nullable', 'array'],
            'conditions.modules.*' => [Rule::in(array_keys(Booking::MODULE_CODES))],
            'conditions.channels' => ['nullable', 'array'],
            'conditions.channels.*' => [Rule::in(Booking::CHANNELS)],
            'conditions.min_amount' => ['nullable', 'numeric', 'min:0'],
            'conditions.max_amount' => ['nullable', 'numeric', 'min:0'],
            'conditions.international' => ['nullable', Rule::in(['any', 'yes', 'no'])],
            'conditions.min_risk_score' => ['nullable', 'integer', 'min:0', 'max:100'],
            'conditions.wait' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'actions' => ['required', 'array', 'min:1', 'max:6'],
            'actions.*.type' => ['required', Rule::in(array_keys(WorkflowEngine::ACTIONS))],
            'actions.*.channels' => ['nullable', 'array'],
            'actions.*.channels.*' => [Rule::in(['email', 'sms', 'whatsapp'])],
            'actions.*.subject' => ['nullable', 'string', 'max:191'],
            'actions.*.body' => ['nullable', 'string', 'max:2000'],
            'actions.*.text' => ['nullable', 'string', 'max:1000'],
            'actions.*.tag' => ['nullable', 'string', 'max:40'],
            'actions.*.priority' => ['nullable', Rule::in(['low', 'normal', 'high'])],
        ]);
        foreach ($data['actions'] as $a) {
            if ($a['type'] === 'message_customer' && trim((string) ($a['body'] ?? '')) === '') {
                abort(422, 'A customer message needs some text.');
            }
            if ($a['type'] === 'cancel_hold' && $data['trigger'] !== 'hold_unpaid') {
                abort(422, 'Cancelling a hold only works with the "Held but not paid" trigger.');
            }
        }
        $data['conditions'] = array_filter($data['conditions'] ?? [], fn ($v) => $v !== null && $v !== '' && $v !== []);

        return $data;
    }

    // ---- helpers --------------------------------------------------------------

    protected function queue(): array
    {
        return Booking::withoutTenantScope()->whereIn('status', [Booking::STATUS_FAILED, Booking::STATUS_CONFIRMED])
            ->where('metadata', 'like', '%auto_ticketing%')->latest('updated_at')->limit(30)->get()
            ->map(function ($b) {
                $s = ($b->metadata ?? [])['auto_ticketing'] ?? [];

                return ['id' => $b->id, 'booking_code' => $b->booking_code, 'module' => $b->module, 'status' => $b->status, 'amount' => (float) $b->total_amount,
                    'attempts' => (int) ($s['attempts'] ?? 0), 'state' => $s['state'] ?? null, 'next_at' => $s['next_at'] ?? null, 'last_error' => $s['last_error'] ?? null];
            })->filter(fn ($r) => $r['state'] !== 'done')->values()->all();
    }

    protected function recentRuns(): array
    {
        return WorkflowRun::query()->latest('id')->limit(40)->get()->map(fn ($r) => [
            'id' => $r->id, 'kind' => $r->kind, 'outcome' => $r->outcome, 'summary' => $r->summary, 'booking_id' => $r->booking_id,
            'booking_code' => $r->booking_id ? Booking::withoutTenantScope()->whereKey($r->booking_id)->value('booking_code') : null,
            'at' => $r->created_at?->toIso8601String(),
        ])->all();
    }

    protected function staff(?User $user, bool $superOnly = false): User
    {
        abort_unless($user && ($superOnly ? $user->isSuperAdmin() : $user->isPlatformStaff()), 403, $superOnly ? 'Only a super admin can change the AI connection.' : 'Only platform staff can use AI & automation.');

        return $user;
    }
}
