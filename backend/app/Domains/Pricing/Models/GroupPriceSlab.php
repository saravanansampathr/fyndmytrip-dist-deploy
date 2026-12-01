<?php

namespace App\Domains\Pricing\Models;

use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A group price for a group size range ("10-19 travellers", "20+"), for one
 * service (or all), optionally one holiday package / visa product. Owned by
 * an account (tenant) like margin rules: the nearest account in the
 * booking account's chain with a matching slab sets the group price.
 *
 * price_type:
 *  - percent:        % off the price,
 *  - flat_per_pax:   amount off per traveller,
 *  - flat_total:     amount off the whole booking,
 *  - fixed_per_pax:  a set price per traveller (holidays and visas),
 *  - fixed_total:    a set price for the whole group (holidays and visas).
 *
 * A group price never takes a booking below its supplier cost: on services
 * priced by a supplier (flights, buses, hotels...) the saving comes out of
 * the margin; on holidays and visas out of the catalogue margin.
 */
class GroupPriceSlab extends Model
{
    public const TYPE_PERCENT = 'percent';

    public const TYPE_FLAT_PER_PAX = 'flat_per_pax';

    public const TYPE_FLAT_TOTAL = 'flat_total';

    public const TYPE_FIXED_PER_PAX = 'fixed_per_pax';

    public const TYPE_FIXED_TOTAL = 'fixed_total';

    public const TYPES = [self::TYPE_PERCENT, self::TYPE_FLAT_PER_PAX, self::TYPE_FLAT_TOTAL, self::TYPE_FIXED_PER_PAX, self::TYPE_FIXED_TOTAL];

    public const TYPE_LABELS = [
        self::TYPE_PERCENT => '% off',
        self::TYPE_FLAT_PER_PAX => 'Amount off per traveller',
        self::TYPE_FLAT_TOTAL => 'Amount off the booking',
        self::TYPE_FIXED_PER_PAX => 'Set price per traveller (holidays, visa)',
        self::TYPE_FIXED_TOTAL => 'Set price for the group (holidays, visa)',
    ];

    /** Services whose price we set ourselves (catalogue): fixed prices allowed. */
    public const CATALOG_MODULES = ['holiday', 'visa'];

    public const MODULE_ALL = 'all';

    protected $fillable = [
        'tenant_id', 'name', 'module', 'product_id', 'min_pax', 'max_pax', 'price_type', 'value',
        'applies_to_role', 'booking_scope', 'travel_from', 'travel_until', 'valid_from', 'valid_until', 'is_active',
    ];

    protected $casts = [
        'product_id' => 'integer',
        'min_pax' => 'integer',
        'max_pax' => 'integer',
        'value' => 'decimal:2',
        'travel_from' => 'date:Y-m-d',
        'travel_until' => 'date:Y-m-d',
        'valid_from' => 'datetime:Y-m-d H:i:s',
        'valid_until' => 'datetime:Y-m-d H:i:s',
        'is_active' => 'boolean',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function sizeLabel(): string
    {
        return $this->max_pax ? "{$this->min_pax}–{$this->max_pax} travellers" : "{$this->min_pax}+ travellers";
    }

    /** "5% off", "₹500 off per traveller", "₹42,000 per traveller". */
    public function offerLabel(string $currency = 'INR'): string
    {
        $sym = $currency === 'INR' ? '₹' : $currency.' ';
        $amt = $sym.number_format((float) $this->value, (float) $this->value == floor((float) $this->value) ? 0 : 2);

        return match ($this->price_type) {
            self::TYPE_PERCENT => rtrim(rtrim(number_format((float) $this->value, 2), '0'), '.').'% off',
            self::TYPE_FLAT_PER_PAX => "{$amt} off per traveller",
            self::TYPE_FLAT_TOTAL => "{$amt} off the booking",
            self::TYPE_FIXED_PER_PAX => "{$amt} per traveller",
            self::TYPE_FIXED_TOTAL => "{$amt} for the group",
            default => '',
        };
    }
}
