<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Standard browser-security headers on every API response. The API only
 * returns JSON, files and PDFs, so it never needs to run scripts or be
 * framed: JSON responses get a deny-everything Content-Security-Policy.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Content-Type-Options', 'nosniff');
        // A page that names who may frame it (the WhatsApp inbox inside the CRM) keeps that.
        $csp = (string) $h->get('Content-Security-Policy');
        if (! (str_contains($csp, 'frame-ancestors') && ! str_contains($csp, "frame-ancestors 'none'"))) {
            $h->set('X-Frame-Options', 'DENY');
        }
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        $h->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $type = (string) $h->get('Content-Type');
        // A page that sets its own policy (the app's bot-check page) keeps it.
        if (! $h->has('Content-Security-Policy') && ($type === '' || str_contains($type, 'json') || str_contains($type, 'text/html'))) {
            $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        }

        if ($request->isSecure() && ($age = (int) config('security.headers.hsts_max_age')) > 0) {
            $h->set('Strict-Transport-Security', "max-age={$age}; includeSubDomains");
        }

        // Signed-in answers must never be stored by shared caches/proxies.
        if ($request->bearerToken()) {
            $h->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
