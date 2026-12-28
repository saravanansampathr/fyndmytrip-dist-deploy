<?php

namespace App\Domains\BookingAccounts\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One call to a supplier (hold, confirm, cancel, retrieve) and how long the
 * supplier took to answer. Written by SupplierCallRecorder around every
 * SupplierOrchestrator call; read by the booking activity timeline.
 */
class SupplierCallLog extends Model
{
    public const ACTION_HOLD = 'hold';

    public const ACTION_CONFIRM = 'confirm';

    public const ACTION_CANCEL = 'cancel';

    public const ACTION_RETRIEVE = 'retrieve';

    protected $fillable = [
        'tenant_id', 'booking_id', 'supplier_code', 'action', 'supplier_booking_ref', 'external_id',
        'success', 'duration_ms', 'error_message', 'started_at',
    ];

    protected $casts = [
        'success' => 'boolean',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
    ];
}
