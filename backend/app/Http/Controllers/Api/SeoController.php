<?php

namespace App\Http\Controllers\Api;

use App\Domains\Seo\Services\SeoService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Search-engine data for the public website (see SeoService). Public and
 * read-only: it returns what any visitor of the site can already see.
 * Called by the website's seo.php (server to server, with the site's host
 * in X-Storefront-Host) and by the portal on each page change.
 */
class SeoController extends Controller
{
    public function __construct(protected SeoService $seo) {}

    /** GET /api/seo/page?path=/packages/goa-beach-escape */
    public function page(Request $request)
    {
        $path = $this->path((string) $request->query('path', '/'));
        $tenant = $this->siteTenant($request);
        $key = 'seo:page:'.($tenant?->id ?? 0).':'.md5((string) $path);

        $data = Cache::remember($key, now()->addMinutes(max(1, (int) config('seo.cache_minutes', 10))), function () use ($request, $tenant, $path) {
            $this->seo->forRequest($this->guest($tenant));

            return [
                'site' => $this->seo->site($tenant),
                'page' => $path === null ? null : $this->seo->page($tenant, $path),
                'override' => $path === null ? null : $this->seo->override($tenant, $path),
            ];
        });
        if ($data['site']) {
            $data['organization'] = $this->seo->organization($data['site']);
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'public, max-age=120');
    }

    /** GET /api/seo/sitemap — database-driven URLs of this site. */
    public function sitemap(Request $request)
    {
        $tenant = $this->siteTenant($request);
        $data = Cache::remember('seo:sitemap:'.($tenant?->id ?? 0), now()->addMinutes(max(5, (int) config('seo.cache_minutes', 10))), function () use ($request, $tenant) {
            $this->seo->forRequest($this->guest($tenant));

            return ['site' => $this->seo->site($tenant), 'urls' => $this->seo->sitemap($tenant)];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * The site being visited, from its host name, also for a signed-in
     * visitor (their own account must not change what the site shows).
     */
    protected function siteTenant(Request $request): ?Tenant
    {
        $tenant = app(ResolveTenant::class)->resolveTenantFromHost($request);
        if ($tenant) {
            app(TenantContext::class)->set($tenant);
        }

        return $tenant;
    }

    /** Prices on these pages are always the public (guest) price. */
    protected function guest(?Tenant $tenant): Request
    {
        $r = Request::create('/', 'GET');
        $r->attributes->set('resolved_tenant', $tenant);

        return $r;
    }

    /** "/Packages/x/?a=1" -> "/packages/x"; null for anything not a plain site path. */
    protected function path(string $raw): ?string
    {
        $p = strtolower(rawurldecode((string) parse_url($raw, PHP_URL_PATH)));
        $p = '/'.trim($p, '/');
        if (strlen($p) > 255 || ! preg_match('#^/[a-z0-9/_.-]*$#', $p) || str_contains($p, '..')) {
            return null;
        }

        return $p;
    }
}
