<?php

namespace App\Domains\Holiday\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A holiday enquiry in the CRM: package details or a customised quote request. */
class HolidayEnquiry extends Model
{
    public const KIND_DETAILS = 'details';

    public const KIND_CUSTOMISE = 'customise';

    public const STATUSES = ['new', 'quoted', 'confirmed', 'closed'];

    protected $fillable = [
        'tenant_id', 'holiday_package_id', 'user_id', 'reference', 'kind', 'status', 'package_name',
        'name', 'email', 'phone', 'travel_date', 'adults', 'children', 'original_nights', 'requested_nights',
        'requested_changes', 'message', 'staff_note', 'quoted_amount', 'quoted_at', 'confirmed_at',
    ];

    protected $casts = [
        'requested_changes' => 'array',
        'travel_date' => 'date:Y-m-d',
        'quoted_amount' => 'decimal:2',
        'quoted_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $e) {
            $e->reference ??= 'HQ'.strtoupper(Str::random(8));
        });
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(HolidayPackage::class, 'holiday_package_id');
    }

    /**
     * Plain lines describing what the traveller wants changed, for the CRM
     * and the confirmation mail: "Add Munnar (2 nights)", "Remove Alleppey".
     */
    public function changeLines(): array
    {
        $lines = [];
        foreach ((array) ($this->requested_changes['places'] ?? []) as $p) {
            $name = (string) ($p['name'] ?? '');
            $n = isset($p['nights']) && $p['nights'] !== null ? (int) $p['nights'] : null;
            $nights = $n !== null ? " ({$n} night".($n === 1 ? '' : 's').')' : '';
            $lines[] = match ($p['change'] ?? 'keep') {
                'add' => "Add {$name}{$nights}",
                'remove' => "Remove {$name}",
                default => $n !== null ? "{$name}: {$n} night".($n === 1 ? '' : 's') : null,
            };
        }
        if ($this->original_nights && $this->requested_nights && $this->original_nights !== $this->requested_nights) {
            $lines[] = "Trip length: {$this->original_nights} → {$this->requested_nights} nights";
        }

        return array_values(array_filter($lines));
    }
}
