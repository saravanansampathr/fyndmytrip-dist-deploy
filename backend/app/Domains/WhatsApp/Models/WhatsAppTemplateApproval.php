<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/** Where each template stands with Meta for one business account. */
class WhatsAppTemplateApproval extends Model
{
    protected $table = 'whatsapp_template_approvals';

    protected $fillable = [
        'gateway_config_id', 'tenant_id', 'name', 'language', 'category', 'status', 'meta_template_id',
        'rejected_reason', 'body_hash', 'submitted_by_user_id', 'submitted_at', 'status_checked_at',
    ];

    protected $casts = ['submitted_at' => 'datetime', 'status_checked_at' => 'datetime'];
}
