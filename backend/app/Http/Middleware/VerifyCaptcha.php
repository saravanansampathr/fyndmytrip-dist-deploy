<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\BotGuard;
use App\Support\Security\SecurityEvents;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bot check for public entry points (route middleware 'captcha'): searches,
 * sign-in, sign-up, password reset, enquiries/leads, guest bookings,
 * newsletter, passport scans, the travel assistant. Does nothing until
 * CAPTCHA_PROVIDER and CAPTCHA_SECRET are set.
 *
 * A request passes with a valid human pass (X-Human-Pass, from POST
 * /api/bot-check, see BotGuard) or a fresh provider token ("captcha_token"
 * field or X-Captcha-Token header). The website, portal and phone app get
 * the pass automatically; the app shows the same check in a small web view.
 * Signed-in accounts (not guest sessions) are not challenged: they passed
 * the check when they signed in and keep their own per-user limits.
 */
class VerifyCaptcha
{
    public function __construct(protected BotGuard $guard) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->guard->enabled()) {
            return $next($request);
        }

        $user = $request->bearerToken() ? $request->user('sanctum') : null;
        if ($user instanceof User && ! $user->is_guest && $user->status === User::STATUS_ACTIVE) {
            return $next($request);
        }

        $passId = $this->guard->checkPass($request->header('X-Human-Pass'), $request);
        if ($passId !== null) {
            if ($this->guard->spend($passId)) {
                return $next($request);
            }
            SecurityEvents::record('bot_pass_overused', ['path' => $request->path()]);
        } else {
            $token = (string) ($request->input('captcha_token') ?: $request->header('X-Captcha-Token'));
            if ($token !== '' && $this->guard->verifyCaptcha($token, (string) $request->ip())) {
                return $next($request);
            }
        }

        SecurityEvents::record('captcha_failed', ['path' => $request->path()]);

        return response()->json([
            'message' => 'Please complete the "I am not a robot" check and try again.',
            'bot_check' => true,
            'errors' => ['captcha_token' => ['Please complete the "I am not a robot" check.']],
        ], 422);
    }
}
