<?php

namespace App\Domains\Payments\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One gateway payment taken on a partner's site: who collected it (our
 * gateway or the partner's own) and what the partner owes us for it. See
 * GatewaySettlementService. Read through PartnerGatewayController, which
 * scopes every query to the partner's own tenant id.
 */
class GatewaySettlement extends Model
{
    public const STATUS_NONE = 'none';         // nothing owed (we collected, no fee)

    public const STATUS_SETTLED = 'settled';   // taken from the partner's wallet

    public const STATUS_DUE = 'due';           // to be billed / collected later

    public const STATUS_REVERSED = 'reversed'; // fully refunded back

    protected $fillable = [
        'tenant_id', 'booking_id', 'payment_transaction_id', 'collected_by', 'simulated', 'gateway', 'currency',
        'gross_amount', 'fee_percent', 'fee_amount', 'partner_owes', 'refunded_amount', 'settlement_method',
        'status', 'wallet_ledger_entry_id', 'notes',
    ];

    protected $casts = [
        'simulated' => 'boolean',
        'gross_amount' => 'decimal:2',
        'fee_percent' => 'decimal:3',
        'fee_amount' => 'decimal:2',
        'partner_owes' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
    ];
}
