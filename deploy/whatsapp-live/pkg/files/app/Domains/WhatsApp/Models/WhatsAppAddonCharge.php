<?php

namespace App\Domains\WhatsApp\Models;

use Illuminate\Database\Eloquent\Model;

/** The WhatsApp add-on's fee for one tenant and one month (see WhatsAppAddon::chargeMonth). */
class WhatsAppAddonCharge extends Model
{
    public const CHARGED = 'charged';      // taken from the wallet
    public const DUE = 'due';              // wallet billing, but the wallet was too low: tried again each day
    public const TO_INVOICE = 'to_invoice'; // invoice billing: for us to bill by hand
    public const INVOICED = 'invoiced';    // marked billed by staff

    protected $table = 'whatsapp_addon_charges';

    protected $fillable = ['tenant_id', 'period', 'amount', 'billing', 'status', 'wallet_ledger_entry_id', 'note', 'charged_at'];

    protected $casts = ['amount' => 'decimal:2', 'charged_at' => 'datetime'];
}
