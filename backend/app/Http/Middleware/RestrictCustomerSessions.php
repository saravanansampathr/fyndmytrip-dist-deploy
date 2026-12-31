<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Travellers (role "customer") share their account with the site's own
 * admins: a FyndMyTrip customer sits in the master account and a partner's
 * customer in that partner's account. Back-office pages that only checked
 * "same account" therefore let any signed-up traveller list every booking
 * and payment of the site, change the site's domain and branding, create
 * API keys or cashback rules, and so on.
 *
 * So a traveller's login works only on the pages a traveller needs (own
 * profile, own trips, booking and paying, wallet, rewards, support). Every
 * other signed-in page answers 403, whatever the role's permissions say.
 * New traveller pages must be added here (deny by default).
 */
class RestrictCustomerSessions
{
    /** [methods, path pattern relative to /api]. */
    public const ALLOWED = [
        // Cancel some travellers of an own booking (Dec 30 2026).
        [['GET'], '#^my-bookings/\d+/travellers/cancel-quote$#'],
        [['POST'], '#^my-bookings/\d+/travellers/cancel$#'],
        // Amendments (31 Dec 2026): ask for a change, answer the quote, follow it up.
        [['GET', 'POST'], '#^my-bookings/\d+/amendments$#'],
        [['GET'], '#^amendments(/AMD\d+)?$#'],
        [['POST'], '#^amendments/AMD\d+/(decide|withdraw|notes)$#'],
        // Own account, privacy and two-factor login.
        [['GET', 'POST'], '#^auth/(me|logout|refresh)$#'],
        [['PUT'], '#^auth/profile$#'],
        [['POST'], '#^auth/profile/contact-code$#'],
        [['POST'], '#^auth/change-password$#'],
        [['GET', 'POST'], '#^auth/two-factor(/(setup|confirm|recovery-codes|disable))?$#'],
        [['GET', 'PUT', 'POST'], '#^privacy(/(consent|export|delete-account))?$#'],
        // Card / UPI payment for own bookings (each checks the booking is theirs).
        [['POST'], '#^payments/checkout$#'],
        [['GET'], '#^payments/quote$#'],
        // Payment page extras: charge per method, bank / wallet / UPI offers (Dec 28 2026).
        [['GET'], '#^payments/(charges|offers)$#'],
        [['GET'], '#^payments/checkout/\d+/status$#'],
        [['POST'], '#^payments/checkout/\d+/closed$#'],
        // Wallet, rewards, fare alerts.
        [['GET'], '#^wallet(/statement)?$#'],
        [['POST'], '#^wallet/topup$#'],
        [['GET'], '#^loyalty$#'],
        [['POST'], '#^loyalty/redeem$#'],
        [['GET', 'PUT', 'DELETE'], '#^loyalty/bookings/\d+$#'],
        [['GET', 'POST'], '#^fare-alerts$#'],
        [['DELETE'], '#^fare-alerts/\d+$#'],
        // My trips, travellers, reviews, wishlist, payments.
        [['GET'], '#^my-bookings$#'],
        [['GET'], '#^my-bookings/\d+/(cancellation-quote|manage)$#'],
        [['POST'], '#^my-bookings/\d+/(cancel|change-requests)$#'],
        [['GET', 'POST'], '#^my/(travellers|reviews|wishlist)$#'],
        [['PUT', 'PATCH', 'DELETE'], '#^my/(travellers|reviews|wishlist)/\d+$#'],
        [['POST'], '#^my/travellers/\d+/used$#'],
        [['GET'], '#^my-payments$#'],
        [['GET', 'POST'], '#^recent-searches$#'],
        // Help & support (own tickets only, see SupportTicketController).
        [['GET', 'POST'], '#^support-tickets$#'],
        [['GET'], '#^support-tickets/\d+$#'],
        // The tickets screen asks who can be assigned; travellers get an empty list.
        [['GET'], '#^support-tickets/assignable-users$#'],
        [['POST'], '#^support-tickets/\d+/replies$#'],
        // Booking and paying (ProtectCustomerBookings keeps them to own bookings).
        [['POST'], '#^coupons/validate$#'],
        [['GET'], '#^flights/ancillary-catalog$#'],
        [['GET', 'POST'], '#^(flights|hotels|bus|cabs|insurance|cruises|activities)/bookings$#'],
        [['GET', 'POST', 'DELETE'], '#^(flights|hotels|bus|cabs|insurance|cruises|activities)/bookings/\d+(/[a-z.\-]+)?$#'],
        // Manual inventory bookings (inventory/hotels|buses/{id}/bookings) are staff-only since 29 Dec 2026 (audit SEC-1).
        [['POST'], '#^packages/[^/]+/bookings$#'],
        [['POST'], '#^(holiday|visa)-bookings/\d+/(confirm|pay)$#'],
        [['POST'], '#^visa/\d+/applications$#'],
        [['GET'], '#^bookings/\d+/invoice\.pdf$#'],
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
        if (! $user || $user->role !== User::ROLE_CUSTOMER || $user->is_guest) {
            // Guests have their own, narrower list (RestrictGuestCheckoutSessions).
            return $next($request);
        }

        if (self::allows($request->method(), $request->path())) {
            return $next($request);
        }

        // AuditForbiddenResponses records this 403 in the security trail.
        return response()->json(['message' => 'This page is not available for traveller accounts.'], 403);
    }

    public static function allows(string $method, string $path): bool
    {
        $path = preg_replace('#^api/#', '', ltrim($path, '/'));
        foreach (self::ALLOWED as [$methods, $pattern]) {
            if (in_array(strtoupper($method), $methods, true) && preg_match($pattern, $path)) {
                return true;
            }
        }

        return false;
    }
}
