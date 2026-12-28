<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/** A name from the business phone's address book, copied when the number was connected. */
class WhatsAppContact extends Model
{
    protected $table = 'whatsapp_contacts';

    protected $fillable = ['tenant_id', 'wa_id', 'name', 'removed_at'];

    protected $casts = ['removed_at' => 'datetime'];
}
