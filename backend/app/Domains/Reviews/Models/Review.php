<?php

namespace App\Domains\Reviews\Models;

use Illuminate\Database\Eloquent\Model;

/** A traveller's review of one finished booking. Shown publicly once approved. */
class Review extends Model
{
    public const STATUSES = ['pending', 'approved', 'rejected'];

    public const TRAVELLER_TYPES = ['solo', 'couple', 'family', 'friends', 'business'];

    /** Aspects rated per service (1 to 5 each, all optional). */
    public const ASPECTS = [
        'hotel' => ['cleanliness', 'service', 'location', 'value'],
        'holiday' => ['itinerary', 'hotels', 'guide', 'value'],
        'flight' => ['punctuality', 'comfort', 'staff', 'value'],
        'bus' => ['punctuality', 'comfort', 'staff', 'value'],
        'default' => ['service', 'value'],
    ];

    protected $fillable = [
        'tenant_id', 'user_id', 'booking_id', 'module', 'subject_key', 'subject_name', 'rating', 'sub_ratings', 'title', 'body',
        'traveller_type', 'display_name', 'travel_date', 'status', 'moderation_note', 'moderated_by', 'moderated_at', 'reply', 'replied_at',
        'helpful_count',
    ];

    protected $casts = [
        'sub_ratings' => 'array',
        'travel_date' => 'date:Y-m-d',
        'moderated_at' => 'datetime',
        'replied_at' => 'datetime',
        'rating' => 'integer',
    ];

    public static function aspectsFor(string $module): array
    {
        return self::ASPECTS[$module] ?? self::ASPECTS['default'];
    }

    /** What the public sees: no email, booking or moderation details. */
    public function publicView(): array
    {
        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'sub_ratings' => $this->sub_ratings ?: (object) [],
            'title' => $this->title,
            'body' => $this->body,
            'traveller_type' => $this->traveller_type,
            'display_name' => $this->display_name,
            'travel_month' => $this->travel_date?->format('M Y'),
            'reply' => $this->reply,
            'helpful_count' => $this->helpful_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'verified' => true,
        ];
    }

    /** "Priya S." from a full name. */
    public static function shortName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)).'.' : '';

        return trim($first.' '.$last) ?: 'Traveller';
    }
}
