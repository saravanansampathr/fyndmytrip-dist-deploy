<?php

namespace App\Http\Middleware;

use App\Domains\Auth\Services\TwoFactorService;
use App\Domains\Settings\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin settings → Security & health → "Roles that must use two-factor login".
 *
 * Signing in only told the portal to open the two-factor page; the token
 * itself worked everywhere. So a stolen staff password still opened the whole
 * back office. Now, while such a login has not set up two-factor, its token
 * only reaches the pages needed to set it up (and to sign out). Everything
 * else answers 403 with two_factor_setup_required, until the code is confirmed.
 *
 * Nothing changes until a role is ticked in that setting.
 */
class EnforceTwoFactorSetup
{
    /** [methods, path pattern relative to /api] still open before setup. */
    public const ALLOWED = [
        [['GET', 'POST'], '#^auth/(me|logout)$#'],
        [['POST'], '#^auth/change-password$#'],
        [['GET', 'POST'], '#^auth/two-factor(/(setup|confirm|recovery-codes))?$#'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $needsLogin = $route && collect($route->gatherMiddleware())
            ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth'));
        if (! $needsLogin) {
            return $next($request);
        }

        $user = $request->user('sanctum');
        if (! $user) {
            return $next($request);
        }

        $roles = (array) (app(SettingsService::class)->get('security')['require_2fa_roles'] ?? []);
        if (! in_array($user->role, $roles, true) || app(TwoFactorService::class)->isEnabled($user)) {
            return $next($request);
        }

        $path = preg_replace('#^api/#', '', ltrim($request->path(), '/'));
        foreach (self::ALLOWED as [$methods, $pattern]) {
            if (in_array(strtoupper($request->method()), $methods, true) && preg_match($pattern, $path)) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Turn on two-factor login first (Login security). Your role must use it.',
            'two_factor_setup_required' => true,
        ], 403);
    }
}
