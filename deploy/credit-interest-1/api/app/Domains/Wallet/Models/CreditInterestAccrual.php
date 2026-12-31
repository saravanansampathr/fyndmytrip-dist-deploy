<?php

namespace App\Domains\Wallet\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One overdue day's interest on a partner wallet's drawn credit.
 * Open until it is charged to the wallet or waived.
 */
class CreditInterestAccrual extends Model
{
    protected $fillable = [
        'wallet_id', 'tenant_id', 'accrued_on', 'due_date', 'overdue_amount', 'rate_percent', 'amount',
        'charged_at', 'wallet_ledger_entry_id', 'waived_at', 'settled_by_user_id', 'waive_reason',
    ];

    protected $casts = [
        'accrued_on' => 'date',
        'due_date' => 'date',
        'overdue_amount' => 'decimal:2',
        'rate_percent' => 'decimal:2',
        'amount' => 'decimal:2',
        'charged_at' => 'datetime',
        'waived_at' => 'datetime',
    ];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('charged_at')->whereNull('waived_at');
    }
}
