<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

/** Finds or opens the conversation for a channel. */
class ConversationFinder
{
    /** Web / app: the widget keeps the uuid; a uuid from another site or another login starts afresh. */
    public function forWidget(?string $uuid, string $channel, ?Tenant $site, ?User $user, ?string $ip): AssistantConversation
    {
        if ($uuid) {
            $c = AssistantConversation::query()->where('uuid', $uuid)->where('channel', $channel)->first();
            $userId = $user && ! $user->is_guest ? $user->id : null;
            if ($c && (int) $c->tenant_id === (int) $site?->id && ($c->user_id === null || (int) $c->user_id === (int) $userId)
                && $c->status !== AssistantConversation::STATUS_CLOSED && ($c->last_message_at === null || $c->last_message_at->gt(now()->subDay()))) {
                if ($userId && ! $c->user_id) {
                    $c->update(['user_id' => $userId]);
                }

                return $c;
            }
        }

        return AssistantConversation::query()->create([
            'tenant_id' => $site?->id, 'channel' => $channel, 'user_id' => $user && ! $user->is_guest ? $user->id : null,
            'status' => AssistantConversation::STATUS_OPEN, 'ip' => $ip,
        ]);
    }

    /**
     * WhatsApp / voice: one open conversation per number (or call) per site
     * for a day. The number is stored only as a keyed hash.
     */
    public function forExternal(string $channel, string $externalId, ?Tenant $site, string $language = 'en'): AssistantConversation
    {
        $ref = self::hashRef($externalId);
        $c = AssistantConversation::query()->where('channel', $channel)->where('external_ref', $ref)
            ->where('tenant_id', $site?->id)->where('status', '!=', AssistantConversation::STATUS_CLOSED)
            ->where('last_message_at', '>', now()->subDay())->latest('id')->first();

        return $c ?? AssistantConversation::query()->create([
            'tenant_id' => $site?->id, 'channel' => $channel, 'external_ref' => $ref, 'language' => $language,
            'status' => AssistantConversation::STATUS_OPEN, 'last_message_at' => now(),
        ]);
    }

    public static function hashRef(string $externalId): string
    {
        return hash_hmac('sha256', preg_replace('/\s+/', '', $externalId), (string) config('app.key'));
    }
}
