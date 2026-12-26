<?php

namespace App\Domains\Approvals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One money action waiting for, or done after, two approvals. See MoneyApprovalService. */
class MoneyApproval extends Model
{
    public const STATUS_PENDING_CHECK = 'pending_check';

    public const STATUS_PENDING_FINAL = 'pending_final';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    public const OPEN = [self::STATUS_PENDING_CHECK, self::STATUS_PENDING_FINAL];

    protected $fillable = [
        'kind', 'subject_type', 'subject_id', 'tenant_id', 'amount', 'currency', 'summary', 'payload', 'status',
        'requested_by_user_id', 'request_note', 'checked_by_user_id', 'checked_at', 'check_note',
        'approved_by_user_id', 'approved_at', 'approval_note', 'rejected_by_user_id', 'rejected_at', 'rejection_reason',
        'executed_at', 'result',
    ];

    protected $casts = [
        // Bank details for a refund can be in here, so it is encrypted at rest.
        'payload' => 'encrypted:array',
        'amount' => 'decimal:2',
        'checked_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'executed_at' => 'datetime',
    ];

    protected $hidden = ['payload'];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }
}
