<?php

namespace App\Domains\Visa\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The embassy's visa fee for one destination country, for Indian passport holders.
 * Platform-wide (not per tenant): the embassy charges everyone the same.
 * status: fee (fee_inr is the fee), free (no visa fee), unconfirmed (not known yet).
 */
class VisaCountryFee extends Model
{
    public const STATUS_FEE = 'fee';

    public const STATUS_FREE = 'free';

    public const STATUS_UNCONFIRMED = 'unconfirmed';

    public const STATUSES = [self::STATUS_FEE, self::STATUS_FREE, self::STATUS_UNCONFIRMED];

    protected $fillable = [
        'country_code', 'status', 'visa_label', 'fee_amount', 'fee_currency', 'fee_inr', 'fx_rate',
        'source_url', 'checked_on', 'notes', 'updated_by',
    ];

    protected $casts = [
        'fee_amount' => 'decimal:2',
        'fee_inr' => 'decimal:2',
        'fx_rate' => 'decimal:6',
        'checked_on' => 'date:Y-m-d',
    ];

    /** The embassy fee in rupees, or null when it is not known. */
    public function knownFeeInr(): ?float
    {
        return match ($this->status) {
            self::STATUS_FREE => 0.0,
            self::STATUS_FEE => $this->fee_inr !== null ? (float) $this->fee_inr : null,
            default => null,
        };
    }

    public static function forCountry(?string $cc): ?self
    {
        return $cc ? static::query()->where('country_code', strtoupper($cc))->first() : null;
    }
}
