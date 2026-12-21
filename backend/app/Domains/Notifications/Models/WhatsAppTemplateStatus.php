<?php

namespace App\Domains\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/** Meta's review status of one of our WhatsApp templates in one connected account. */
class WhatsAppTemplateStatus extends Model
{
    protected $table = 'whatsapp_template_statuses';

    protected $fillable = ['gateway_config_id', 'event', 'name', 'meta_template_id', 'status', 'category', 'rejected_reason', 'synced_at'];

    protected $casts = ['synced_at' => 'datetime'];
}
