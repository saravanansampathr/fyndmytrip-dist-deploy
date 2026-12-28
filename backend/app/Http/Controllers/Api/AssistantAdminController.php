<?php

namespace App\Http\Controllers\Api;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Models\AssistantMessage;
use App\Domains\Assistant\Services\AssistantSettings;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff side of the travel assistant.
 *
 *   GET  /admin/assistant/conversations          list (filter: status, channel); handed-off first
 *   GET  /admin/assistant/conversations/{id}     one conversation with its messages
 *   POST /admin/assistant/conversations/{id}/reply   a staff reply (shown in the website/app chat)
 *   POST /admin/assistant/conversations/{id}/close
 *   GET  /admin/assistant/settings               PUT (super admin) to change
 *
 * Platform staff see every site's conversations; a partner admin sees only
 * the conversations of their own account and the accounts under it.
 */
class AssistantAdminController extends Controller
{
    public function index(Request $request)
    {
        $q = $this->scoped($request->user());
        $q->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('channel'), fn ($q, $ch) => $q->where('channel', $ch));

        $page = $q->orderByRaw("case when status = 'handoff' then 0 else 1 end")->orderByDesc('last_message_at')
            ->paginate(min(100, max(10, (int) $request->query('per_page', 25))));

        return response()->json($page->through(fn (AssistantConversation $c) => [
            'id' => $c->id, 'channel' => $c->channel, 'status' => $c->status, 'language' => $c->language,
            'handoff_reason' => $c->handoff_reason, 'lead_id' => $c->lead_id, 'support_ticket_id' => $c->support_ticket_id,
            'message_count' => $c->message_count, 'last_message_at' => $c->last_message_at?->toIso8601String(), 'tenant_id' => $c->tenant_id,
        ]));
    }

    public function show(Request $request, int $id)
    {
        $c = $this->scoped($request->user())->findOrFail($id);

        return response()->json(['data' => $c->toArray() + [
            'messages' => $c->messages()->get(['id', 'role', 'text', 'intent', 'meta', 'created_at']),
        ]]);
    }

    public function reply(Request $request, int $id)
    {
        $c = $this->scoped($request->user())->findOrFail($id);
        $data = $request->validate(['text' => ['required', 'string', 'max:1000']]);
        $m = AssistantMessage::query()->create(['conversation_id' => $c->id, 'role' => 'staff', 'text' => $data['text'], 'meta' => ['by' => $request->user()->id]]);
        $c->update(['status' => AssistantConversation::STATUS_HANDOFF, 'last_message_at' => now(), 'message_count' => $c->message_count + 1]);

        return response()->json(['data' => ['id' => $m->id]], 201);
    }

    public function close(Request $request, int $id)
    {
        $c = $this->scoped($request->user())->findOrFail($id);
        $c->update(['status' => AssistantConversation::STATUS_CLOSED, 'state' => null]);

        return response()->json(['data' => ['status' => $c->status]]);
    }

    public function settings(Request $request, AssistantSettings $settings)
    {
        $this->scoped($request->user());

        return response()->json(['data' => $settings->publicView()]);
    }

    public function updateSettings(Request $request, AssistantSettings $settings)
    {
        $user = $request->user();
        abort_unless($user?->isSuperAdmin(), 403, 'Only a super admin can change the assistant settings.');
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.*' => ['boolean'],
            'keep_days' => ['sometimes', 'integer', 'min:7', 'max:730'],
            'voice' => ['sometimes', 'array'],
            'voice.provider' => ['sometimes', Rule::in(['none', 'hosted', 'plivo'])],
            'voice.tool_secret' => ['sometimes', 'nullable', 'string', 'min:24', 'max:200'],
            'voice.plivo_auth_token' => ['sometimes', 'nullable', 'string', 'max:200'],
            'voice.transfer_number' => ['sometimes', 'nullable', 'regex:/^\+[1-9]\d{7,14}$/'],
            'voice.language' => ['sometimes', Rule::in(['en-IN', 'hi-IN', 'ta-IN', 'te-IN', 'kn-IN', 'ml-IN', 'bn-IN', 'mr-IN', 'gu-IN'])],
        ]);
        if (isset($data['channels'])) {
            $data['channels'] = array_intersect_key($data['channels'], array_flip(AssistantConversation::CHANNELS));
        }

        return response()->json(['data' => $settings->save($data, $user->id)]);
    }

    protected function scoped(?User $user)
    {
        abort_unless($user && ($user->isPlatformStaff() || $user->role === User::ROLE_PARTNER_ADMIN), 403, 'Only staff can see assistant conversations.');
        $q = AssistantConversation::query();
        if (! $user->isPlatformStaff()) {
            $ids = $user->tenant ? app(TenantService::class)->getDescendantIdsRobust($user->tenant) : [];
            $q->whereIn('tenant_id', $ids ?: [-1]);
        }

        return $q;
    }
}
