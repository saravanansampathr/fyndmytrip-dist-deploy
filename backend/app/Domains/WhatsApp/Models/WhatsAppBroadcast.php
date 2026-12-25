<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One approved template sent to a list of chats (Broadcasts in the inbox). */
class WhatsAppBroadcast extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENDING = 'sending';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'whatsapp_broadcasts';

    protected $fillable = [
        'tenant_id', 'gateway_config_id', 'name', 'template_key', 'audience', 'values', 'status', 'scheduled_at',
        'started_at', 'finished_at', 'total', 'sent', 'failed', 'created_by_user_id', 'started_by_user_id',
    ];

    protected $casts = [
        'audience' => 'array',
        'values' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function recipients(): HasMany
    {
        return $this->hasMany(WhatsAppBroadcastRecipient::class, 'broadcast_id');
    }
}
