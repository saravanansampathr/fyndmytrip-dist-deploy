<?php

namespace App\Domains\Automation\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationRun extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['rule_id', 'booking_id', 'kind', 'trigger', 'outcome', 'summary', 'dedupe_key', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public static function record(string $kind, string $outcome, string $summary, ?int $bookingId = null, ?int $ruleId = null, ?string $trigger = null, ?string $dedupe = null): ?self
    {
        try {
            return self::query()->create([
                'kind' => $kind, 'outcome' => $outcome, 'summary' => mb_substr($summary, 0, 500),
                'booking_id' => $bookingId, 'rule_id' => $ruleId, 'trigger' => $trigger, 'dedupe_key' => $dedupe, 'created_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            return null; // duplicate dedupe key: already done
        }
    }

    public static function already(string $dedupe): bool
    {
        return self::query()->where('dedupe_key', $dedupe)->exists();
    }
}
