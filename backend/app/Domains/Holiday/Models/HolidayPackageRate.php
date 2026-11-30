<?php

namespace App\Domains\Holiday\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One seasonal price for a holiday package: either for whole months
 * (rate_type "month", months [1..12]) or for a date range (rate_type
 * "dates"). It either sets the net price per occupancy ("price"), or moves
 * the package's own prices by a percentage ("percent") or a per-person
 * amount ("amount", may be negative for a low-season discount).
 */
class HolidayPackageRate extends Model
{
    public const TYPE_MONTH = 'month';
    public const TYPE_DATES = 'dates';

    public const ADJ_PRICE = 'price';
    public const ADJ_PERCENT = 'percent';
    public const ADJ_AMOUNT = 'amount';

    protected $fillable = [
        'holiday_package_id', 'label', 'rate_type', 'months', 'date_from', 'date_to',
        'adjustment', 'adjustment_value', 'prices', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'months' => 'array',
        'prices' => 'array',
        'date_from' => 'date',
        'date_to' => 'date',
        'is_active' => 'boolean',
        'adjustment_value' => 'decimal:2',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(HolidayPackage::class, 'holiday_package_id');
    }

    public function appliesOn(Carbon $date): bool
    {
        if (! $this->is_active) {
            return false;
        }
        if ($this->rate_type === self::TYPE_DATES) {
            return $this->date_from && $this->date_to
                && $date->between($this->date_from->copy()->startOfDay(), $this->date_to->copy()->endOfDay());
        }

        return in_array($date->month, array_map('intval', (array) $this->months), true);
    }
}
