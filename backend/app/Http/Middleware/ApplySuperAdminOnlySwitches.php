<?php

namespace App\Http\Middleware;

use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two switches in Admin settings → Security & health that a super admin can
 * turn on (both off by default):
 *
 *  - money_actions_super_admin_only: staff logins keep bookings, tickets and
 *    support, but every action that moves or prices money (MONEY below) is
 *    for super admins only.
 *  - back_office_super_admin_only: staff logins can only see their own
 *    profile, password and two-factor pages; the back office is for super
 *    admins only.
 *
 * Only the "staff" role is affected. Partners and agents have their own,
 * narrower rights, and travellers are limited by RestrictCustomerSessions.
 */
class ApplySuperAdminOnlySwitches
{
    /** [methods, path pattern relative to /api]: actions that move or price money. */
    public const MONEY = [
        [['PATCH', 'PUT'], '#^credit/\d+$#'],
        [['POST'], '#^offline-payments/\d+/(approve|reject)$#'],
        [['POST'], '#^admin/loyalty/adjust$#'],
        [['POST'], '#^reports/bookings/\d+/refunds(/\d+/(complete|fail))?$#'],
        [['POST'], '#^admin/failed-bookings/\d+/(refund|issue)$#'],
        [['POST'], '#^admin/gateway-settlements/\d+/mark-paid$#'],
        [['POST', 'PUT', 'PATCH', 'DELETE'], '#^(cashback-rules|commission-rules|markup-rules)(/\d+)?$#'],
        [['POST', 'PUT', 'DELETE'], '#^admin/card-fee-rules(/\d+)?$#'],
        [['POST', 'PUT', 'DELETE'], '#^admin/coupons(/\d+(/(banner|publish|unpublish))?)?$#'],
        [['POST', 'PUT', 'DELETE'], '#^admin/partner-gateways/\d+/(payment|settings|[a-z]+/\d+)$#'],
        [['POST', 'PUT', 'PATCH', 'DELETE'], '#^payment-gateway-configs(/\d+)?$#'],
        [['POST'], '#^holiday-packages/[^/]+/adjust-prices$#'],
        [['POST'], '#^(group-bookings|hotel-group-bookings)/\d+/(quote|finalize)$#'],
        [['PUT'], '#^bookings/\d+/customer-markup$#'],
        [['PUT'], '#^admin/settings/(tax|loyalty|currency)$#'],
    ];

    /** Still open to staff when the whole back office is super admin only. */
    public const OWN_ACCOUNT = [
        [['GET', 'POST'], '#^auth/(me|logout)$#'],
        [['PUT'], '#^auth/profile$#'],
        [['POST'], '#^auth/change-password$#'],
        [['GET', 'POST'], '#^auth/two-factor(/(setup|confirm|recovery-codes|disable))?$#'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $needsLogin = $route && collect($route->gatherMiddleware())
            ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth'));
        $user = $needsLogin ? $request->user('sanctum') : null;
        if (! $user || $user->role !== User::ROLE_STAFF) {
            return $next($request);
        }

        $security = app(SettingsService::class)->get('security');
        $path = preg_replace('#^api/#', '', ltrim($request->path(), '/'));

        if (! empty($security['back_office_super_admin_only']) && ! self::matches(self::OWN_ACCOUNT, $request->method(), $path)) {
            return response()->json(['message' => 'The back office is open to super admins only.'], 403);
        }
        if (! empty($security['money_actions_super_admin_only']) && self::matches(self::MONEY, $request->method(), $path)) {
            return response()->json(['message' => 'Only a super admin can do this (money actions are super admin only).'], 403);
        }

        return $next($request);
    }

    public static function matches(array $rules, string $method, string $path): bool
    {
        foreach ($rules as [$methods, $pattern]) {
            if (in_array(strtoupper($method), $methods, true) && preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }
}
