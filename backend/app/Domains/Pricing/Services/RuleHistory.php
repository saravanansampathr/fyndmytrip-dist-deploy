<?php

namespace App\Domains\Pricing\Services;

use App\Domains\Audit\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * The change history of one pricing rule (margin, commission or own
 * markup), read from the audit trail every save already writes to.
 * Rules change "time to time": old values stay visible here, and a new
 * rate can be scheduled ahead with valid_from / valid_until.
 */
class RuleHistory
{
    /** @return array<int, array<string, mixed>> */
    public static function for(Model $rule): array
    {
        return AuditLog::query()->with('user:id,name')
            ->where('subject_type', class_basename($rule))
            ->where('subject_id', $rule->getKey())
            ->orderByDesc('id')->limit(200)->get()
            ->map(fn (AuditLog $l) => [
                'at' => $l->created_at?->toIso8601String(),
                'by' => $l->user?->name ?? 'System',
                'action' => $l->action,
                'changes' => $l->changes,
            ])->all();
    }
}
