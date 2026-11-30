<?php

namespace App\Domains\Suppliers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How an account combines offers from several suppliers for one service.
 * See SupplierRoutingService for what each mode does.
 */
class SupplierRoutingPolicy extends Model
{
    public const MODE_LOWEST_PRICE = 'lowest_price';

    public const MODE_PRIORITY = 'priority';

    public const MODE_FAILOVER = 'failover';

    public const MODES = [self::MODE_LOWEST_PRICE, self::MODE_PRIORITY, self::MODE_FAILOVER];

    protected $fillable = [
        'tenant_id',
        'module',
        'mode',
        'merge_duplicates',
        'fallback_enabled',
        'max_fallback_increase_pct',
    ];

    protected $casts = [
        'merge_duplicates' => 'boolean',
        'fallback_enabled' => 'boolean',
        'max_fallback_increase_pct' => 'decimal:2',
    ];
}
