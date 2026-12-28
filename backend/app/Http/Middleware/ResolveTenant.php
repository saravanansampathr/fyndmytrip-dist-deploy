<?php

namespace App\Http\Middleware;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves "which tenant is this request acting as" and binds it into the
 * shared TenantContext before any tenant-scoped query runs — see the System
 * Architecture Document's tenant-context middleware description and
 * Database Design Document §3.5 (the closure table this middleware's
 * cross-tenant bypass decision ultimately gates access to).
 */
class ResolveTenant
{
    public function __construct(protected TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user) {
            // A suspended or deactivated login stops working at once, even
            // with a token issued before (or an API token that was missed).
            if ($user->status !== User::STATUS_ACTIVE) {
                $token = $user->currentAccessToken();
                if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
                    $token->delete();
                }

                return response()->json(['message' => 'This account is not active.'], 401);
            }

            $tenant = $user->tenant;

            // The phone app only works with its own brand's accounts (see
            // BrandAccess). A session from another brand (for example one
            // signed in before this rule) is ended, so the app signs out.
            if (\App\Domains\Tenancy\Services\BrandAccess::isAppRequest($request) && $request->headers->has('X-Storefront-Host')
                && ! app(\App\Domains\Tenancy\Services\BrandAccess::class)->canSignIn($user, $this->resolveTenantFromHost($request), true)) {
                return response()->json(['message' => 'This account belongs to another site. Please sign in again.'], 401);
            }

            if ($tenant) {
                $this->context->set($tenant);

                // Super Admin and platform Staff operate the Master Admin
                // Console across every tenant by default; scoping them down
                // to a single tenant is done explicitly per-endpoint via
                // TenantContext::set(), not by the middleware.
                if (in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF], true)) {
                    $this->context->bypass();
                }
            }
        } else {
            $tenant = $this->resolveTenantFromHost($request);

            if ($tenant) {
                $this->context->set($tenant);
            }
        }

        if (isset($tenant) && $tenant && ! $tenant->isActive() && ! $request->routeIs('auth.*')) {
            abort(403, 'This tenant is not currently active.');
        }

        // Maintenance mode and the services this account may sell.
        if ($blocked = app(\App\Domains\Settings\Services\SiteControls::class)->check($request, $tenant ?? null)) {
            return $blocked;
        }

        return $next($request);
    }

    /**
     * The storefront's hostname. A browser cannot fake its Origin header,
     * so when there is one the X-Storefront-Host header must name the same
     * site (otherwise a page on one site could act as another account's
     * storefront). Server-to-server and app calls send no Origin.
     */
    public static function storefrontHost(Request $request): string
    {
        $claimed = strtolower(trim((string) $request->header('X-Storefront-Host')));
        $claimed = preg_replace('/:\d+$/', '', $claimed);
        $origin = $request->headers->get('Origin');
        $originHost = $origin ? strtolower((string) parse_url($origin, PHP_URL_HOST)) : '';

        if ($claimed !== '' && preg_match('/^[a-z0-9.-]{1,253}$/', $claimed)) {
            if ($originHost === '' || $originHost === $claimed) {
                return $claimed;
            }
        }

        return $originHost !== '' ? $originHost : $request->getHost();
    }

    public function resolveTenantFromHost(Request $request): ?Tenant
    {
        // The storefront (e.g. fyndmytrip.com, or a White-Label Partner's
        // own custom_domain) and the API (api.fyndmytrip.com) are
        // deliberately separate origins in this deployment — see
        // config/cors.php. That means $request->getHost() here is *always*
        // the API's own hostname, never the domain a shopper actually typed
        // into their browser, so resolving a tenant by Host alone silently
        // falls back to the Master tenant for every White-Label domain.
        //
        // The frontend (api/client.ts) sends the real storefront hostname in
        // this header on every request so cross-domain white-labeling can
        // work at all. Trusting a client-supplied header is safe here only
        // because it's used exactly the way getHost() was already being
        // used: to look up a *public* storefront's branding/config, the same
        // information that domain's own visitors already see — it does not
        // grant access to any other tenant's authenticated/private data,
        // and a header naming an unknown domain just falls through to the
        // Master tenant below, same as today.
        $host = self::storefrontHost($request);

        // A partner's own domain wins, but never for FyndMyTrip's own addresses
        // (an old row saved before PartnerDomain checks existed cannot take
        // fyndmytrip.com or another partner's subdomain).
        $tenant = \App\Support\Security\PartnerDomain::canResolve($host)
            ? Tenant::query()->where('custom_domain', $host)->first()
            : null;

        if ($tenant) {
            return $tenant;
        }

        $suffix = config('tenancy.default_hosting_suffix');

        if ($suffix && str_ends_with($host, $suffix)) {
            $subdomain = substr($host, 0, -strlen($suffix));

            // FyndMyTrip's own hosts (www., demo., api. …) are the master
            // site, not a partner that doesn't exist.
            if (in_array($subdomain, Tenant::RESERVED_SUBDOMAINS, true)) {
                return Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
            }

            return Tenant::query()->where('subdomain', $subdomain)->first();
        }

        // No custom domain / subdomain match — fall back to the Master
        // tenant so the default fyndmytrip.com B2C storefront still works.
        return Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
    }
}
