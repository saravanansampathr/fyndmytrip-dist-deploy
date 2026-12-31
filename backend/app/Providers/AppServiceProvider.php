<?php

namespace App\Providers;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Caches each account's inventory switches for one request.
        $this->app->scoped(\App\Domains\Tenancy\Services\InventoryAccessService::class);

        // MySQL: wait and try again when the shared database server is full
        // (see App\Database\RetryingMySqlConnector, 30 Dec 2026).
        $this->app->bind('db.connector.mysql', fn () => new \App\Database\RetryingMySqlConnector);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Behind AWS ALB/CloudFront in every deployed environment (see the
        // Security, Compliance & DevOps Plan) — force HTTPS URL generation
        // so Sanctum cookies and generated links are never emitted as http://.
        if ($this->app->environment('production', 'staging')) {
            URL::forceScheme('https');
        }

        // Wallet::owner() is the app's only polymorphic relation, and
        // wallets.owner_type stores Wallet::OWNER_TENANT/OWNER_USER's plain
        // 'tenant'/'user' strings — not a fully-qualified class name.
        // Without this map, Eloquent tries to instantiate a class literally
        // named "tenant" or "user" and fatals; nothing exercised
        // $wallet->owner until this batch's credit/offline-payment
        // notifications and Credit admin screen started reading it, which
        // is what surfaced that this was always missing.
        Relation::enforceMorphMap([
            Wallet::OWNER_TENANT => Tenant::class,
            Wallet::OWNER_USER => User::class,
        ]);

        // Who changed which business setting (Admin settings → Change history).
        foreach (array_keys(\App\Domains\Audit\Services\AuditTrail::WATCHED) as $class) {
            foreach (['created', 'updated', 'deleted'] as $event) {
                $class::$event(fn ($model) => app(\App\Domains\Audit\Services\AuditTrail::class)->record($model, $event));
            }
        }

        // Every change to a booking's money, old and new (Admin > Audit log, "Booking money").
        \App\Domains\Booking\Models\Booking::updated(fn ($b) => app(\App\Domains\Audit\Services\BookingMoneyTrail::class)->recordUpdated($b));

        $this->configureRateLimits();

        // White-label domains allowed by CORS are cached; refresh on change.
        Tenant::saved(fn () => \Illuminate\Support\Facades\Cache::forget('security:tenant-domains'));
        Tenant::deleted(fn () => \Illuminate\Support\Facades\Cache::forget('security:tenant-domains'));

        // Server settings that admins now change in Admin settings → Platform
        // (they used to be .env values) override the config defaults.
        app(\App\Domains\Settings\Services\SettingsService::class)->applyPlatformConfig();
    }

    /**
     * Named request limits (see config/security.php). Keyed by signed-in
     * user where there is one, otherwise by IP address.
     */
    protected function configureRateLimits(): void
    {
        $limit = function (string $name, string $key, string $message, ?callable $skip = null) {
            \Illuminate\Support\Facades\RateLimiter::for($name, function (\Illuminate\Http\Request $r) use ($name, $key, $message, $skip) {
                // Read at request time so .env / tests can change the limits.
                $cfg = config('security.rate_limits');
                if (! ($cfg['enabled'] ?? true) || ($skip && $skip($r))) {
                    return \Illuminate\Cache\RateLimiting\Limit::none();
                }
                $who = $key === 'ip' || ! $r->user()?->id ? 'ip:'.$r->ip() : 'u:'.$r->user()->id;

                return \Illuminate\Cache\RateLimiting\Limit::perMinute(max(1, (int) $cfg[$name === 'public-write' ? 'public_write_per_minute' : $name.'_per_minute']))
                    ->by($name.'|'.$who)
                    ->response(fn (\Illuminate\Http\Request $r, array $headers) => response()->json(['message' => $message], 429, $headers));
            });
        };

        // Partner API keys have their own per-key limit (AuthenticatePartnerApi);
        // payment gateways' webhooks must never be refused.
        $limit('api', 'user', 'Too many requests. Please slow down and try again in a minute.',
            fn ($r) => $r->is('api/partner/v1/*') || $r->is('api/payments/webhooks/*'));
        $limit('login', 'ip', 'Too many sign-in attempts from your network. Please wait a minute.');
        $limit('search', 'user', 'Too many searches. Please wait a minute and search again.');
        $limit('public-write', 'user', 'Too many requests. Please wait a minute and try again.');
        $limit('payment', 'user', 'Too many payment attempts. Please wait a minute.');
    }
}
