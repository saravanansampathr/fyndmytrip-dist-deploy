<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers when a signed-in person last used the site or app (at most
 * once an hour per person), so Customer journeys can tell a quiet account
 * from an active one. Tokens last for weeks, so the last sign-in alone
 * says little.
 */
class TouchLastActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        try {
            $user = $request->user();
            if ($user && ! $user->is_guest && Cache::add('fmt:active:'.$user->id, 1, 3600)) {
                $user->newQuery()->whereKey($user->id)->update(['last_active_at' => now()]);
            }
        } catch (\Throwable) {
        }

        return $response;
    }
}
