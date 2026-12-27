<?php

namespace App\Domains\Automation\Services;

use App\Domains\Reporting\Models\AiInteractionLog;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Optional "bring your own AI" connection. Nothing in the product needs it:
 * every AI feature has a built-in, rules-and-statistics answer.
 *
 * The owner can add several AI services in order (Admin → AI & automation →
 * Your AI). Each request goes to the first one that is ready. When a service
 * says its free limit is used up (HTTP 429), refuses the key, or is down, it
 * rests for a while and the next one answers, so free plans can be stacked:
 * for example Cerebras, then Groq, then Gemini, then OpenRouter.
 *
 * Service types:
 *  - gemini: Google AI Studio key.
 *  - openai: any OpenAI-style chat API, by base URL: OpenAI, Groq, Cerebras,
 *    OpenRouter, xAI (Grok), Mistral, Together, or a self-hosted Ollama /
 *    LM Studio / vLLM (no key, no cost).
 *  - anthropic: Claude API key.
 */
class AiProvider
{
    public const PROVIDERS = ['none', 'gemini', 'openai', 'anthropic'];

    public const DEFAULT_MODELS = ['gemini' => 'gemini-2.5-flash-lite', 'openai' => 'gpt-4o-mini', 'anthropic' => 'claude-haiku-5-5'];

    /** How many services can be stacked. */
    public const MAX_CONNECTIONS = 8;

    /** A chat customer waits for the answer, so the whole chain gets this long. */
    protected const BUDGET_SECONDS = 25;

    /**
     * Ready-made settings for well-known services. 'free' is shown in the
     * admin as a hint; the service's own console has the exact numbers.
     */
    public const PRESETS = [
        'cerebras' => ['label' => 'Cerebras', 'type' => 'openai', 'base_url' => 'https://api.cerebras.ai/v1', 'model' => 'gpt-oss-120b',
            'free' => 'Free plan with a daily token allowance.'],
        'groq' => ['label' => 'Groq', 'type' => 'openai', 'base_url' => 'https://api.groq.com/openai/v1', 'model' => 'openai/gpt-oss-20b',
            'free' => 'Free plan with daily limits per model.'],
        'gemini' => ['label' => 'Google Gemini', 'type' => 'gemini', 'base_url' => '', 'model' => 'gemini-2.5-flash-lite',
            'free' => 'Free plan with daily limits. On the free plan Google may use chats to improve its products.'],
        'openrouter' => ['label' => 'OpenRouter', 'type' => 'openai', 'base_url' => 'https://openrouter.ai/api/v1', 'model' => '',
            'free' => 'Free models end in ":free"; a small daily limit, higher after a one-time top-up.'],
        'xai' => ['label' => 'xAI Grok', 'type' => 'openai', 'base_url' => 'https://api.x.ai/v1', 'model' => '',
            'free' => 'Starter credits for new accounts, then paid per use.'],
        'openai' => ['label' => 'OpenAI', 'type' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini',
            'free' => 'Paid per use.'],
        'mistral' => ['label' => 'Mistral', 'type' => 'openai', 'base_url' => 'https://api.mistral.ai/v1', 'model' => 'mistral-small-latest',
            'free' => 'Paid per use.'],
        'anthropic' => ['label' => 'Anthropic Claude', 'type' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'model' => 'claude-haiku-5-5',
            'free' => 'Paid per use.'],
        'custom' => ['label' => 'Other OpenAI-style service or your own server', 'type' => 'openai', 'base_url' => '', 'model' => '',
            'free' => 'Any OpenAI-style address, e.g. a self-hosted Ollama (free, no key).'],
    ];

    public function __construct(protected SettingsService $settings) {}

    // ---- settings -------------------------------------------------------------------

    /**
     * The stacked services, in order, with keys decrypted. Older settings with
     * a single provider (and GEMINI_API_KEY in .env) become a one-item list.
     *
     * @return array<int, array{id: string, preset: string, type: string, label: string, model: string, base_url: string, key: string, on: bool}>
     */
    public function connections(): array
    {
        $c = $this->settings->get('ai');
        $rows = is_array($c['connections'] ?? null) ? $c['connections'] : $this->legacyRows($c);
        $out = [];
        foreach (array_slice($rows, 0, self::MAX_CONNECTIONS) as $r) {
            $preset = isset(self::PRESETS[$r['preset'] ?? '']) ? $r['preset'] : 'custom';
            $p = self::PRESETS[$preset];
            $out[] = [
                'id' => (string) ($r['id'] ?? Str::random(8)),
                'preset' => $preset,
                'type' => $p['type'],
                'label' => $p['label'],
                'model' => trim((string) ($r['model'] ?? '')) ?: $p['model'],
                'base_url' => rtrim(trim((string) ($r['base_url'] ?? '')) ?: $p['base_url'], '/'),
                'key' => $this->decrypt($r['api_key'] ?? ''),
                'on' => (bool) ($r['on'] ?? true),
            ];
        }
        if (! $out && config('services.assistant.gemini_key')) {
            $p = self::PRESETS['gemini'];
            $out[] = ['id' => 'env', 'preset' => 'gemini', 'type' => 'gemini', 'label' => $p['label'], 'model' => $p['model'],
                'base_url' => '', 'key' => (string) config('services.assistant.gemini_key'), 'on' => true];
        }

        return $out;
    }

    /** Old single-provider settings as a list (kept so saved settings keep working). */
    protected function legacyRows(array $c): array
    {
        $provider = $c['provider'] ?? 'none';
        if (! in_array($provider, ['gemini', 'openai', 'anthropic'], true)) {
            return [];
        }
        $base = rtrim(trim((string) ($c['base_url'] ?? '')), '/');
        $preset = $provider;
        if ($provider === 'openai') {
            $preset = 'openai';
            foreach (self::PRESETS as $k => $p) {
                if ($base !== '' && $p['base_url'] !== '' && str_starts_with($base, $p['base_url'])) {
                    $preset = $k;
                }
            }
            if ($base !== '' && $preset === 'openai' && $base !== self::PRESETS['openai']['base_url']) {
                $preset = 'custom';
            }
        }
        $model = trim((string) ($c['model'] ?? '')) ?: (self::DEFAULT_MODELS[$provider] ?? '');

        return [['id' => 'main', 'preset' => $preset, 'model' => $model, 'base_url' => $base, 'api_key' => $c['api_key'] ?? '', 'on' => true]];
    }

    protected function decrypt(?string $v): string
    {
        if (! $v) {
            return '';
        }
        try {
            return Crypt::decryptString($v);
        } catch (Throwable) {
            return '';
        }
    }

    /** A service can be called: switched on, with a key (or a self-hosted address). */
    protected function usable(array $c): bool
    {
        if (! $c['on'] || $c['model'] === '') {
            return false;
        }

        return $c['key'] !== '' || ($c['preset'] === 'custom' && $c['base_url'] !== '');
    }

    /** The first usable service, in the old single-provider shape (for older callers). */
    public function config(): array
    {
        $c = $this->settings->get('ai');
        $first = collect($this->connections())->first(fn ($x) => $this->usable($x));

        return [
            'provider' => $first['type'] ?? 'none',
            'model' => $first['model'] ?? '',
            'base_url' => $first['base_url'] ?? '',
            'key' => $first['key'] ?? '',
            'use_for_chat' => (bool) ($c['use_for_chat'] ?? true),
            'use_for_insights' => (bool) ($c['use_for_insights'] ?? true),
        ];
    }

    public function enabled(?string $use = null): bool
    {
        $c = $this->config();
        if ($c['provider'] === 'none') {
            return false;
        }

        return $use === null || ! empty($c['use_for_'.$use]);
    }

    /** Public view of the settings (keys are never sent back). */
    public function publicConfig(): array
    {
        $c = $this->config();
        $saved = $this->settings->get('ai');
        $rows = array_map(fn ($x) => [
            'id' => $x['id'],
            'preset' => $x['preset'],
            'label' => $x['label'],
            'model' => $x['model'],
            'base_url' => $x['preset'] === 'custom' ? $x['base_url'] : '',
            'has_key' => $x['key'] !== '',
            'key_hint' => $x['key'] !== '' ? '••••'.substr($x['key'], -4) : null,
            'on' => $x['on'],
            'ready' => $this->usable($x),
            'resting_until' => $this->restingUntil($x)?->toIso8601String(),
            'from_env' => $x['id'] === 'env',
        ], $this->connections());
        $first = $rows[0] ?? null;

        return [
            // The first service in the old fields, for older screens.
            'provider' => $c['provider'] !== 'none' ? $c['provider'] : ($saved['provider'] ?? 'none'),
            'model' => $first['model'] ?? '',
            'base_url' => $c['base_url'],
            'has_key' => (bool) ($first['has_key'] ?? false),
            'key_hint' => $first['key_hint'] ?? null,
            'connections' => array_values(array_filter($rows, fn ($r) => ! $r['from_env'])),
            'presets' => array_map(fn ($p) => ['label' => $p['label'], 'model' => $p['model'], 'free' => $p['free'], 'needs_address' => $p['type'] === 'openai' && $p['base_url'] === ''], self::PRESETS),
            'use_for_chat' => $c['use_for_chat'],
            'use_for_insights' => $c['use_for_insights'],
            'active' => $this->enabled(),
            'env_fallback' => ! is_array($saved['connections'] ?? null) && ($saved['provider'] ?? 'none') === 'none' && (bool) config('services.assistant.gemini_key'),
            'default_models' => self::DEFAULT_MODELS,
        ];
    }

    /**
     * Saves the list of services. A row without api_key keeps the key saved
     * for the same id; api_key '' removes it. Older single-provider input
     * (provider, model, base_url, api_key) is turned into a one-row list.
     */
    public function save(array $data, ?int $userId): array
    {
        $saved = $this->settings->get('ai');
        $old = collect(is_array($saved['connections'] ?? null) ? $saved['connections'] : $this->legacyRows($saved))->keyBy('id');

        if (! array_key_exists('connections', $data) && array_key_exists('provider', $data)) {
            $data['connections'] = $data['provider'] === 'none' ? [] : $this->legacyInput($data, $old->first());
        }

        $values = array_intersect_key($data, array_flip(['use_for_chat', 'use_for_insights']));
        if (array_key_exists('connections', $data)) {
            $rows = [];
            foreach (array_slice((array) $data['connections'], 0, self::MAX_CONNECTIONS) as $r) {
                $id = preg_match('/^[A-Za-z0-9]{1,16}$/', (string) ($r['id'] ?? '')) ? $r['id'] : Str::random(8);
                $preset = isset(self::PRESETS[$r['preset'] ?? '']) ? $r['preset'] : 'custom';
                $key = $old[$id]['api_key'] ?? '';
                if (array_key_exists('api_key', $r) && $r['api_key'] !== null) {
                    $key = $r['api_key'] === '' ? '' : Crypt::encryptString((string) $r['api_key']);
                }
                $rows[] = [
                    'id' => $id,
                    'preset' => $preset,
                    'model' => trim((string) ($r['model'] ?? '')),
                    'base_url' => $preset === 'custom' ? rtrim(trim((string) ($r['base_url'] ?? '')), '/') : '',
                    'api_key' => $key,
                    'on' => (bool) ($r['on'] ?? true),
                ];
            }
            $values['connections'] = $rows;
            // The old single-provider fields are no longer read once a list is saved.
            $values += ['provider' => null, 'model' => null, 'base_url' => null, 'api_key' => null];
        }
        $this->settings->put('ai', $values, $userId);

        return $this->publicConfig();
    }

    protected function legacyInput(array $data, ?array $old): array
    {
        $rows = $this->legacyRows(['provider' => $data['provider'], 'model' => $data['model'] ?? '', 'base_url' => $data['base_url'] ?? '']);
        $row = $rows[0];
        $row['id'] = $old['id'] ?? 'main';
        if (array_key_exists('api_key', $data) && $data['api_key'] !== null) {
            $row['api_key'] = (string) $data['api_key'];
        } else {
            unset($row['api_key']);
        }

        return [$row];
    }

    // ---- calling ----------------------------------------------------------------------

    /**
     * One reply from the first service that answers, or null (none set up,
     * all resting, or all failed).
     *
     * @param  array<int, array{role: string, text: string}>  $messages  role user|assistant
     */
    public function complete(string $system, array $messages, int $maxTokens = 300, string $feature = 'chat', ?int $userId = null): ?string
    {
        $start = microtime(true);
        $tried = [];
        $reply = null;
        $used = null;
        foreach ($this->connections() as $c) {
            if (! $this->usable($c) || $this->restingUntil($c)) {
                continue;
            }
            if (microtime(true) - $start > self::BUDGET_SECONDS) {
                break;
            }
            $tried[] = $c['preset'];
            try {
                $reply = match ($c['type']) {
                    'gemini' => $this->gemini($c, $system, $messages, $maxTokens),
                    'openai' => $this->openai($c, $system, $messages, $maxTokens),
                    'anthropic' => $this->anthropic($c, $system, $messages, $maxTokens),
                    default => null,
                };
            } catch (Throwable $e) {
                Log::warning("AI service {$c['preset']} failed: ".$e->getMessage());
                $this->rest($c, 120);
                $reply = null;
            }
            if (is_string($reply) && trim($reply) !== '') {
                $used = $c;
                break;
            }
            $reply = null;
        }
        if (! $tried) {
            return null;
        }
        try {
            AiInteractionLog::withoutGlobalScopes()->create([
                'tenant_id' => Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id'),
                'user_id' => $userId, 'feature' => $feature === 'chat' ? 'chatbot' : 'search_nlp',
                'input_summary' => mb_substr((string) (end($messages)['text'] ?? ''), 0, 200),
                'output_summary' => $reply === null ? '(no reply from '.implode(', ', $tried).')' : mb_substr($reply, 0, 200),
                'model_used' => mb_substr($used ? $used['preset'].':'.$used['model'] : implode('>', $tried), 0, 100),
                'latency_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);
        } catch (Throwable) {
        }

        return $reply !== null ? trim($reply) : null;
    }

    /**
     * Tries every usable service once (ignoring rests) and reports each.
     *
     * @return array<int, array{label: string, model: string, ok: bool, message: string}>
     */
    public function testAll(?int $userId = null): array
    {
        $out = [];
        foreach ($this->connections() as $c) {
            if (! $this->usable($c)) {
                continue;
            }
            Cache::forget($this->restKey($c));
            $msg = [['role' => 'user', 'text' => 'Test']];
            try {
                $reply = match ($c['type']) {
                    'gemini' => $this->gemini($c, 'Reply with exactly: Connected.', $msg, 20),
                    'openai' => $this->openai($c, 'Reply with exactly: Connected.', $msg, 20),
                    'anthropic' => $this->anthropic($c, 'Reply with exactly: Connected.', $msg, 20),
                    default => null,
                };
            } catch (Throwable $e) {
                $reply = null;
            }
            $resting = $this->restingUntil($c);
            $out[] = ['label' => $c['label'], 'model' => $c['model'], 'ok' => (bool) $reply,
                'message' => $reply ? 'Connected. The model replied: '.mb_substr(trim($reply), 0, 60)
                    : ($resting ? 'Its limit is used up or it is busy; it will be tried again after '.$resting->setTimezone('Asia/Kolkata')->format('j M, g:i A').' IST.'
                        : 'No reply. Check the key, model name and address.')];
        }

        return $out;
    }

    // ---- resting a service that is out of free requests, refuses the key, or is down --

    protected function restKey(array $c): string
    {
        return 'ai:rest:'.md5($c['preset'].'|'.$c['model'].'|'.$c['base_url'].'|'.substr(hash('sha256', $c['key']), 0, 12));
    }

    public function restingUntil(array $c): ?Carbon
    {
        $t = Cache::get($this->restKey($c));

        return $t ? Carbon::parse($t) : null;
    }

    protected function rest(array $c, int $seconds): void
    {
        $until = now()->addSeconds(max(5, min($seconds, 86400)));
        Cache::put($this->restKey($c), $until->toIso8601String(), $until);
    }

    /** Sets how long a service rests after an error reply. */
    protected function failed(array $c, $r): ?string
    {
        $status = $r->status();
        $body = mb_substr((string) $r->body(), 0, 600);
        Log::warning("AI service {$c['preset']} returned {$status}: ".mb_substr($body, 0, 300));
        if ($status === 429) {
            $retry = (int) $r->header('Retry-After');
            if ($retry > 0) {
                $this->rest($c, $retry);
            } elseif (preg_match('/per ?day|PerDay|daily|tokens per day|requests per day/i', $body)) {
                // Daily free limits reset at midnight Pacific time (Gemini) or within a day elsewhere.
                $this->rest($c, (int) now()->diffInSeconds(now('America/Los_Angeles')->addDay()->startOfDay(), true) + 60);
            } else {
                $this->rest($c, 60);
            }
        } elseif (in_array($status, [401, 402, 403], true)) {
            $this->rest($c, 3600);
        } elseif ($status >= 500 || $status === 408) {
            $this->rest($c, 120);
        } elseif ($status === 404) {
            // Model name not found: rest so every message does not wait on it.
            $this->rest($c, 3600);
        }

        return null;
    }

    /**
     * A typed or preset address must be on the public internet and is connected
     * to as checked (security pass 2's UrlGuard, where the server has it).
     */
    protected function pinned(string $url): array
    {
        return method_exists(\App\Support\Security\UrlGuard::class, 'pinnedOptions') ? \App\Support\Security\UrlGuard::pinnedOptions($url, true) : [];
    }

    protected function gemini(array $c, string $system, array $messages, int $max): ?string
    {
        $contents = array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['text']]]], $messages);
        $r = Http::timeout(12)->withHeaders(['x-goog-api-key' => $c['key']])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$c['model']}:generateContent", [
                'contents' => $contents,
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'generationConfig' => ['maxOutputTokens' => $max, 'temperature' => 0.3],
            ]);

        return $r->successful() ? $r->json('candidates.0.content.parts.0.text') : $this->failed($c, $r);
    }

    protected function openai(array $c, string $system, array $messages, int $max): ?string
    {
        $base = $c['base_url'] ?: self::PRESETS['openai']['base_url'];
        $req = Http::timeout(15)->withOptions($this->pinned($base));
        if ($c['key'] !== '') {
            $req = $req->withToken($c['key']);
        }
        $r = $req->post($base.'/chat/completions', [
            'model' => $c['model'],
            'messages' => [['role' => 'system', 'content' => $system], ...array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $m['text']], $messages)],
            'max_tokens' => $max,
            'temperature' => 0.3,
        ]);

        return $r->successful() ? $r->json('choices.0.message.content') : $this->failed($c, $r);
    }

    protected function anthropic(array $c, string $system, array $messages, int $max): ?string
    {
        $r = Http::timeout(15)->withOptions($this->pinned($c['base_url'] ?: self::PRESETS['anthropic']['base_url']))->withHeaders(['x-api-key' => $c['key'], 'anthropic-version' => '2023-06-01'])
            ->post(($c['base_url'] ?: self::PRESETS['anthropic']['base_url']).'/v1/messages', [
                'model' => $c['model'],
                'system' => $system,
                'max_tokens' => $max,
                'messages' => array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $m['text']], $messages),
            ]);

        return $r->successful() ? $r->json('content.0.text') : $this->failed($c, $r);
    }
}
