<?php

namespace App\Domains\Holiday\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Price history of a holiday package: base price, occupancy prices and dated rates. */
class HolidayPackagePriceChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['holiday_package_id', 'user_id', 'change_type', 'label', 'old_values', 'new_values'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime:Y-m-d H:i:s'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function log(int $packageId, string $type, string $label, ?array $old, ?array $new): void
    {
        $user = auth('sanctum')->user() ?? auth()->user();
        static::query()->create([
            'holiday_package_id' => $packageId,
            'user_id' => $user?->id,
            'change_type' => $type,
            'label' => mb_substr($label, 0, 191),
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }
}
