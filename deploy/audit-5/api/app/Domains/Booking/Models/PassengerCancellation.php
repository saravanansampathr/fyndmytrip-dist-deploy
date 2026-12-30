<?php

namespace App\Domains\Booking\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to cancel some of a booking's travellers (see PassengerCancellationService). */
class PassengerCancellation extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = ['tenant_id', 'booking_id', 'passenger_ids', 'requested_by_user_id', 'reason', 'estimate_amount', 'refund_to',
        'status', 'confirmed_amount', 'decided_by_user_id', 'decided_at', 'decision_note', 'refund_transaction_id'];

    protected $casts = ['passenger_ids' => 'array', 'estimate_amount' => 'decimal:2', 'confirmed_amount' => 'decimal:2', 'decided_at' => 'datetime'];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }
}
