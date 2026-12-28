<?php

namespace App\Http\Middleware;

use App\Domains\WhatsApp\Services\WhatsAppAddon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * WhatsApp is a paid add-on for tenants (see WhatsAppAddon). Any signed-in
 * login of a tenant that has not bought it is kept out of the WhatsApp inbox
 * API (/api/whatsapp/...). Platform staff, and the public parts (Meta's
 * webhook, the inbox page itself, payment links) are not affected.
 */
class RequireWhatsAppAddon
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/whatsapp/*')) {
            return $next($request);
        }
        $user = auth('sanctum')->user();
        if (! $user || $user->isPlatformStaff()) {
            return $next($request);
        }
        if ($user->tenant_id !== null && app(WhatsAppAddon::class)->isOnForTenantId($user->tenant_id)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'WhatsApp is an extra service for your account. Ask us to switch it on, then you can link your own WhatsApp number here.',
            'addon_required' => true,
        ], 403);
    }
}
