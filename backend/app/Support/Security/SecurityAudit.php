<?php

namespace App\Support\Security;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Checks the live server's configuration for the mistakes that most often
 * lead to break-ins on travel portals. Run `php artisan security:check`
 * after every deploy; the failures also appear as warnings in Admin
 * settings → Security & health. Each result: [level, check, message],
 * level = fail | warn | ok.
 */
class SecurityAudit
{
    /** Passwords that must never protect an admin, partner or agent account. */
    public const WEAK_PASSWORDS = ['password', 'password1', 'password123', '12345678', '123456789', 'admin123', 'admin@123', 'welcome1', 'fyndmytrip', 'qwerty123', 'changeme'];

    /** $withPasswords also tries the weak-password list on admin accounts (slow: command only). */
    public function run(bool $withPasswords = true): array
    {
        $out = [];
        $prod = app()->environment('production');
        $add = function (string $level, string $check, string $message) use (&$out) {
            $out[] = ['level' => $level, 'check' => $check, 'message' => $message];
        };

        $add(config('app.debug') && $prod ? 'fail' : 'ok', 'debug',
            config('app.debug') && $prod ? 'APP_DEBUG is on: error pages show passwords and keys. Set APP_DEBUG=false.' : 'Debug pages are off in production.');
        $add(config('app.key') ? 'ok' : 'fail', 'app_key', config('app.key') ? 'APP_KEY is set.' : 'APP_KEY is missing: run php artisan key:generate once and back it up.');
        $add($prod && ! str_starts_with((string) config('app.url'), 'https://') ? 'fail' : 'ok', 'https',
            'APP_URL '.(str_starts_with((string) config('app.url'), 'https://') ? 'uses https.' : 'must start with https:// on a live server.'));

        $sim = (bool) config('security.allow_simulated_payments');
        $add($sim && $prod ? 'fail' : ($sim ? 'warn' : 'ok'), 'simulated_payments', $sim
            ? 'Simulated payments are ON: bookings without gateway keys are confirmed with no money taken. Only for the demo site (PAYMENTS_ALLOW_SIMULATED=false on live).'
            : 'Simulated payments are off.');
        $topup = $sim && (bool) config('security.allow_free_wallet_topup');
        $add($topup && $prod ? 'fail' : ($topup ? 'warn' : 'ok'), 'free_topup', $topup
            ? 'Instant wallet top-up is ON: anyone can add wallet money without paying. Set WALLET_ALLOW_FREE_TOPUP=false.'
            : 'Wallets are only funded through payments or approved offline requests.');

        $origins = (array) config('cors.allowed_origins');
        $add(in_array('*', $origins, true) ? 'fail' : 'ok', 'cors', in_array('*', $origins, true)
            ? 'CORS_ALLOWED_ORIGINS is "*": any website can call the API with a visitor\'s login. List your own domains instead.'
            : 'CORS only allows listed and white-label domains.');

        $add($prod && ! config('session.secure') ? 'warn' : 'ok', 'cookies', $prod && ! config('session.secure')
            ? 'Set SESSION_SECURE_COOKIE=true so login cookies are only sent over https.' : 'Session cookies are secure.');

        $add(class_exists(\Spatie\LaravelIgnition\IgnitionServiceProvider::class) && $prod ? 'fail' : 'ok', 'dev_packages',
            class_exists(\Spatie\LaravelIgnition\IgnitionServiceProvider::class) && $prod
                ? 'Developer packages are installed on the live server. Deploy with composer install --no-dev.'
                : 'No developer packages on the live server.');

        $add(config('security.captcha.secret') ? 'ok' : 'warn', 'captcha', config('security.captcha.secret')
            ? 'Bot check is configured.' : 'No bot check (CAPTCHA_PROVIDER / CAPTCHA_SECRET) on sign-up, guest checkout and enquiry forms.');

        $add(config('security.rate_limits.enabled') ? 'ok' : 'fail', 'rate_limits', config('security.rate_limits.enabled')
            ? 'Request limits are on.' : 'RATE_LIMITS_ENABLED=false: nothing stops password guessing or search scraping.');

        try {
            $security = app(SettingsService::class)->get('security');
            $need2fa = (array) ($security['require_2fa_roles'] ?? []);
            $missing = array_diff([User::ROLE_SUPER_ADMIN, User::ROLE_STAFF], $need2fa);
            $add($missing ? 'warn' : 'ok', 'two_factor', $missing
                ? 'Two-factor login is not required for: '.implode(', ', $missing).'. Turn it on in Admin settings → Security & health.'
                : 'Two-factor login is required for admins and staff.');
        } catch (Throwable) {
        }

        if ($withPasswords) {
            try {
            $weak = User::query()->whereNotNull('password_hash')
                ->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN])
                ->where('status', User::STATUS_ACTIVE)->limit(200)->get(['id', 'email', 'role', 'password_hash'])
                ->filter(function (User $u) {
                    foreach (self::WEAK_PASSWORDS as $p) {
                        if (Hash::check($p, $u->password_hash)) {
                            return true;
                        }
                    }

                    return false;
                });
            $add($weak->isNotEmpty() ? 'fail' : 'ok', 'weak_passwords', $weak->isNotEmpty()
                ? $weak->count().' admin account(s) use a well-known password (e.g. "password"): '.$weak->pluck('email')->take(10)->implode(', ').'. Change them now.'
                : 'No admin account uses a well-known password.');
            } catch (Throwable) {
            }
        }

        try {
            $noSecret = PaymentGatewayConfig::withoutGlobalScopes()->where('is_active', true)->get()
                ->filter(fn ($c) => empty($c->credentials_encrypted['webhook_secret'] ?? null))->pluck('gateway')->unique();
            $add($noSecret->isNotEmpty() ? 'warn' : 'ok', 'webhook_secrets', $noSecret->isNotEmpty()
                ? 'Payment gateway(s) without a webhook secret: '.$noSecret->implode(', ').'. Add it so payment notifications can be verified.'
                : 'Every active payment gateway has a webhook secret.');
        } catch (Throwable) {
        }

        try {
            // Only gateways with a working checkout are judged on their keys;
            // PayU / Cashfree / CCAvenue cannot take payments yet (LaunchReadiness says so).
            $test = PaymentGatewayConfig::withoutGlobalScopes()->where('is_active', true)
                ->whereIn('gateway', \App\Domains\Payments\Services\GatewayClient::SUPPORTED)->get()
                ->filter(fn ($c) => ! app(\App\Domains\Payments\Services\GatewayClient::class)->isLive($c));
            $add($test->isNotEmpty() && $prod ? 'fail' : ($test->isNotEmpty() ? 'warn' : 'ok'), 'test_gateway_keys', $test->isNotEmpty()
                ? 'Payment gateway(s) with TEST keys: '.$test->pluck('gateway')->unique()->implode(', ').'. Test cards cannot confirm bookings on the live server; enter the live keys (rzp_live_..., sk_live_...).'
                : 'Every active payment gateway uses live keys.');
        } catch (Throwable) {
        }

        try {
            // Demo suppliers switched on at the live site would "ticket" with fake PNRs.
            $mocks = \App\Domains\Suppliers\Models\TenantSupplierConfig::withoutGlobalScopes()->where('is_active', true)
                ->whereHas('supplier', fn ($q) => $q->where('code', 'like', 'MOCK%'))->with('supplier')->get()->pluck('supplier.code')->unique();
            $add($mocks->isNotEmpty() && $prod && ! config('security.allow_simulated_payments') ? 'fail' : 'ok', 'demo_suppliers', $mocks->isNotEmpty() && $prod && ! config('security.allow_simulated_payments')
                ? 'Demo suppliers are switched on: '.$mocks->implode(', ').'. Switch them off in Supplier connections on the live site.'
                : 'No demo supplier is switched on at the live site.');
        } catch (Throwable) {
        }

        try {
            // A partner custom domain that is one of FyndMyTrip's own addresses (saved before the check existed).
            $bad = PartnerDomain::offendingTenants();
            $add($bad ? 'fail' : 'ok', 'partner_domains', $bad
                ? 'These accounts claim a FyndMyTrip address as their own domain (ignored for visitors, but clear it): '.collect($bad)->map(fn ($t) => '#'.$t['id'].' '.$t['name'].' ('.$t['custom_domain'].')')->implode(', ').'.'
                : 'No partner claims a FyndMyTrip address as its own domain.');
        } catch (Throwable) {
        }

        try {
            // Supplier API addresses typed by partners must be on that supplier's own servers.
            $badSup = \App\Domains\Suppliers\Models\TenantSupplierConfig::withoutGlobalScopes()->with('supplier')->get()
                ->filter(fn ($c) => ! empty($c->credentials_encrypted['base_url'] ?? null)
                    && SupplierEndpoint::problem((string) $c->credentials_encrypted['base_url'], (string) optional($c->supplier)->code) !== null)
                ->map(fn ($c) => '#'.$c->tenant_id.' '.optional($c->supplier)->code);
            $add($badSup->isNotEmpty() ? 'fail' : 'ok', 'supplier_endpoints', $badSup->isNotEmpty()
                ? 'Supplier connections with an API address outside the supplier\'s own servers (calls are refused): '.$badSup->implode(', ').'.'
                : 'Every supplier API address points at that supplier.');
        } catch (Throwable) {
        }

        $add(config('security.uploads.virus_scanner') ? 'ok' : 'warn', 'virus_scan', config('security.uploads.virus_scanner')
            ? 'Uploads are virus-scanned ('.basename((string) config('security.uploads.virus_scanner')).').'
            : 'Uploads are checked by content and pictures are redrawn, but not virus-scanned. If the host has ClamAV, set UPLOADS_VIRUS_SCANNER.');

        $store = (string) config('cache.default');
        $add(in_array($store, ['array', 'null'], true) && $prod ? 'fail' : 'ok', 'cache_locks', in_array($store, ['array', 'null'], true) && $prod
            ? 'CACHE_STORE='.$store.' cannot hold the one-payment-at-a-time booking locks. Use file, database or redis.'
            : 'Booking payment locks are shared across requests ('.$store.' cache).');

        return $out;
    }

    /** Failures and warnings only, as plain sentences. */
    public function problems(): array
    {
        return collect($this->run(false))->whereIn('level', ['fail', 'warn'])->pluck('message')->values()->all();
    }
}
