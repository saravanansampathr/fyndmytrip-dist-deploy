<?php

namespace App\Domains\Automation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationRun extends Model
{
    protected $fillable = ['automation_rule_id', 'tenant_id', 'trigger', 'action', 'subject_type', 'subject_id', 'subject_label', 'outcome', 'message', 'score'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }
}
