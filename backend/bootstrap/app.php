<?php

use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Behind Cloudflare / a load balancer, list its addresses in
        // TRUSTED_PROXIES so rate limits and audit logs see the visitor's real
        // IP (not the proxy's). Leave empty when visitors connect directly.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // White-label custom domains pass CORS (must run before HandleCors),
        // and every response carries the browser-security headers.
        $middleware->prepend(\App\Http\Middleware\AllowTenantOrigins::class);
        // Each request starts with no tenant (see ResetTenantContext).
        $middleware->prepend(\App\Http\Middleware\ResetTenantContext::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->api(prepend: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        ], append: [
            // Overall per-user / per-IP request limit (config/security.php).
            'throttle:api',
            // per_page 1..500 and page >= 1 on every list.
            \App\Http\Middleware\NormalizeListPaging::class,
            // Prefix decides gender; mobile numbers kept as +<code><number> (29 Dec 2026).
            \App\Http\Middleware\NormalizeTravellerInput::class,
            // AI crawlers and AI page fetchers may not read the API (config security.ai_crawlers).
            \App\Http\Middleware\BlockAiCrawlers::class,
            // Guests, travellers and agents see stand-in supplier codes (which suppliers we use stays private).
            \App\Http\Middleware\HideSupplierCodes::class,
            // Every 403 for a signed-in user goes to the security audit trail.
            \App\Http\Middleware\AuditForbiddenResponses::class,
            // Guest checkout tokens only work on their own booking's pages.
            \App\Http\Middleware\RestrictGuestCheckoutSessions::class,
            // Partner API tokens only work on /api/partner/v1 (their key's limits apply there).
            \App\Http\Middleware\RestrictPartnerApiTokens::class,
            // Customers only ever see and pay for their own bookings.
            \App\Http\Middleware\ProtectCustomerBookings::class,
            // Traveller logins only reach traveller pages (deny by default).
            \App\Http\Middleware\RestrictCustomerSessions::class,
            // Optional office / VPN allow-list for super admin and staff (STAFF_IP_ALLOWLIST).
            \App\Http\Middleware\RestrictStaffNetwork::class,
            // Super admin only switches: money actions, or the whole back office.
            \App\Http\Middleware\ApplySuperAdminOnlySwitches::class,
            // Roles that must use two-factor only reach the setup pages until it is on.
            \App\Http\Middleware\EnforceTwoFactorSetup::class,
            // Customer journeys: last time each person used the site or app.
            \App\Http\Middleware\TouchLastActive::class,
        ]);
        // Refuse guests and travellers before route limits and id lookups, so a
        // back-office page answers 403 whether the record exists or not.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\AuditForbiddenResponses::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\RestrictGuestCheckoutSessions::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\RestrictPartnerApiTokens::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\RestrictCustomerSessions::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\EnforceTwoFactorSetup::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\RestrictStaffNetwork::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\ApplySuperAdminOnlySwitches::class);
        // The tenant must be known before {booking}, {tenant}... ids are loaded
        // from the URL, so the tenant filter applies to those lookups too.
        // Without this, route-model binding ran first with no tenant set and
        // any back-office login could open another account's booking by id.
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\ResolveTenant::class);

        $middleware->alias([
            'tenant' => ResolveTenant::class,
            'permission' => EnsureUserHasPermission::class,
            'partner.api' => \App\Http\Middleware\AuthenticatePartnerApi::class,
            'partner.idempotent' => \App\Http\Middleware\EnsurePartnerIdempotency::class,
            'captcha' => \App\Http\Middleware\VerifyCaptcha::class,
            'booking.lock' => \App\Http\Middleware\SerializeBookingPayments::class,
            'hold.limit' => \App\Http\Middleware\LimitSupplierHolds::class,
        ]);

        // This is an API with no sign-in page: a signed-out request gets 401,
        // never a redirect to a "login" route that does not exist (that
        // answered 500 to every browser that opened an API address).
        $middleware->redirectGuestsTo(fn () => null);

        $middleware->statefulApi();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(function ($request, $e) {
            return $request->is('api/*') || $request->expectsJson();
        });

        // Email the alert list (Admin settings → Monitoring) about server
        // errors, at most once every 15 minutes for the same error.
        $exceptions->report(function (\Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException
                || $e instanceof \App\Domains\Payments\Exceptions\PaymentNotVerifiedException
                || app()->runningUnitTests()) {
                return;
            }
            try {
                $to = array_filter((array) app(\App\Domains\Settings\Services\SettingsService::class)->value('monitoring', 'alert_emails', []));
                $key = 'fyndmytrip:error-alert:'.md5(get_class($e).$e->getMessage());
                if (! $to || ! \Illuminate\Support\Facades\Cache::add($key, 1, now()->addMinutes(15))) {
                    return;
                }
                $body = get_class($e).': '.$e->getMessage()."\n\nAt ".$e->getFile().':'.$e->getLine()
                    ."\nURL: ".(request()?->fullUrl() ?? 'console')."\nTime: ".now()->toDateTimeString()
                    ."\n\nSee storage/logs/laravel.log on the server for the full trace.";
                \Illuminate\Support\Facades\Mail::raw($body, fn ($m) => $m->to($to)->subject('[FyndMyTrip] Server error: '.\Illuminate\Support\Str::limit($e->getMessage(), 80)));
            } catch (\Throwable) {
                // never let alerting break error handling
            }
        });
    })->create();
