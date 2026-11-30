<?php

namespace App\Domains\Automation\Models;

use Illuminate\Database\Eloquent\Model;

/** A workflow rule: when {trigger} happens and {conditions} hold, run {actions}. */
class AutomationRule extends Model
{
    protected $fillable = ['tenant_id', 'name', 'trigger', 'conditions', 'actions', 'is_enabled', 'recipe', 'run_count', 'last_run_at', 'created_by'];

    protected $casts = [
        'conditions' => 'array',
        'actions' => 'array',
        'is_enabled' => 'boolean',
        'last_run_at' => 'datetime',
    ];
}
