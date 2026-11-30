<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One payment / confirmation at a time per booking (route middleware
 * 'booking.lock'). Without it, two clicks or two scripted requests sent at
 * the same moment could both see the booking as "held" and both debit the
 * wallet, redeem the coupon or ticket with the supplier. The second
 * request waits up to 10 seconds; if the first is still running it gets a
 * 409 "already being processed". The booking bound to the route is
 * re-read after the lock is taken so status checks see the latest data.
 */
class SerializeBookingPayments
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $bound = $route?->parameter('booking') ?? $route?->parameter('id');
        $id = $bound instanceof Model ? $bound->getKey() : $bound;
        if ($id === null || $id === '') {
            return $next($request);
        }

        $lock = Cache::lock('booking-payment:'.$id, 120);
        try {
            $lock->block((int) config('security.booking_lock_wait_seconds', 10));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return response()->json(['message' => 'This booking is already being processed. Please wait a moment and refresh.'], 409);
        }

        try {
            if ($bound instanceof Model) {
                $bound->refresh();
            }

            return $next($request);
        } finally {
            $lock->release();
        }
    }
}
