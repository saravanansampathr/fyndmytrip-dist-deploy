<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Models\User;

/**
 * Booking status for the assistant. A booking is shown only when the person
 * proves it is theirs: they are signed in as the person who booked it, or
 * they give the email or mobile number on the booking. The check is done
 * here, in code; nothing the customer or an AI says can skip it. Read only:
 * no cancel, refund, change or payment is possible from here.
 */
class BookingLookup
{
    public const MAX_FAILED = 3;

    public const STATUS_WORDS = [
        Booking::STATUS_CART => 'not completed (no payment received)',
        Booking::STATUS_HELD => 'on hold, waiting for payment',
        Booking::STATUS_CONFIRMED => 'confirmed',
        Booking::STATUS_TICKETED => 'confirmed and ticketed',
        Booking::STATUS_CANCELLED => 'cancelled',
        Booking::STATUS_FAILED => 'not completed',
        Booking::STATUS_REFUNDED => 'cancelled and refunded',
    ];

    /**
     * The booking with this code, if it belongs to the site the customer is
     * on (a partner's assistant never shows the main site's or another
     * partner's bookings; the main site's assistant sees every account's).
     */
    public function find(string $code, ?Tenant $site = null): ?Booking
    {
        $b = Booking::withoutTenantScope()->where('booking_code', strtoupper(trim($code)))->first();
        if (! $b || ! $site || $site->type === Tenant::TYPE_MASTER) {
            return $b;
        }
        $allowed = app(TenantService::class)->getDescendantIdsRobust($site);
        $allowed[] = $site->id;

        return in_array((int) $b->tenant_id, array_map('intval', $allowed), true)
            || in_array((int) $b->agent_tenant_id, array_map('intval', $allowed), true) ? $b : null;
    }

    /** Is this the signed-in person's own booking? */
    public function ownedBy(Booking $b, ?User $user): bool
    {
        return $user !== null && ! $user->is_guest && (int) $b->created_by_user_id === (int) $user->id;
    }

    /** Does the email or mobile the person typed match the booking? */
    public function contactMatches(Booking $b, string $answer): bool
    {
        $answer = trim($answer);
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $answer, $m)) {
            return $b->contact_email !== null && strcasecmp(trim($b->contact_email), $m[0]) === 0;
        }
        $digits = preg_replace('/\D/', '', $answer);
        $phone = preg_replace('/\D/', '', (string) $b->contact_phone);

        return strlen($digits) >= 10 && strlen($phone) >= 10 && substr($digits, -10) === substr($phone, -10);
    }

    /** Only what the customer needs: no supplier, margin or payment details. */
    public function summary(Booking $b): array
    {
        $refund = RefundTransaction::query()->where('booking_id', $b->id)->latest('id')->first();
        $status = $b->status;

        return [
            'code' => $b->booking_code,
            'service' => $b->module,
            'status' => self::STATUS_WORDS[$status] ?? str_replace('_', ' ', (string) $status),
            'travel_date' => $b->travel_date_start?->format('d M Y'),
            'refund' => $refund ? [
                'amount' => '₹'.number_format((float) $refund->requested_amount, 2),
                'status' => match ($refund->status) {
                    RefundTransaction::STATUS_COMPLETED => 'paid back',
                    RefundTransaction::STATUS_FAILED => 'needs our team (they will contact you)',
                    default => 'in progress',
                },
            ] : null,
        ];
    }
}
