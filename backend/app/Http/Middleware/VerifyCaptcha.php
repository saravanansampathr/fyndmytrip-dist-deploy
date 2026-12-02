<?php

namespace App\Http\Middleware;

use App\Support\Security\SecurityEvents;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bot check for public forms (route middleware 'captcha'). Does nothing
 * until CAPTCHA_PROVIDER and CAPTCHA_SECRET are set in .env; then the
 * website must send the widget's token as "captcha_token" (or the
 * X-Captcha-Token header). Supports Cloudflare Turnstile, Google
 * reCAPTCHA (v2/v3) and hCaptcha. Only routes that carry this middleware
 * are checked (public forms); the partner API does not. The phone app
 * cannot show the widget, so once this is switched on the app's sign-up and
 * forgot-password calls are refused too, until the app gets its own check
 * (Play Integrity / App Attest). See docs/security/GO_LIVE_AUDIT_2026-12.md.
 */
class VerifyCaptcha
{
    protected const VERIFY_URLS = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
        'hcaptcha' => 'https://api.hcaptcha.com/siteverify',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $provider = strtolower((string) config('security.captcha.provider'));
        $secret = (string) config('security.captcha.secret');
        if ($provider === '' || $secret === '' || ! isset(self::VERIFY_URLS[$provider])) {
            return $next($request);
        }

        $token = (string) ($request->input('captcha_token') ?: $request->header('X-Captcha-Token'));
        if ($token === '' || ! $this->passes($provider, $secret, $token, (string) $request->ip())) {
            SecurityEvents::record('captcha_failed', ['path' => $request->path()]);

            return response()->json([
                'message' => 'Please complete the "I am not a robot" check and try again.',
                'errors' => ['captcha_token' => ['Please complete the "I am not a robot" check.']],
            ], 422);
        }

        return $next($request);
    }

    protected function passes(string $provider, string $secret, string $token, string $ip): bool
    {
        try {
            $res = Http::asForm()->timeout(5)->post(self::VERIFY_URLS[$provider], [
                'secret' => $secret, 'response' => $token, 'remoteip' => $ip,
            ]);
            if (! $res->successful() || $res->json('success') !== true) {
                return false;
            }
            $score = $res->json('score');

            return $score === null || (float) $score >= (float) config('security.captcha.min_score', 0.5);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
