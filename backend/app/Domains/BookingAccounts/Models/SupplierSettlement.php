<?php

namespace App\Domains\BookingAccounts\Models;

use App\Domains\Booking\Models\Booking;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The supplier side of a booking's money (see the migration's docblock).
 *
 *   cost    what the booking cost us at the supplier (owed or paid)
 *   refund  what the supplier gives back after a cancellation
 *   charge  a fee the supplier keeps (cancellation or change fee)
 *
 * status: expected (waiting), settled (paid or received, with the amount,
 * date and reference), disputed (supplier's figure differs from ours),
 * written_off (we gave up on it).
 */
class SupplierSettlement extends Model
{
    public const KIND_COST = 'cost';

    public const KIND_REFUND = 'refund';

    public const KIND_CHARGE = 'charge';

    public const KINDS = [self::KIND_COST, self::KIND_REFUND, self::KIND_CHARGE];

    public const STATUS_EXPECTED = 'expected';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_WRITTEN_OFF = 'written_off';

    public const STATUSES = [self::STATUS_EXPECTED, self::STATUS_SETTLED, self::STATUS_DISPUTED, self::STATUS_WRITTEN_OFF];

    protected $fillable = [
        'tenant_id', 'booking_id', 'supplier_code', 'kind', 'status', 'currency',
        'expected_amount', 'settled_amount', 'is_estimate', 'reference', 'expected_on', 'settled_at',
        'created_by_user_id', 'settled_by_user_id', 'notes', 'reminded_at',
    ];

    protected $casts = [
        'expected_amount' => 'decimal:2',
        'settled_amount' => 'decimal:2',
        'is_estimate' => 'boolean',
        'expected_on' => 'date',
        'settled_at' => 'datetime',
        'reminded_at' => 'datetime',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by_user_id');
    }

    /** The amount that counts in the accounts: what was settled, else what we expect. */
    public function effectiveAmount(): string
    {
        return (string) ($this->status === self::STATUS_SETTLED && $this->settled_amount !== null ? $this->settled_amount : $this->expected_amount);
    }
}
