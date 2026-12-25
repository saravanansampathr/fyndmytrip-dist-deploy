<?php

namespace App\Http\Middleware;

use App\Domains\Tenancy\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every request starts with no tenant chosen.
 *
 * TenantContext is a container singleton. Under PHP-FPM each request is a
 * fresh process, but anything that serves several requests from one process
 * (the test suite, a queue worker running HTTP calls, Octane) would otherwise
 * carry the previous request's tenant into the next one and hide scoping bugs.
 * ResolveTenant then sets the tenant for this request only.
 */
class ResetTenantContext
{
    public function __construct(protected TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        return $next($request);
    }
}
