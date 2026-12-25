<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A business number connected with Meta's Embedded Signup ("Connect WhatsApp"
 * in the inbox), and how far its WhatsApp Business app history import got.
 */
class WhatsAppConnection extends Model
{
    public const STATUS_CONNECTED = 'connected';
    public const STATUS_OFFBOARDED = 'offboarded';

    protected $table = 'whatsapp_connections';

    protected $fillable = [
        'gateway_config_id', 'tenant_id', 'waba_id', 'phone_number_id', 'display_phone_number', 'coexistence', 'status',
        'connected_by_user_id', 'connected_at', 'contacts_sync_request_id', 'history_sync_request_id',
        'history_progress', 'history_done_at', 'history_error', 'contacts_imported', 'messages_imported',
    ];

    protected $casts = [
        'coexistence' => 'boolean',
        'connected_at' => 'datetime',
        'history_done_at' => 'datetime',
        'history_progress' => 'integer',
        'contacts_imported' => 'integer',
        'messages_imported' => 'integer',
    ];
}
