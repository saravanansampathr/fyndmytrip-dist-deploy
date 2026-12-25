<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppBroadcastRecipient extends Model
{
    protected $table = 'whatsapp_broadcast_recipients';

    protected $fillable = ['broadcast_id', 'conversation_id', 'wa_id', 'status', 'wa_message_id', 'error', 'sent_at'];

    protected $casts = ['sent_at' => 'datetime'];
}
