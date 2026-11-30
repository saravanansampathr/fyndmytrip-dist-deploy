<?php

namespace App\Domains\Booking\Models;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A group booking request for any service without its own group flow
 * (bus, holidays, visa, cabs, cruises, activities, insurance, other).
 * Lifecycle: new → quoted → accepted → confirmed, or rejected / cancelled
 * / expired. Every change is appended to `history`.
 */
class GroupEnquiry extends Model
{
    public const MODULES = ['bus', 'holiday', 'visa', 'cab', 'cruise', 'activity', 'insurance', 'train', 'other'];

    public const STATUS_NEW = 'new';
    public const STATUS_QUOTED = 'quoted';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = ['new', 'quoted', 'accepted', 'confirmed', 'rejected', 'cancelled', 'expired'];

    protected $fillable = [
        'tenant_id', 'requested_by_user_id', 'assigned_to_user_id', 'reference', 'module', 'title', 'origin', 'destination',
        'travel_date', 'return_date', 'adults', 'children', 'infants', 'budget_amount', 'currency', 'details',
        'contact_name', 'contact_email', 'contact_phone', 'remarks', 'status', 'priority',
        'quoted_per_person', 'quoted_total', 'quote_valid_until', 'quote_remarks', 'quoted_by_user_id', 'quoted_at',
        'accepted_at', 'confirmed_at', 'booking_reference', 'history',
    ];

    protected $casts = [
        'travel_date' => 'date', 'return_date' => 'date', 'quote_valid_until' => 'date',
        'quoted_at' => 'datetime', 'accepted_at' => 'datetime', 'confirmed_at' => 'datetime',
        'details' => 'array', 'history' => 'array',
        'budget_amount' => 'decimal:2', 'quoted_per_person' => 'decimal:2', 'quoted_total' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $e) {
            $e->reference = $e->reference ?: 'GRP'.strtoupper(Str::random(7));
        });
    }

    public function paxCount(): int
    {
        return (int) $this->adults + (int) $this->children + (int) $this->infants;
    }

    public function log(string $event, ?User $by, ?string $note = null): void
    {
        $h = (array) $this->history;
        $h[] = ['at' => now()->toIso8601String(), 'event' => $event, 'by' => $by?->name, 'note' => $note];
        $this->history = $h;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }
}
