<?php

namespace App\Domains\Amendments\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\BookingSegment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * One change asked for on a booking, from the ask to the supplier's answer,
 * the customer's yes or no and the money (see AmendmentService for the flow).
 *
 *   requested -> with_supplier -> quote_ready -> awaiting_customer
 *             -> accepted -> processing -> completed
 * and the ends: declined (customer said no), rejected (we or the supplier
 * can't do it), withdrawn (the person who asked took it back).
 * Steps are skipped where they add nothing: a change the supplier makes
 * without charges goes from with_supplier straight to accepted.
 */
class Amendment extends Model
{
    public const STATUS_REQUESTED = 'requested';
    public const STATUS_WITH_SUPPLIER = 'with_supplier';
    public const STATUS_QUOTE_READY = 'quote_ready';
    public const STATUS_AWAITING_CUSTOMER = 'awaiting_customer';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_WITHDRAWN = 'withdrawn';

    public const OPEN = [self::STATUS_REQUESTED, self::STATUS_WITH_SUPPLIER, self::STATUS_QUOTE_READY,
        self::STATUS_AWAITING_CUSTOMER, self::STATUS_ACCEPTED, self::STATUS_PROCESSING];

    public const CLOSED = [self::STATUS_COMPLETED, self::STATUS_DECLINED, self::STATUS_REJECTED, self::STATUS_WITHDRAWN];

    public const STATUS_LABELS = [
        self::STATUS_REQUESTED => 'Asked',
        self::STATUS_WITH_SUPPLIER => 'With the supplier',
        self::STATUS_QUOTE_READY => 'Supplier replied',
        self::STATUS_AWAITING_CUSTOMER => 'Waiting for your answer',
        self::STATUS_ACCEPTED => 'Accepted',
        self::STATUS_PROCESSING => 'Being done by the supplier',
        self::STATUS_COMPLETED => 'Done',
        self::STATUS_DECLINED => 'Declined',
        self::STATUS_REJECTED => 'Not possible',
        self::STATUS_WITHDRAWN => 'Withdrawn',
    ];

    public const SOURCE_TRAVELLER = 'traveller';
    public const SOURCE_PARTNER = 'partner';
    public const SOURCE_STAFF = 'staff';
    public const SOURCE_GUEST = 'guest';
    public const SOURCE_TRAVELLER_CANCELLATION = 'traveller_cancellation';
    public const SOURCE_CHANGE_REQUEST = 'change_request';

    public const CHANNEL_API = 'api';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_MANUAL = 'manual';

    protected $fillable = [
        'tenant_id', 'booking_id', 'reference', 'type', 'status', 'source', 'passenger_ids', 'segment_ids', 'details', 'reason',
        'requested_by_user_id', 'assigned_to_user_id', 'assigned_at',
        'supplier_code', 'supplier_channel', 'supplier_ref', 'supplier_sent_at', 'supplier_chased_at', 'supplier_chase_count',
        'supplier_replied_at', 'escalated_at',
        'currency', 'supplier_charges', 'supplier_refund', 'our_fee', 'our_fee_gst', 'customer_pays', 'customer_refund',
        'quote_note', 'quote_sent_at', 'quote_expires_at', 'customer_decision', 'customer_decided_at', 'customer_decided_by_user_id',
        'charge_method', 'charge_reference', 'refund_transaction_id', 'wallet_ledger_entry_id', 'debit_note_id', 'credit_note_id',
        'completed_at', 'completed_by_user_id', 'closed_reason', 'passenger_cancellation_id', 'support_ticket_id',
    ];

    protected $casts = [
        'passenger_ids' => 'array', 'segment_ids' => 'array', 'details' => 'array',
        'assigned_at' => 'datetime', 'supplier_sent_at' => 'datetime', 'supplier_chased_at' => 'datetime',
        'supplier_replied_at' => 'datetime', 'escalated_at' => 'datetime', 'quote_sent_at' => 'datetime',
        'quote_expires_at' => 'datetime', 'customer_decided_at' => 'datetime', 'completed_at' => 'datetime',
        'supplier_charges' => 'decimal:2', 'supplier_refund' => 'decimal:2', 'our_fee' => 'decimal:2', 'our_fee_gst' => 'decimal:2',
        'customer_pays' => 'decimal:2', 'customer_refund' => 'decimal:2',
    ];

    public function booking(): BelongsTo
    {
        // Staff and the follow-up job work across tenants.
        return $this->belongsTo(Booking::class)->withoutGlobalScopes();
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AmendmentNote::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The travellers it covers; every traveller when none were picked. */
    public function passengers(): Collection
    {
        $q = BookingPassenger::query()->where('booking_id', $this->booking_id);
        if ($this->passenger_ids) {
            $q->whereIn('id', $this->passenger_ids);
        }

        return $q->orderBy('id')->get();
    }

    /** The flight legs or journeys it covers; every one when none were picked. */
    public function segments(): Collection
    {
        $q = BookingSegment::query()->where('booking_id', $this->booking_id);
        if ($this->segment_ids) {
            $q->whereIn('id', $this->segment_ids);
        }

        return $q->orderBy('sequence')->get();
    }

    public function covers(string $what): bool
    {
        return $what === 'all_travellers' ? empty($this->passenger_ids) : empty($this->segment_ids);
    }
}
