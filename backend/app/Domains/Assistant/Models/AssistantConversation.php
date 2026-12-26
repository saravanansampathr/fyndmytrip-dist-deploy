<?php

namespace App\Domains\Assistant\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One chat or call with the travel assistant. Not tenant-scoped by a global
 * scope on purpose: a public visitor has no login, so every read goes through
 * the conversation's unguessable uuid (public API) or the staff list, which
 * filters by the staff member's tenant tree itself.
 */
class AssistantConversation extends Model
{
    public const CHANNEL_WEB = 'web';
    public const CHANNEL_APP = 'app';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_VOICE = 'voice';

    public const CHANNELS = [self::CHANNEL_WEB, self::CHANNEL_APP, self::CHANNEL_WHATSAPP, self::CHANNEL_VOICE];

    public const STATUS_OPEN = 'open';
    public const STATUS_HANDOFF = 'handoff';
    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'uuid', 'tenant_id', 'channel', 'external_ref', 'user_id', 'language', 'status', 'handoff_reason',
        'lead_id', 'support_ticket_id', 'verified_booking_id', 'failed_lookups', 'message_count', 'state', 'ip',
        'last_message_at',
    ];

    protected $casts = [
        'state' => 'array',
        'last_message_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $c) {
            $c->uuid = $c->uuid ?: (string) Str::uuid();
        });
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id')->orderBy('id');
    }

    /** The last few turns, oldest first, as {role, text} for the AI. */
    public function recentTurns(int $limit = 6): array
    {
        return $this->messages()->getQuery()->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('id')->limit($limit)->get(['role', 'text'])
            ->reverse()->map(fn ($m) => ['role' => $m->role, 'text' => $m->text])->values()->all();
    }
}
