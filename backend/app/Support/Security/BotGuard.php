<?php

namespace App\Support\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * One bot check for every public entry point: searches, sign-in, sign-up,
 * forgot/reset password, enquiries and other leads, guest bookings,
 * newsletter, passport scans, the travel assistant.
 *
 * The visitor solves the provider's check once (Cloudflare Turnstile is
 * invisible for almost everyone) and the API answers with a signed "human
 * pass" that the website, portal and phone app send as X-Human-Pass for the
 * next 30 minutes. A pass cannot be forged without APP_KEY, expires, and has
 * its own request budget, so one solved check cannot be resold to drive
 * thousands of searches. (It is not tied to the user agent: the phone app's
 * own requests and its passport web view send different ones.)
 *
 * Off until CAPTCHA_PROVIDER, CAPTCHA_SITE_KEY and CAPTCHA_SECRET are set.
 */
class BotGuard
{
    public const VERIFY_URLS = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
        'hcaptcha' => 'https://api.hcaptcha.com/siteverify',
    ];

    public const SCRIPTS = [
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
        'recaptcha' => 'https://www.google.com/recaptcha/api.js?render=explicit',
        'hcaptcha' => 'https://js.hcaptcha.com/1/api.js?render=explicit',
    ];

    public function provider(): string
    {
        return strtolower((string) config('security.captcha.provider'));
    }

    public function enabled(): bool
    {
        return isset(self::VERIFY_URLS[$this->provider()]) && (string) config('security.captcha.secret') !== '';
    }

    /** What the website / app needs to show the check (never the secret). */
    public function publicConfig(): array
    {
        $on = $this->enabled();

        return [
            'enabled' => $on,
            'provider' => $on ? $this->provider() : null,
            'site_key' => $on ? (string) config('security.captcha.site_key') : null,
            'script' => $on ? self::SCRIPTS[$this->provider()] : null,
            'pass_minutes' => $this->passMinutes(),
        ];
    }

    public function verifyCaptcha(string $token, string $ip): bool
    {
        if ($token === '' || strlen($token) > 4096) {
            return false;
        }
        try {
            $url = (string) config('security.captcha.verify_url') ?: self::VERIFY_URLS[$this->provider()];
            $res = Http::asForm()->timeout(5)->post($url, [
                'secret' => (string) config('security.captcha.secret'), 'response' => $token, 'remoteip' => $ip,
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

    public function passMinutes(): int
    {
        return max(1, (int) config('security.captcha.pass_minutes', 30));
    }

    public function issuePass(Request $request): array
    {
        $exp = now()->addMinutes($this->passMinutes())->getTimestamp();
        // The pass works only from the visitor's own network (see network()),
        // so one solved check cannot be shared out to a bot farm.
        $body = $this->b64(json_encode(['j' => Str::random(16), 'e' => $exp, 'n' => $this->network((string) $request->ip())]));

        return ['pass' => $body.'.'.$this->sign($body), 'expires_at' => $exp];
    }

    /** The pass's id when it is genuine and unexpired; otherwise null. */
    public function checkPass(?string $pass, Request $request): ?string
    {
        if (! $pass || strlen($pass) > 512 || ! str_contains($pass, '.')) {
            return null;
        }
        [$body, $sig] = explode('.', $pass, 2);
        if (! hash_equals($this->sign($body), $sig)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (! is_array($data) || ! is_int($data['e'] ?? null) || $data['e'] < time()) {
            return null;
        }
        if (! hash_equals((string) ($data['n'] ?? ''), $this->network((string) $request->ip()))) {
            return null;
        }

        return (string) ($data['j'] ?? '') ?: null;
    }

    /**
     * Each pass may be used for a limited number of protected requests (a
     * person searching and booking for half an hour uses far fewer).
     */
    public function spend(string $passId): bool
    {
        $key = 'botpass:'.$passId;
        $max = max(1, (int) config('security.captcha.pass_requests', 120));
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }
        RateLimiter::hit($key, $this->passMinutes() * 60);

        return true;
    }

    /** The visitor's network: IPv4 /16, IPv6 /48 (wide enough for a phone changing towers). */
    protected function network(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $net = implode('.', array_slice(explode('.', $ip), 0, 2));
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $net = implode(':', array_slice(explode(':', inet_ntop(inet_pton($ip))), 0, 3));
        } else {
            $net = $ip;
        }

        return substr(hash_hmac('sha256', 'net|'.$net, (string) config('app.key')), 0, 16);
    }

    protected function sign(string $body): string
    {
        return $this->b64(hash_hmac('sha256', 'bot-pass|'.$body, (string) config('app.key'), true));
    }

    protected function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
