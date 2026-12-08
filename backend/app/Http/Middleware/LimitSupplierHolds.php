<?php

namespace App\Http\Middleware;

use App\Domains\Booking\Models\Booking;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caps supplier holds (PNRs): how many unpaid holds one login may keep at
 * the same time, and how many new holds a login (or, for guest checkout,
 * an address) may make per hour. Limits are in config/security.php
 * (hold_limits); switched off with the other rate limits for test runs
 * (RATE_LIMITS_ENABLED=false). Staff are not limited.
 */
class LimitSupplierHolds
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('security.rate_limits.enabled', true)) {
            return $next($request);
        }

        $user = $request->user('sanctum');
        $limits = config('security.hold_limits', []);

        if (! $user) {
            $key = 'supplier-holds:ip:'.$request->ip();
            $perHour = (int) ($limits['guest_per_hour'] ?? 6);
            if (RateLimiter::tooManyAttempts($key, $perHour)) {
                return $this->refuse($request, null, 'guest_hourly', RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, 3600);

            return $next($request);
        }

        if ($user->isPlatformStaff()) {
            return $next($request);
        }

        $tier = $user->role === User::ROLE_CUSTOMER ? 'customer' : 'business';
        $open = (int) ($limits[$tier]['open'] ?? 3);
        $perHour = (int) ($limits[$tier]['per_hour'] ?? 10);

        $openHolds = Booking::withoutTenantScope()
            ->where('created_by_user_id', $user->id)
            ->where('status', Booking::STATUS_HELD)
            ->where('created_at', '>=', now()->subHours(3))
            ->count();
        if ($openHolds >= $open) {
            SecurityEvents::record('hold_limit_open', ['open' => $openHolds], $user->id, $user->tenant_id);

            return response()->json([
                'message' => "You already have {$openHolds} unpaid bookings on hold. Please pay for or cancel one (My Trips) before holding another.",
            ], 429);
        }

        $key = 'supplier-holds:user:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, $perHour)) {
            return $this->refuse($request, $user, 'user_hourly', RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);

        return $next($request);
    }

    protected function refuse(Request $request, ?User $user, string $why, int $retryAfter): Response
    {
        SecurityEvents::record('hold_limit_hour', ['why' => $why], $user?->id, $user?->tenant_id);

        return response()->json([
            'message' => 'Too many bookings started in a short time. Please try again in '.max(1, (int) ceil($retryAfter / 60)).' minutes.',
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
