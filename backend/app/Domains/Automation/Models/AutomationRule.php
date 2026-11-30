<?php

namespace App\Domains\Automation\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutomationRule extends Model
{
    protected $fillable = ['tenant_id', 'name', 'trigger', 'conditions', 'action', 'action_params', 'is_active', 'last_run_at', 'actions_count', 'created_by_user_id'];

    protected $casts = ['conditions' => 'array', 'action_params' => 'array', 'is_active' => 'boolean', 'last_run_at' => 'datetime'];

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function cond(string $key, mixed $default = null): mixed
    {
        $v = ($this->conditions ?? [])[$key] ?? null;

        return $v === null || $v === '' ? $default : $v;
    }
}
