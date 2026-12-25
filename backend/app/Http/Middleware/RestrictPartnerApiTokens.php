<?php

namespace App\Http\Middleware;

use App\Support\Security\SecurityEvents;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A partner API token (from POST /partner/v1/token) only works on the
 * partner API (/api/partner/v1/...), where its client key's services, bound
 * domain, rate limit and revoke switch are checked. On every other API
 * address it is refused, so a leaked or revoked partner key cannot reach the
 * back office, wallets or markup rules.
 */
class RestrictPartnerApiTokens
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user('sanctum')?->currentAccessToken();
        if ($token instanceof PersonalAccessToken && in_array('partner', (array) $token->abilities, true)
            && ! $request->is('api/partner/v1/*')) {
            SecurityEvents::record('partner_token_outside_partner_api', ['path' => '/'.ltrim($request->path(), '/')], $token->tokenable_id);

            return response()->json(['message' => 'Partner API tokens only work on /api/partner/v1.'], 403);
        }

        return $next($request);
    }
}
