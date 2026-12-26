<?php

namespace Tests\Feature;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Auth\Services\TwoFactorService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Cms\Models\CmsPage;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Middleware\AllowTenantOrigins;
use App\Models\User;
use App\Support\Security\HtmlSanitizer;
use App\Support\Security\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Security hardening (docs/security/SECURITY_REVIEW.md). Each test pins
 * one protection so it cannot silently disappear in a later change.
 */
class SecurityHardeningTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
    }

    protected function asBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    protected function mockFlights(): void
    {
        $supplier = Supplier::create([
            'code' => 'MOCKAIR', 'name' => 'Mock Flight Supplier', 'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::class,
        ]);
        TenantSupplierConfig::create([
            'tenant_id' => $this->master->id, 'supplier_id' => $supplier->id,
            'credentials_encrypted' => ['api_key' => 'test'], 'is_active' => true, 'priority_order' => 1,
        ]);
    }

    /** A guest flight booking awaiting card/UPI payment: [booking id, guest token]. */
    protected function heldGuestFlight(string $email = 'g@example.test'): array
    {
        $this->mockFlights();
        $date = now()->addDays(12)->toDateString();
        $offer = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $date])
            ->assertOk()->json('data.legs.0.offers.0');
        $hold = $this->postJson('/api/flights/guest-bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $date, 'guest_name' => 'Guest', 'guest_email' => $email, 'contact_email' => $email,
            'passengers' => [['first_name' => 'Guest', 'last_name' => 'Traveller', 'gender' => 'female']],
        ])->assertCreated();
        $id = $hold->json('data.id');
        $token = $hold->json('token');
        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/confirm", ['wallet_amount' => 0])
            ->assertOk()->assertJsonPath('requires_payment', true);

        return [$id, $token];
    }

    // ---- Payments -------------------------------------------------------

    public function test_simulated_payment_is_refused_when_not_allowed(): void
    {
        [$id, $token] = $this->heldGuestFlight();
        config(['security.allow_simulated_payments' => false]);

        $this->asBearer($token)->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertStatus(402);
        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi'])->assertStatus(402);

        $this->assertSame(Booking::STATUS_HELD, Booking::withoutTenantScope()->find($id)->status);
        $this->assertSame(0, PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->where('status', PaymentTransaction::STATUS_SUCCESS)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'simulated_pay_block')->exists());
    }

    public function test_simulated_payments_default_off_in_production(): void
    {
        $this->assertFalse((bool) (function () {
            $_ENV['APP_ENV'] = 'production';
            unset($_ENV['PAYMENTS_ALLOW_SIMULATED']);
            putenv('APP_ENV=production');
            putenv('PAYMENTS_ALLOW_SIMULATED');
            try {
                return (require base_path('config/security.php'))['allow_simulated_payments'];
            } finally {
                $_ENV['APP_ENV'] = 'testing';
                putenv('APP_ENV=testing');
            }
        })());
    }

    public function test_free_wallet_topup_is_refused_when_simulated_payments_are_off(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        config(['security.allow_simulated_payments' => false]);

        $this->actingAs($customer, 'sanctum')->postJson('/api/wallet/topup', ['amount' => 50000])->assertStatus(422);
        $this->assertSame('0.00', number_format((float) $this->walletFor($customer)->fresh()->balance, 2, '.', ''));
    }

    public function test_demo_server_takes_test_bookings_but_refuses_free_wallet_topup(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        config(['security.allow_simulated_payments' => true, 'security.allow_free_wallet_topup' => false]);

        $this->actingAs($customer, 'sanctum')->postJson('/api/wallet/topup', ['amount' => 50000])->assertStatus(422);
        $this->assertSame('0.00', number_format((float) $this->walletFor($customer)->fresh()->balance, 2, '.', ''));
    }

    public function test_wallet_says_whether_instant_topup_is_on(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->walletFor($customer);

        config(['security.allow_simulated_payments' => true, 'security.allow_free_wallet_topup' => false]);
        $this->actingAs($customer, 'sanctum')->getJson('/api/wallet')->assertOk()->assertJsonPath('data.instant_topup', false);

        config(['security.allow_free_wallet_topup' => true]);
        $this->actingAs($customer, 'sanctum')->getJson('/api/wallet')->assertOk()->assertJsonPath('data.instant_topup', true);
    }

    public function test_a_booking_is_paid_only_once(): void
    {
        [$id, $token] = $this->heldGuestFlight();
        config(['security.allow_simulated_payments' => true]);

        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi'])->assertOk();
        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi'])->assertStatus(409);
        $this->assertSame(1, PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->where('status', PaymentTransaction::STATUS_SUCCESS)->count());
    }

    public function test_concurrent_payment_for_the_same_booking_is_refused(): void
    {
        [$id, $token] = $this->heldGuestFlight();
        config(['security.allow_simulated_payments' => true, 'security.booking_lock_wait_seconds' => 0]);

        $lock = Cache::lock('booking-payment:'.$id, 30);
        $this->assertTrue($lock->get());
        try {
            $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi'])->assertStatus(409);
        } finally {
            $lock->release();
        }
        $this->assertSame(Booking::STATUS_HELD, Booking::withoutTenantScope()->find($id)->status);
    }

    public function test_payment_webhook_with_bad_signature_is_rejected_and_logged(): void
    {
        \App\Domains\Payments\Models\PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay',
            'credentials_encrypted' => ['key_id' => 'rzp_test_abc', 'key_secret' => 'secret', 'webhook_secret' => 'whsec'], 'is_active' => true, 'priority' => 1]);
        PaymentTransaction::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'gateway' => 'razorpay', 'gateway_order_id' => 'order_X',
            'gateway_txn_id' => 'T1', 'amount' => '100.00', 'currency' => 'INR', 'status' => PaymentTransaction::STATUS_INITIATED]);

        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_1', 'order_id' => 'order_X']]]]);
        $this->call('POST', '/api/payments/webhooks/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => 'forged'], $body)
            ->assertStatus(400);
        $this->assertTrue(AuditLog::query()->where('action', 'webhook_bad_sig')->exists());
    }

    // ---- Sign-in, reset, two-factor -------------------------------------

    public function test_account_locks_after_guesses_from_many_ip_addresses(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'victim@example.test']);
        $max = (int) app(\App\Domains\Settings\Services\SettingsService::class)->get('security')['login_max_attempts'];
        $accountMax = $max * (int) config('security.account_lock_multiplier');

        for ($i = 0; $i < $accountMax; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.'.intdiv($i, 250).'.'.($i % 250 + 1)])
                ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-'.$i])->assertStatus(422);
        }
        // Right password, brand-new IP: still locked.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
        $this->assertTrue(AuditLog::query()->where('action', 'login_locked')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'login_failed')->where('user_id', $user->id)->exists());
    }

    public function test_login_is_rate_limited_per_ip_across_emails(): void
    {
        config(['security.rate_limits.login_per_minute' => 5]);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => "nobody{$i}@example.test", 'password' => 'x'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['email' => 'nobody9@example.test', 'password' => 'x'])->assertStatus(429);
    }

    public function test_successful_login_is_audited(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $log = AuditLog::query()->where('action', 'login_ok')->firstOrFail();
        $this->assertSame($user->id, $log->user_id);
        $this->assertStringNotContainsString('password', json_encode($log->changes));
    }

    public function test_password_reset_code_expires(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'reset@example.test']);
        DB::table('password_reset_tokens')->insert(['tenant_id' => $this->master->id, 'email' => $user->email,
            'token' => Hash::make('ABCD1234'), 'created_at' => now()->subMinutes((int) config('security.password_reset_minutes') + 5)]);

        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => 'ABCD1234',
            'password' => 'NewPassw0rd!', 'password_confirmation' => 'NewPassw0rd!'])->assertStatus(422);
        $this->assertTrue(Hash::check('password', $user->fresh()->password_hash));
    }

    public function test_password_reset_code_is_thrown_away_after_wrong_guesses(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'reset2@example.test']);
        DB::table('password_reset_tokens')->insert(['tenant_id' => $this->master->id, 'email' => $user->email,
            'token' => Hash::make('RIGHT123'), 'created_at' => now()]);
        $body = fn ($code) => ['email' => $user->email, 'token' => $code, 'password' => 'NewPassw0rd!', 'password_confirmation' => 'NewPassw0rd!'];

        for ($i = 0; $i < (int) config('security.password_reset_max_attempts'); $i++) {
            $this->postJson('/api/auth/reset-password', $body('WRONG00'.$i))->assertStatus(422);
        }
        // The real code no longer works either.
        $this->postJson('/api/auth/reset-password', $body('RIGHT123'))->assertStatus(422);
        $this->assertTrue(Hash::check('password', $user->fresh()->password_hash));
    }

    public function test_two_factor_code_cannot_be_replayed(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $tf = app(TwoFactorService::class);
        $secret = 'JBSWY3DPEHPK3PXP';
        $user->forceFill(['two_factor_secret' => \Illuminate\Support\Facades\Crypt::encryptString($secret), 'two_factor_confirmed_at' => now()])->save();
        $code = $tf->code($secret);

        $this->assertTrue($tf->attempt($user->fresh(), $code));
        $this->assertFalse($tf->attempt($user->fresh(), $code));
    }

    // ---- Browser protections --------------------------------------------

    public function test_security_headers_are_sent(): void
    {
        $this->getJson('/api/currency-rates')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_cors_allows_white_label_domains_but_not_others(): void
    {
        config(['cors.allowed_origins' => ['https://demo.fyndmytrip.com'], 'tenancy.default_hosting_suffix' => '.fyndmytrip.com']);
        $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['custom_domain' => 'travels.partner-example.com']);
        Cache::forget('security:tenant-domains');

        $ok = $this->withHeaders(['Origin' => 'https://travels.partner-example.com'])->getJson('/api/currency-rates');
        $ok->assertHeader('Access-Control-Allow-Origin', 'https://travels.partner-example.com');

        $this->assertTrue(AllowTenantOrigins::isTenantOrigin('https://acme.fyndmytrip.com'));
        $this->assertFalse(AllowTenantOrigins::isTenantOrigin('https://evil.example.com'));
        $this->assertFalse(AllowTenantOrigins::isTenantOrigin('https://a.b.fyndmytrip.com.evil.com'));

        $bad = $this->withHeaders(['Origin' => 'https://evil.example.com'])->getJson('/api/currency-rates');
        $this->assertNull($bad->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_storefront_host_header_must_match_the_browser_origin(): void
    {
        $r = \Illuminate\Http\Request::create('/api/x', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example.com', 'HTTP_X_STOREFRONT_HOST' => 'travels.partner-example.com']);
        $this->assertSame('evil.example.com', \App\Http\Middleware\ResolveTenant::storefrontHost($r));

        $r = \Illuminate\Http\Request::create('/api/x', 'GET', [], [], [], ['HTTP_ORIGIN' => 'https://travels.partner-example.com', 'HTTP_X_STOREFRONT_HOST' => 'travels.partner-example.com']);
        $this->assertSame('travels.partner-example.com', \App\Http\Middleware\ResolveTenant::storefrontHost($r));

        // Mobile apps / servers send no Origin.
        $r = \Illuminate\Http\Request::create('/api/x', 'GET', [], [], [], ['HTTP_X_STOREFRONT_HOST' => 'travels.partner-example.com']);
        $this->assertSame('travels.partner-example.com', \App\Http\Middleware\ResolveTenant::storefrontHost($r));
    }

    public function test_cms_html_is_cleaned_with_an_allow_list(): void
    {
        $payloads = ['<p onclick="x()">Hi</p>', '<svg/onload=alert(1)>', '<img src=x onerror=alert(2)>',
            '<a href="jav&#x61;script:alert(3)">a</a>', '<a href=" javascript:alert(4)">b</a>', '<script>alert(5)</script>',
            '<iframe src="https://evil"></iframe>', '<form action="https://evil"><input></form>', '<math><mi xlink:href="javascript:alert(6)">m</mi></math>',
            '<style>body{}</style>', '<img src="data:image/svg+xml;base64,AAA">', '<a href="vbscript:x">v</a>', '<div style="background:url(javascript:x)">s</div>',
            '<meta http-equiv="refresh" content="0;url=https://evil">', '<base href="https://evil/">', '<object data="x"></object>', '<!-- <script>x</script> -->'];
        foreach ($payloads as $dirty) {
            $clean = HtmlSanitizer::clean($dirty);
            foreach (['onclick', 'onload', 'onerror', 'javascript', 'vbscript', '<script', '<svg', '<iframe', '<form', '<input', '<math', '<style', 'style=', 'data:image', '<meta', '<base', '<object'] as $bad) {
                $this->assertStringNotContainsStringIgnoringCase($bad, $clean, "'{$bad}' survived in {$dirty}");
            }
        }
        $clean = HtmlSanitizer::clean('<p onclick="x()">Hi <b>there</b></p><a href="https://ok.example" target="_blank">ok</a><a href="/terms">t</a><a href="mailto:help@example.test">m</a>');
        $this->assertStringContainsString('<b>there</b>', $clean);
        $this->assertStringContainsString('href="https://ok.example"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringContainsString('href="/terms"', $clean);
        $this->assertStringContainsString('href="mailto:help@example.test"', $clean);
    }

    public function test_cms_pages_saved_earlier_are_cleaned_when_shown(): void
    {
        CmsPage::query()->create(['tenant_id' => null, 'slug' => 'terms', 'title' => 'Terms', 'is_published' => true,
            'body' => '<p>Terms</p><svg/onload=alert(1)>']);
        $body = $this->getJson('/api/pages/terms')->assertOk()->json('data.body');
        $this->assertStringNotContainsString('onload', $body);
        $this->assertStringContainsString('<p>Terms</p>', $body);
    }

    // ---- Abuse limits ---------------------------------------------------

    public function test_route_limits_keep_their_own_count(): void
    {
        // Browsing (SEO calls on every page) must not use up the 5-a-minute
        // agent sign-up allowance: each route counts its own requests.
        for ($i = 0; $i < 8; $i++) {
            $this->getJson('/api/seo/sitemap')->assertOk();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/agent-signup', [])->assertStatus(422);
        }
        $this->postJson('/api/agent-signup', [])->assertStatus(429);
    }

    public function test_public_searches_are_rate_limited(): void
    {
        config(['security.rate_limits.search_per_minute' => 3]);
        $this->mockFlights();
        $body = ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => now()->addDays(10)->toDateString()];
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/flights/search', $body)->assertOk();
        }
        $this->postJson('/api/flights/search', $body)->assertStatus(429);
    }

    public function test_guest_bookings_and_newsletter_are_rate_limited(): void
    {
        config(['security.rate_limits.public_write_per_minute' => 2]);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/newsletter/subscribe', ['email' => "n{$i}@example.test"])->assertSuccessful();
        }
        $this->postJson('/api/newsletter/subscribe', ['email' => 'n9@example.test'])->assertStatus(429);
        $this->postJson('/api/flights/guest-bookings', [])->assertStatus(429);
    }

    public function test_captcha_is_enforced_once_configured(): void
    {
        config(['security.captcha.provider' => 'turnstile', 'security.captcha.secret' => 'sekret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::sequence()
            ->push(['success' => false])
            ->push(['success' => true])]);

        $this->postJson('/api/newsletter/subscribe', ['email' => 'bot@example.test'])->assertStatus(422)->assertJsonValidationErrors('captcha_token');
        $this->postJson('/api/newsletter/subscribe', ['email' => 'bot@example.test', 'captcha_token' => 'bad'])->assertStatus(422);
        $this->postJson('/api/newsletter/subscribe', ['email' => 'human@example.test', 'captcha_token' => 'good'])->assertSuccessful();
        Http::assertSent(fn ($r) => $r['secret'] === 'sekret' && $r['response'] === 'good');
    }

    // ---- Server-side request forgery ------------------------------------

    public function test_url_guard_blocks_internal_addresses(): void
    {
        config(['security.ssrf.allow_private' => false]);
        foreach (['http://127.0.0.1/x', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/', 'http://192.168.1.1/',
            'http://[::1]/', 'http://localhost/', 'http://100.64.0.1/', 'file:///etc/passwd', 'gopher://1.2.3.4/', 'http://user:pw@8.8.8.8/',
            'http://8.8.8.8:6379/', 'http://[::ffff:127.0.0.1]/'] as $url) {
            $this->assertFalse(UrlGuard::isPublic($url), "{$url} should be blocked");
        }
        $this->assertTrue(UrlGuard::isPublic('https://8.8.8.8/hook'));
    }

    public function test_webhook_delivery_rechecks_the_address(): void
    {
        config(['security.ssrf.allow_private' => false]);
        Http::fake();
        $endpoint = \App\Domains\Webhooks\Models\WebhookEndpoint::query()->create(['tenant_id' => $this->master->id,
            'url' => 'http://169.254.169.254/latest/meta-data/', 'events' => ['booking.confirmed'], 'secret' => 's', 'is_active' => true]);
        $delivery = \App\Domains\Webhooks\Models\WebhookDelivery::query()->create(['webhook_endpoint_id' => $endpoint->id,
            'tenant_id' => $this->master->id, 'event' => 'booking.confirmed', 'payload' => ['x' => 1], 'status' => 'pending', 'attempts' => 0]);

        $this->assertFalse(app(\App\Domains\Webhooks\Services\WebhookDispatcher::class)->deliver($delivery));
        Http::assertNothingSent();
        $this->assertStringContainsString('Blocked', (string) $delivery->fresh()->error);
    }

    // ---- Access control -------------------------------------------------

    public function test_permission_denials_are_audited(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->actingAs($customer, 'sanctum')->getJson('/api/admin/settings')->assertForbidden();
        $this->assertTrue(AuditLog::query()->where('action', 'forbidden')->where('user_id', $customer->id)->exists());
    }

    public function test_every_signed_in_route_is_guarded(): void
    {
        // Each route in the signed-in area must use auth:sanctum, the partner
        // API guard, or be on the short public list below. A new route that
        // forgets its guard fails here.
        $public = ['api/health', 'api/up', 'up', 'api/payments/webhooks/{gateway}', 'api/whatsapp/webhook', 'api/partner/v1/token', 'api/sanctum/csrf-cookie', 'sanctum/csrf-cookie', 'storage/{path}',
            'api/partner/v1/openapi.json', 'api/partner/v1/docs', 'api/bot-check', 'api/bot-check/widget',
            // Public read-only SEO data for the website (throttled; guest prices only).
            'api/seo/page', 'api/seo/sitemap',
            // QR on staff ID cards: says valid / expired / revoked with name and
            // company only, never email (throttled 30/min, 40-char random token).
            'api/staff-cards/verify/{token}',
            // Hosted payment pages (PayU, Cashfree, CCAvenue): the start link is signed for one payment;
            // the return only records a reply the gateway's hash, key or API confirms (throttled).
            'api/payments/hosted/{transaction}/start', 'api/payments/hosted/{gateway}/return',
            // Browsers' Content-Security-Policy reports (security log only, throttled 60/min).
            'api/security/csp-report',
            // The WhatsApp inbox page for the CRM's own frame: the same static page as /wa/,
            // holding no data; it signs in with the CRM's token (throttled, framable by CRM sites only).
            'api/whatsapp/embed',
            // Sends the old WhatsApp address to the CRM's WhatsApp page (a redirect only).
            'api/whatsapp/open',
            // Paying a held booking from a WhatsApp chat: the link is signed for one booking for 24 hours
            // and only opens the gateway's page; the page after paying shows no booking data (both throttled).
            'api/whatsapp/pay/{booking}', 'api/whatsapp/paid'];
        $unguarded = [];
        foreach (app('router')->getRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            $isPublicGroup = in_array('tenant', $mw, true) && ! in_array('auth:sanctum', $mw, true);
            // _ignition/* only exists with dev packages installed (never deploy
            // with them: composer install --no-dev).
            if (in_array('auth:sanctum', $mw, true) || in_array($route->uri(), $public, true) || $isPublicGroup || str_starts_with($route->uri(), '_ignition/')) {
                continue;
            }
            $unguarded[] = implode('|', $route->methods()).' '.$route->uri();
        }
        $this->assertSame([], $unguarded, 'Routes with no guard: '.implode(', ', $unguarded));
    }

    public function test_public_write_routes_are_throttled(): void
    {
        $missing = [];
        foreach (app('router')->getRoutes() as $route) {
            $mw = $route->gatherMiddleware();
            if (in_array('auth:sanctum', $mw, true) || ! array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) || str_starts_with($route->uri(), '_ignition/')) {
                continue;
            }
            if (! collect($mw)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:') && $m !== 'throttle:api')
                && ! in_array($route->uri(), ['api/payments/webhooks/{gateway}', 'api/partner/v1/token'], true)) {
                $missing[] = $route->uri();
            }
        }
        $this->assertSame([], $missing, 'Public write routes without their own limit: '.implode(', ', $missing));
    }

    // ---- Server configuration check ------------------------------------

    public function test_security_check_flags_admins_with_well_known_passwords(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'weak-admin@example.test']); // password "password"
        $this->artisan('security:check')->expectsOutputToContain('weak-admin@example.test')->assertExitCode(1);
    }

    public function test_security_check_passes_a_hardened_server(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['password_hash' => Hash::make('a-Long-unique-Passphrase-42')]);
        config(['security.allow_simulated_payments' => false, 'app.debug' => false]);
        $this->artisan('security:check')->assertExitCode(0);
    }
}
