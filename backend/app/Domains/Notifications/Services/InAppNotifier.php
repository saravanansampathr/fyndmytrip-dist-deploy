<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\UserNotification;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * In-app notifications (the bell in the portal header, gaps-2).
 *
 * Callers say who should know and what happened; nothing here sends email or
 * SMS. A failure never stops the caller's own work. The same event for the same
 * person and subject within two minutes is written once.
 *
 * Audiences:
 *  - user():          one login
 *  - staff():         FyndMyTrip's own staff (super admins and staff), optionally only those with a right
 *  - accountAdmins(): the admin logins of a partner account (agent, sub-agent, white-label admin)
 *  - forBooking():    the person who booked, plus the admins of the partner account it was booked under
 */
class InAppNotifier
{
    public const STAFF_ROLES = [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF];

    public const ADMIN_ROLES = [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT, User::ROLE_API_USER];

    /** @param iterable<User>|User|null $users */
    public function notify($users, string $type, string $title, ?string $body = null, ?string $link = null, ?string $subjectType = null, ?int $subjectId = null, ?int $exceptUserId = null): int
    {
        $made = 0;
        try {
            $list = $users instanceof User ? collect([$users]) : collect($users ?? []);
            foreach ($list->filter()->unique('id') as $u) {
                if ($exceptUserId && (int) $u->id === $exceptUserId) {
                    continue;
                }
                if ($subjectId && UserNotification::query()->where('user_id', $u->id)->where('type', $type)->where('subject_id', $subjectId)
                    ->where('created_at', '>=', now()->subMinutes(2))->exists()) {
                    continue;
                }
                UserNotification::query()->create([
                    'user_id' => $u->id, 'tenant_id' => $u->tenant_id, 'type' => mb_substr($type, 0, 40),
                    'title' => mb_substr($title, 0, 150), 'body' => $body !== null ? mb_substr($body, 0, 500) : null,
                    'link' => $link !== null ? mb_substr($link, 0, 255) : null, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
                ]);
                $made++;
            }
        } catch (Throwable $e) {
            Log::warning('In-app notification not written', ['type' => $type, 'error' => $e->getMessage()]);
        }

        return $made;
    }

    /** Active FyndMyTrip staff; with $permission, only those who have that right. */
    public function staff(?string $permission = null): Collection
    {
        return User::query()->whereIn('role', self::STAFF_ROLES)->where('status', User::STATUS_ACTIVE)->get()
            ->filter(fn (User $u) => $permission === null || $u->hasPermission($permission))->values();
    }

    public function accountAdmins(?int $tenantId): Collection
    {
        if (! $tenantId) {
            return collect();
        }

        return User::query()->where('tenant_id', $tenantId)->whereIn('role', self::ADMIN_ROLES)->where('status', User::STATUS_ACTIVE)->get();
    }

    /** The booker, and the admins of the partner account the booking belongs to (not the master account). */
    public function forBooking(Booking $booking, string $type, string $title, ?string $body = null, ?int $exceptUserId = null): int
    {
        $people = collect();
        if ($booking->created_by_user_id && ($u = User::query()->find($booking->created_by_user_id))) {
            $people->push($u);
        }
        $tenant = $booking->tenant_id ? Tenant::query()->find($booking->tenant_id) : null;
        if ($tenant && $tenant->type !== Tenant::TYPE_MASTER) {
            $people = $people->merge($this->accountAdmins($tenant->id));
        }
        $made = 0;
        foreach ($people->unique('id') as $u) {
            $made += $this->notify($u, $type, $title, $body, $this->bookingLink($booking, $u), 'booking', $booking->id, $exceptUserId);
        }

        return $made;
    }

    /** Customers open My bookings; partner and staff logins open the booking's activity page. */
    public function bookingLink(Booking $booking, User $u): string
    {
        return $u->role === User::ROLE_CUSTOMER ? '/my-bookings' : '/booking-activity/'.$booking->id;
    }

    public static function bookingName(Booking $b): string
    {
        return trim(ucfirst((string) $b->module).' booking '.($b->booking_code ?: $b->booking_reference));
    }
}
