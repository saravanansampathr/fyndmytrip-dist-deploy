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
    public const STATUS_PAUSED = 'paused';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';

    /** How often a regular offer goes out again. */
    public const REPEATS = ['none', 'weekly', 'monthly'];

    protected $table = 'whatsapp_broadcasts';

    protected $fillable = [
        'tenant_id', 'gateway_config_id', 'name', 'template_key', 'audience', 'values', 'repeat', 'repeat_of_id', 'status', 'scheduled_at',
        'started_at', 'finished_at', 'total', 'sent', 'failed', 'test_size', 'test_passed_at', 'paused_reason', 'created_by_user_id', 'started_by_user_id',
    ];

    protected $casts = [
        'audience' => 'array',
        'values' => 'array',
        'scheduled_at' => 'datetime',
        'test_passed_at' => 'datetime',
        'test_size' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** When the next round of a regular offer goes out, counted from this round's planned time. */
    public function nextRoundAt(): ?\Carbon\CarbonInterface
    {
        $from = ($this->scheduled_at ?? now())->copy();

        return match ($this->repeat) {
            'weekly' => $from->addWeek(),
            'monthly' => $from->addMonthNoOverflow(),
            default => null,
        };
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(WhatsAppBroadcastRecipient::class, 'broadcast_id');
    }
}
