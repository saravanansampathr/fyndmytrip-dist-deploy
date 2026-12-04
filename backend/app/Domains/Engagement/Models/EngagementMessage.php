<?php

namespace App\Domains\Engagement\Models;

use Illuminate\Database\Eloquent\Model;

/** One journey email or announcement sent to one person, with its tracked link. */
class EngagementMessage extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'step', 'announcement_id', 'notification_log_id', 'marketing', 'ai_written', 'token', 'target_url',
        'sent_at', 'opened_at', 'clicked_at', 'clicks', 'converted_at', 'booking_id', 'revenue'];

    protected $casts = [
        'marketing' => 'boolean', 'ai_written' => 'boolean', 'sent_at' => 'datetime', 'opened_at' => 'datetime',
        'clicked_at' => 'datetime', 'converted_at' => 'datetime', 'revenue' => 'decimal:2',
    ];
}
