<?php

namespace App\Domains\Booking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookingPassenger extends Model
{
    public const TYPE_ADULT = 'adult';

    public const TYPE_CHILD = 'child';

    public const TYPE_INFANT = 'infant';

    public $timestamps = false;

    protected $fillable = [
        'booking_id',
        'title',
        'name',
        'first_name',
        'last_name',
        // Passport with only one name (no_surname / no_first_name) and that name (Dec 31 2026).
        'name_case',
        'passport_name',
        'passenger_type',
        // Cancelled on its own while the rest of the booking travels (PassengerCancellationService).
        'cancellation_id',
        'cancelled_at',
        'dob',
        // Plain numeric age — Bus/Cab/Hotel's passenger-details step
        // captures this instead of a full date of birth; Flight is the
        // only vertical asking for `dob` (passport/MRZ purposes on
        // international travel), so the two fields deliberately coexist
        // without either one deriving the other.
        'age',
        'gender',
        'passport_number',
        'passport_issue_date',
        'passport_expiry_date',
        'passport_country',
        'nationality',
        'document_type',
        'document_number',
        'seat_number',
        // Per traveller (gaps-3): ticket number, PAN and EMD numbers for paid seats, meals and bags.
        'ticket_number',
        'pan',
        'emd_numbers',
    ];

    protected $casts = [
        'dob' => 'date',
        'age' => 'integer',
        'passport_number' => 'encrypted',
        'passport_issue_date' => 'date',
        'passport_expiry_date' => 'date',
        'document_number' => 'encrypted',
        'pan' => 'encrypted',
        'emd_numbers' => 'array',
        'created_at' => 'datetime',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function ancillaries()
    {
        return $this->hasMany(BookingAncillary::class);
    }
}
