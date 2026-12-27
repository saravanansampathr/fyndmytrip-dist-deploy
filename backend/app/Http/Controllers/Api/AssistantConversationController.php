<?php

namespace App\Http\Controllers\Api;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Models\AssistantMessage;
use App\Domains\Assistant\Services\AiPlanner;
use App\Domains\Assistant\Services\AssistantEngine;
use App\Domains\Assistant\Services\AssistantSettings;
use App\Domains\Assistant\Services\ConversationFinder;
use App\Domains\Assistant\Services\LanguageDetector;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The travel assistant for the website widget and the phone app.
 *
 *   GET  /assistant/config                       is it on, brand, languages, starter chips
 *   POST /assistant/messages                     send a message, get the reply
 *   GET  /assistant/conversations/{uuid}         the chat so far (and any reply from staff)
 *
 * The conversation uuid is the only key a visitor holds; it is random and
 * tied to the site (and to the login, once signed in). See AssistantEngine
 * for what the assistant can and cannot do.
 */
class AssistantConversationController extends Controller
{
    public function config(Request $request, AssistantSettings $settings, AiPlanner $planner)
    {
        $channel = $request->query('channel') === 'app' ? 'app' : 'web';
        $site = app(TenantContext::class)->get();
        $probe = new AssistantConversation(['tenant_id' => $site?->id, 'channel' => $channel]);

        return response()->json(['data' => [
            'enabled' => $settings->channelOn($channel),
            'brand' => app(AssistantEngine::class)->brand($probe),
            'name' => app(AssistantEngine::class)->assistantName($probe),
            'ai' => $planner->enabled(),
            'languages' => LanguageDetector::SUPPORTED,
            'chips' => app(AssistantEngine::class)->starterChips(),
        ]]);
    }

    public function message(Request $request, AssistantEngine $engine, ConversationFinder $finder, AssistantSettings $settings)
    {
        $data = $request->validate([
            'conversation_id' => ['nullable', 'uuid'],
            'message' => ['required', 'string', 'max:'.AssistantEngine::MAX_INPUT],
            'channel' => ['sometimes', Rule::in(['web', 'app'])],
            'language' => ['nullable', Rule::in(array_keys(LanguageDetector::SUPPORTED))],
        ]);
        $channel = $data['channel'] ?? 'web';
        abort_unless($settings->channelOn($channel), 503, 'The travel assistant is switched off.');

        $user = $request->user('sanctum');
        $site = app(TenantContext::class)->get();
        $c = $finder->forWidget($data['conversation_id'] ?? null, $channel, $site, $user, $request->ip());

        return response()->json(['data' => $engine->handle($c, $data['message'], [
            'user' => $user, 'site' => $site, 'language' => $data['language'] ?? null,
        ])]);
    }

    public function show(Request $request, string $uuid)
    {
        $site = app(TenantContext::class)->get();
        $user = $request->user('sanctum');
        $c = AssistantConversation::query()->where('uuid', $uuid)->whereIn('channel', ['web', 'app'])->first();
        abort_unless($c && (int) $c->tenant_id === (int) $site?->id && ($c->user_id === null || (int) $c->user_id === (int) $user?->id), 404);

        $messages = AssistantMessage::query()->where('conversation_id', $c->id)
            ->when($request->query('after'), fn ($q, $after) => $q->where('id', '>', (int) $after))
            ->orderByDesc('id')->limit(40)->get(['id', 'role', 'text', 'meta', 'created_at'])->reverse()->values()
            ->map(fn ($m) => ['id' => $m->id, 'role' => $m->role, 'text' => $m->text, 'actions' => $m->meta['actions'] ?? [], 'at' => $m->created_at?->toIso8601String()]);

        return response()->json(['data' => [
            'conversation_id' => $c->uuid, 'status' => $c->status, 'language' => $c->language, 'messages' => $messages,
        ]]);
    }
}
