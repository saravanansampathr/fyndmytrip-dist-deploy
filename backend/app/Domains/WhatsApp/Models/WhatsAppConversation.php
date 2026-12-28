<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One customer's chat with one business number. Scoped by hand (not with
 * BelongsToTenant): the webhook has no signed-in user, and the inbox
 * decides which tenants a login may see (WhatsAppInboxController::scope).
 */
class WhatsAppConversation extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_WAITING_AGENT = 'waiting_agent';
    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_WAITING_AGENT, self::STATUS_CLOSED];

    /** Who the chat is with (ContactLinker): a traveller account, or one of the platform's agents. */
    public const CONTACT_CUSTOMER = 'customer';
    public const CONTACT_AGENT = 'agent';

    protected $table = 'whatsapp_conversations';

    protected $fillable = [
        'tenant_id', 'gateway_config_id', 'wa_id', 'profile_name', 'user_id', 'contact_type', 'agent_tenant_id', 'lead_id', 'booking_id',
        'status', 'bot_active', 'assigned_to_user_id', 'team_id', 'bot_state', 'last_inbound_at', 'last_message_at',
        'last_message_preview', 'unread_count', 'opted_out_at', 'marketing_opt_in_at', 'marketing_opt_in_source',
    ];

    protected $casts = [
        'bot_active' => 'boolean',
        'last_inbound_at' => 'datetime',
        'last_message_at' => 'datetime',
        'opted_out_at' => 'datetime',
        'marketing_opt_in_at' => 'datetime',
        'unread_count' => 'integer',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'conversation_id');
    }

    /** Free messages are allowed for 24 hours after the customer last wrote. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null
            && $this->last_inbound_at->gt(now()->subHours((int) config('whatsapp.reply_window_hours', 24)));
    }

    public function windowClosesAt(): ?\Carbon\CarbonInterface
    {
        return $this->last_inbound_at?->copy()->addHours((int) config('whatsapp.reply_window_hours', 24));
    }

    public function canReceiveMarketing(): bool
    {
        return $this->opted_out_at === null && $this->marketing_opt_in_at !== null;
    }
}
