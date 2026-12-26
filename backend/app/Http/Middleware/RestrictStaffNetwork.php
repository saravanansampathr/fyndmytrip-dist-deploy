<?php

namespace App\Http\Middleware;

use App\Support\Security\SecurityEvents;
use App\Support\Security\StaffNetwork;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When STAFF_IP_ALLOWLIST is set, super admin and staff tokens only work from
 * those addresses, so a stolen staff password or token is useless from
 * anywhere else. See App\Support\Security\StaffNetwork.
 */
class RestrictStaffNetwork
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');
        if ($user && ! StaffNetwork::allows($user, $request->ip())) {
            SecurityEvents::record('staff_ip_blocked', ['email' => $user->email, 'path' => $request->path()], $user->id, $user->tenant_id);

            return response()->json(['message' => 'Admin logins only work from the office network.'], 403);
        }

        return $next($request);
    }
}
