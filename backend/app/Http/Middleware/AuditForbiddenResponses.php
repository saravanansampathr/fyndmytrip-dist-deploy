<?php

namespace App\Http\Middleware;

use App\Support\Security\SecurityEvents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records every "403 Forbidden" answer to a signed-in user in the security
 * audit trail. Access checks live in many controllers; a burst of these
 * from one account is the usual sign of someone probing other accounts'
 * bookings, wallets or admin screens.
 */
class AuditForbiddenResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 403 && ($user = $request->user())) {
            SecurityEvents::record('forbidden', [
                'method' => $request->method(),
                'path' => mb_substr($request->path(), 0, 191),
            ], $user->id, $user->tenant_id);
        }

        return $response;
    }
}
