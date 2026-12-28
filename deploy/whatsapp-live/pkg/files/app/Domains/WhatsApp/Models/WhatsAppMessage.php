<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppMessage extends Model
{
    public const IN = 'in';
    public const OUT = 'out';

    /** Sent or received through the CRM, typed on the WhatsApp Business app, or copied from the app's history. */
    public const ORIGIN_CLOUD = 'cloud';
    public const ORIGIN_PHONE = 'phone';
    public const ORIGIN_HISTORY = 'history';

    /** Delivery states only move forward (a late "sent" never hides "read"). */
    public const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'conversation_id', 'tenant_id', 'direction', 'origin', 'wa_message_id', 'type', 'body', 'template_name', 'event',
        'media_id', 'media_mime', 'status', 'error', 'sent_by_user_id', 'booking_id', 'status_at', 'sent_at',
    ];

    protected $casts = ['status_at' => 'datetime', 'sent_at' => 'datetime'];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversation::class, 'conversation_id');
    }
}
