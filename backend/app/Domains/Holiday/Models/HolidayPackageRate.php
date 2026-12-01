<?php

namespace App\Domains\Holiday\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One dated price for a holiday package, on top of its base (fixed) price:
 *
 *  - month:     every departure in a month (optionally one year only),
 *  - season:    a date range (peak season, Diwali week, a new tariff
 *               starting on a given day: "time to time price change"),
 *  - departure: one fixed departure date, with its own seats.
 *
 * Prices are supplier NET per person per occupancy; the selling price is
 * net + markup_percent (or the package's markup), exactly like price tiers.
 * An occupancy left empty falls back to the adult (sharing) net times
 * HolidayPackage::OCCUPANCY_FALLBACK_FACTORS. stop_sale closes those dates.
 *
 * Which rate applies to a travel date: departure on that date, else the
 * narrowest season covering it, else that month (a year-specific month
 * beats an every-year one), else the base price. See HolidayPricing.
 */
class HolidayPackageRate extends Model
{
    public const TYPE_MONTH = 'month';

    public const TYPE_SEASON = 'season';

    public const TYPE_DEPARTURE = 'departure';

    public const TYPES = [self::TYPE_MONTH, self::TYPE_SEASON, self::TYPE_DEPARTURE];

    /** occupancy type => net column */
    public const NET_COLUMNS = [
        HolidayPackagePriceTier::OCC_ADULT_SHARING => 'adult_sharing_net',
        HolidayPackagePriceTier::OCC_ADULT_SINGLE => 'adult_single_net',
        HolidayPackagePriceTier::OCC_CHILD_WITH_BED => 'child_with_bed_net',
        HolidayPackagePriceTier::OCC_CHILD_WITHOUT_BED => 'child_without_bed_net',
        HolidayPackagePriceTier::OCC_INFANT => 'infant_net',
    ];

    protected $fillable = [
        'holiday_package_id', 'rate_type', 'label', 'month', 'year', 'start_date', 'end_date',
        'adult_sharing_net', 'adult_single_net', 'child_with_bed_net', 'child_without_bed_net', 'infant_net',
        'markup_percent', 'seats', 'stop_sale', 'is_active',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'month' => 'integer',
        'year' => 'integer',
        'seats' => 'integer',
        'adult_sharing_net' => 'decimal:2',
        'adult_single_net' => 'decimal:2',
        'child_with_bed_net' => 'decimal:2',
        'child_without_bed_net' => 'decimal:2',
        'infant_net' => 'decimal:2',
        'markup_percent' => 'decimal:2',
        'stop_sale' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function package(): BelongsTo
    {
        return $this->belongsTo(HolidayPackage::class, 'holiday_package_id');
    }

    public function covers(\Carbon\CarbonInterface $date): bool
    {
        return match ($this->rate_type) {
            self::TYPE_DEPARTURE => $this->start_date && $this->start_date->isSameDay($date),
            self::TYPE_SEASON => $this->start_date && $this->end_date
                && $date->betweenIncluded($this->start_date->copy()->startOfDay(), $this->end_date->copy()->endOfDay()),
            self::TYPE_MONTH => (int) $this->month === (int) $date->month && (! $this->year || (int) $this->year === (int) $date->year),
            default => false,
        };
    }

    /** Short description for lists and history: "Dec 2026", "15 Dec – 5 Jan", "Departure 12 Jan". */
    public function describe(): string
    {
        $what = match ($this->rate_type) {
            self::TYPE_MONTH => \Carbon\Carbon::create(2000, max(1, (int) $this->month), 1)->format('F').($this->year ? ' '.$this->year : ' (every year)'),
            self::TYPE_SEASON => ($this->start_date?->format('d M Y') ?? '?').' – '.($this->end_date?->format('d M Y') ?? '?'),
            self::TYPE_DEPARTURE => 'Departure '.($this->start_date?->format('d M Y') ?? '?'),
            default => $this->rate_type,
        };

        return $this->label ? "{$this->label} ({$what})" : $what;
    }
}
