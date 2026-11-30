<?php

namespace App\Domains\Suppliers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Whether one supplier is used for one service (flight, hotel, bus...) for
 * an account, its priority, and for flights which airlines it may or must
 * not sell. See SupplierRoutingService.
 */
class SupplierRoute extends Model
{
    protected $fillable = [
        'tenant_id',
        'module',
        'supplier_code',
        'is_enabled',
        'priority',
        'include_carriers',
        'exclude_carriers',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'priority' => 'integer',
        'include_carriers' => 'array',
        'exclude_carriers' => 'array',
    ];
}
