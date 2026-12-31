<?php

namespace App\Providers;

use App\Domains\Booking\Models\Booking;
use App\Models\User;
use Illuminate\Support\ServiceProvider;

/**
 * Daily booking limit per login (gaps-4). When a booking made by a login with a
 * limit becomes a real booking (on hold, confirmed or ticketed), the day's total
 * for that login, this booking included, must stay within the limit.
 */
class PartnerStaffServiceProvider extends ServiceProvider
{
    /** Bookings that don't count against the day's limit. */
    public const NOT_COUNTED = [Booking::STATUS_CART, Booking::STATUS_FAILED, Booking::STATUS_CANCELLED];

    public function boot(): void
    {
        Booking::saving(function (Booking $b) {
            if (! $b->created_by_user_id || in_array($b->status, self::NOT_COUNTED, true)) {
                return;
            }
            // Checked once, when the booking first becomes real (new, or out of the cart). Never later:
            // a price change after it is held or paid must not stop a booking that is already paid for.
            if ($b->exists && (! $b->isDirty('status') || ! in_array($b->getOriginal('status'), self::NOT_COUNTED, true))) {
                return;
            }
            $user = User::query()->find($b->created_by_user_id);
            if (! $user || $user->daily_booking_limit === null || (float) $user->daily_booking_limit <= 0) {
                return;
            }
            $today = Booking::withoutTenantScope()->where('created_by_user_id', $user->id)->whereDate('created_at', now()->toDateString())
                ->whereNotIn('status', self::NOT_COUNTED)->when($b->exists, fn ($q) => $q->whereKeyNot($b->id))->sum('gross_amount');
            $total = (float) $today + (float) $b->gross_amount;
            abort_if($total > (float) $user->daily_booking_limit + 0.001, 422,
                'This login can book up to ₹'.number_format((float) $user->daily_booking_limit, 2).' a day and has booked ₹'.number_format((float) $today, 2)
                .' today. Ask your account admin to raise the limit.');
        });
    }
}
