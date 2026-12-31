<?php

namespace App\Http\Middleware;

use App\Domains\Tenancy\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for unlimited white-label domains. Runs before Laravel's HandleCors
 * and, when the browser's Origin is an active account's own custom domain
 * (or a subdomain of the platform hosting suffix), adds exactly that origin
 * to the allowed list for this one request. Every other origin is still
 * refused, so a random site cannot call the API with a visitor's cookies.
 */
class AllowTenantOrigins
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) $request->headers->get('Origin');
        if ($origin !== '' && config('security.cors_allow_tenant_domains') && self::isTenantOrigin($origin)) {
            $allowed = (array) config('cors.allowed_origins', []);
            if (! in_array($origin, $allowed, true) && ! in_array('*', $allowed, true)) {
                $allowed[] = $origin;
                config(['cors.allowed_origins' => $allowed]);
            }
        }

        return $next($request);
    }

    public static function isTenantOrigin(string $origin): bool
    {
        $parts = parse_url($origin);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || ! in_array($scheme, ['https', 'http'], true) || isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return false;
        }
        // Live sites must be HTTPS; plain http only for local development.
        if ($scheme === 'http' && app()->environment('production')) {
            return false;
        }

        $suffix = strtolower((string) config('tenancy.default_hosting_suffix'));
        if ($suffix !== '' && str_ends_with($host, $suffix) && preg_match('/^[a-z0-9-]+$/', substr($host, 0, -strlen($suffix)))) {
            return true;
        }

        return in_array($host, self::activeDomains(), true);
    }

    /** Active accounts' custom domains, cached for 5 minutes. */
    public static function activeDomains(): array
    {
        try {
            return Cache::remember('security:tenant-domains', 300, fn () => Tenant::query()
                ->whereNotNull('custom_domain')->where('status', Tenant::STATUS_ACTIVE)->where('dns_status', Tenant::DNS_VERIFIED)
                ->pluck('custom_domain')->map(fn ($d) => strtolower(trim($d)))->filter()->values()->all());
        } catch (\Throwable) {
            return [];
        }
    }
}
