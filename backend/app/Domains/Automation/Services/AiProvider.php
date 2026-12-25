<?php

namespace App\Domains\Automation\Services;

use App\Domains\Reporting\Models\AiInteractionLog;
use App\Domains\Settings\Services\SettingsService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional "bring your own AI" connection. Nothing in the product needs it:
 * every AI feature has a built-in, rules-and-statistics answer. When the
 * owner adds a key (or points it at a free self-hosted model), it is used
 * to word answers more naturally and to understand unusual questions.
 *
 * Providers:
 *  - gemini: Google AI Studio key (has a free tier).
 *  - openai: any OpenAI-style chat API, by base URL: OpenAI, Groq,
 *    OpenRouter, Together, or a self-hosted Ollama / LM Studio / vLLM
 *    (e.g. http://localhost:11434/v1; no key, no cost).
 *  - anthropic: Claude API key.
 */
class AiProvider
{
    public const PROVIDERS = ['none', 'gemini', 'openai', 'anthropic'];

    public const DEFAULT_MODELS = ['gemini' => 'gemini-1.5-flash', 'openai' => 'gpt-4o-mini', 'anthropic' => 'claude-haiku-5-5'];

    public function __construct(protected SettingsService $settings) {}

    public function config(): array
    {
        $c = $this->settings->get('ai');
        $key = '';
        if (! empty($c['api_key'])) {
            try {
                $key = Crypt::decryptString($c['api_key']);
            } catch (Throwable) {
                $key = '';
            }
        }
        $provider = in_array($c['provider'] ?? 'none', self::PROVIDERS, true) ? $c['provider'] : 'none';
        // The old storefront setting (GEMINI_API_KEY in .env) still works.
        if ($provider === 'none' && config('services.assistant.gemini_key')) {
            $provider = 'gemini';
            $key = (string) config('services.assistant.gemini_key');
        }

        return [
            'provider' => $provider,
            'model' => trim((string) ($c['model'] ?? '')) ?: (self::DEFAULT_MODELS[$provider] ?? ''),
            'base_url' => rtrim(trim((string) ($c['base_url'] ?? '')), '/'),
            'key' => $key,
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
        if ($c['provider'] !== 'openai' && $c['key'] === '') {
            return false;
        }
        if ($c['provider'] === 'openai' && $c['key'] === '' && $c['base_url'] === '') {
            return false;
        }

        return $use === null || ! empty($c['use_for_'.$use]);
    }

    /** Public view of the settings (the key is never sent back). */
    public function publicConfig(): array
    {
        $c = $this->config();
        $saved = $this->settings->get('ai');

        return [
            'provider' => $saved['provider'] ?? 'none',
            'model' => $saved['model'] ?? '',
            'base_url' => $saved['base_url'] ?? '',
            'has_key' => ! empty($saved['api_key']),
            'key_hint' => $c['key'] !== '' ? '••••'.substr($c['key'], -4) : null,
            'use_for_chat' => $c['use_for_chat'],
            'use_for_insights' => $c['use_for_insights'],
            'active' => $this->enabled(),
            'env_fallback' => ($saved['provider'] ?? 'none') === 'none' && (bool) config('services.assistant.gemini_key'),
            'default_models' => self::DEFAULT_MODELS,
        ];
    }

    public function save(array $data, ?int $userId): array
    {
        $values = array_intersect_key($data, array_flip(['provider', 'model', 'base_url', 'use_for_chat', 'use_for_insights']));
        if (array_key_exists('api_key', $data) && $data['api_key'] !== null) {
            $values['api_key'] = $data['api_key'] === '' ? '' : Crypt::encryptString((string) $data['api_key']);
        }
        $this->settings->put('ai', $values, $userId);

        return $this->publicConfig();
    }

    /**
     * One reply from the configured model, or null (not set up, quota, network).
     *
     * @param  array<int, array{role: string, text: string}>  $messages  role user|assistant
     */
    public function complete(string $system, array $messages, int $maxTokens = 300, string $feature = 'chat', ?int $userId = null): ?string
    {
        $c = $this->config();
        if ($c['provider'] === 'none') {
            return null;
        }
        $start = microtime(true);
        try {
            $reply = match ($c['provider']) {
                'gemini' => $this->gemini($c, $system, $messages, $maxTokens),
                'openai' => $this->openai($c, $system, $messages, $maxTokens),
                'anthropic' => $this->anthropic($c, $system, $messages, $maxTokens),
                default => null,
            };
        } catch (Throwable $e) {
            Log::warning("AI provider {$c['provider']} failed: ".$e->getMessage());
            $reply = null;
        }
        try {
            AiInteractionLog::withoutGlobalScopes()->create([
                'tenant_id' => \App\Domains\Tenancy\Models\Tenant::query()->where('type', \App\Domains\Tenancy\Models\Tenant::TYPE_MASTER)->value('id'),
                'user_id' => $userId, 'feature' => $feature === 'chat' ? 'chatbot' : 'search_nlp',
                'input_summary' => mb_substr((string) (end($messages)['text'] ?? ''), 0, 200),
                'output_summary' => $reply === null ? '(no reply)' : mb_substr($reply, 0, 200),
                'model_used' => mb_substr($c['provider'].':'.$c['model'], 0, 100),
                'latency_ms' => (int) ((microtime(true) - $start) * 1000),
            ]);
        } catch (Throwable) {
        }

        return $reply !== null ? trim($reply) : null;
    }

    protected function gemini(array $c, string $system, array $messages, int $max): ?string
    {
        $contents = array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['text']]]], $messages);
        $r = Http::timeout(15)->withHeaders(['x-goog-api-key' => $c['key']])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$c['model']}:generateContent", [
                'contents' => $contents,
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'generationConfig' => ['maxOutputTokens' => $max, 'temperature' => 0.3],
            ]);

        return $r->successful() ? $r->json('candidates.0.content.parts.0.text') : $this->fail($r);
    }

    protected function openai(array $c, string $system, array $messages, int $max): ?string
    {
        $base = $c['base_url'] ?: 'https://api.openai.com/v1';
        $req = Http::timeout(30);
        if ($c['base_url'] !== '') {
            // A typed address must be on the public internet, connected to as checked.
            $req = $req->withOptions(\App\Support\Security\UrlGuard::pinnedOptions($base, true));
        }
        if ($c['key'] !== '') {
            $req = $req->withToken($c['key']);
        }
        $r = $req->post($base.'/chat/completions', [
            'model' => $c['model'],
            'messages' => [['role' => 'system', 'content' => $system], ...array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $m['text']], $messages)],
            'max_tokens' => $max,
            'temperature' => 0.3,
        ]);

        return $r->successful() ? $r->json('choices.0.message.content') : $this->fail($r);
    }

    protected function anthropic(array $c, string $system, array $messages, int $max): ?string
    {
        $r = Http::timeout(30)->withOptions($c['base_url'] !== '' ? \App\Support\Security\UrlGuard::pinnedOptions($c['base_url'], true) : [])->withHeaders(['x-api-key' => $c['key'], 'anthropic-version' => '2023-06-01'])
            ->post(($c['base_url'] ?: 'https://api.anthropic.com').'/v1/messages', [
                'model' => $c['model'],
                'system' => $system,
                'max_tokens' => $max,
                'messages' => array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $m['text']], $messages),
            ]);

        return $r->successful() ? $r->json('content.0.text') : $this->fail($r);
    }

    protected function fail($r): ?string
    {
        Log::warning('AI provider returned '.$r->status().': '.mb_substr($r->body(), 0, 300));

        return null;
    }
}
