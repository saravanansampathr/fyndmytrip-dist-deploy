<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * No bot searches, sign-ins, sign-ups, leads or bookings: once the bot
 * check is configured every public entry point needs a human pass (or a
 * fresh check token), see BotGuard / VerifyCaptcha.
 */
class BotProtectionTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected const UA = ['User-Agent' => 'Mozilla/5.0 test browser'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
    }

    protected function switchOn(): void
    {
        config(['security.captcha.provider' => 'turnstile', 'security.captcha.secret' => 'sekret', 'security.captcha.site_key' => '0xSITEKEY']);
        Http::fake(['challenges.cloudflare.com/*' => fn ($r) => Http::response(['success' => $r['response'] === 'good'])]);
    }

    protected function pass(array $headers = self::UA): string
    {
        return $this->withHeaders($headers)->postJson('/api/bot-check', ['captcha_token' => 'good'])->assertOk()->json('pass');
    }

    protected function search(array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(self::UA + $headers)->postJson('/api/bus/search', ['from' => 'Chennai', 'to' => 'Bengaluru', 'date' => now()->addDays(5)->toDateString()]);
    }

    public function test_nothing_changes_until_the_check_is_configured(): void
    {
        $this->getJson('/api/bot-check')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('site_key', null);
        $this->search()->assertJsonMissingPath('bot_check');
        $this->postJson('/api/bot-check', [])->assertOk()->assertJsonPath('enabled', false);
    }

    public function test_searches_need_a_human_pass_and_a_solved_check_gives_one(): void
    {
        $this->switchOn();
        $this->getJson('/api/bot-check')->assertOk()->assertJsonPath('enabled', true)
            ->assertJsonPath('provider', 'turnstile')->assertJsonPath('site_key', '0xSITEKEY')->assertJsonMissingPath('secret');

        $this->search()->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->postJson('/api/bot-check', ['captcha_token' => 'bot'])->assertStatus(422)->assertJsonPath('bot_check', true);

        $pass = $this->pass();
        $this->search(['X-Human-Pass' => $pass])->assertJsonMissingPath('bot_check');
        Http::assertSent(fn ($r) => $r['secret'] === 'sekret' && $r['response'] === 'good');
    }

    public function test_a_pass_cannot_be_forged_or_reused_forever(): void
    {
        $this->switchOn();
        $pass = $this->pass();
        [$body, $sig] = explode('.', $pass);

        $this->search(['X-Human-Pass' => $body.'.'.strrev($sig)])->assertStatus(422);
        $this->search(['X-Human-Pass' => 'eyJqIjoiYSIsImUiOjk5OTk5OTk5OTksInUiOiIifQ.'.$sig])->assertStatus(422);

        $this->travel(31)->minutes();
        $this->search(['X-Human-Pass' => $pass])->assertStatus(422);
    }

    public function test_one_solved_check_only_covers_a_limited_number_of_requests(): void
    {
        $this->switchOn();
        config(['security.captcha.pass_requests' => 3]);
        $pass = $this->pass();
        for ($i = 0; $i < 3; $i++) {
            $this->search(['X-Human-Pass' => $pass])->assertJsonMissingPath('bot_check');
        }
        $this->search(['X-Human-Pass' => $pass])->assertStatus(422)->assertJsonPath('bot_check', true);
    }

    public function test_sign_in_sign_up_reset_and_leads_are_checked(): void
    {
        $this->switchOn();
        User::query()->create(['tenant_id' => $this->master->id, 'name' => 'C', 'email' => 'c@example.test', 'password_hash' => Hash::make('password'), 'role' => User::ROLE_CUSTOMER, 'status' => User::STATUS_ACTIVE]);

        $this->withHeaders(self::UA)->postJson('/api/auth/login', ['email' => 'c@example.test', 'password' => 'password'])->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->withHeaders(self::UA)->postJson('/api/auth/register', ['name' => 'Bot', 'email' => 'b@example.test', 'password' => 'Password123!'])->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->withHeaders(self::UA)->postJson('/api/auth/reset-password', ['email' => 'c@example.test', 'token' => 'x', 'password' => 'Password123!'])->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->withHeaders(self::UA)->postJson('/api/auth/otp/request', ['login' => 'c@example.test'])->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->withHeaders(self::UA)->postJson('/api/auth/otp/verify', ['login' => 'c@example.test', 'code' => '123456'])->assertStatus(422)->assertJsonPath('bot_check', true);
        $this->withHeaders(self::UA)->postJson('/api/newsletter/subscribe', ['email' => 'b@example.test'])->assertStatus(422)->assertJsonPath('bot_check', true);

        $pass = $this->pass();
        $this->withHeaders(self::UA + ['X-Human-Pass' => $pass])->postJson('/api/auth/login', ['email' => 'c@example.test', 'password' => 'password'])->assertOk();
    }

    public function test_signed_in_accounts_are_not_challenged_but_guest_sessions_are(): void
    {
        $this->switchOn();
        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $token = $agent->createToken('t')->plainTextToken;
        $this->search(['Authorization' => 'Bearer '.$token])->assertJsonMissingPath('bot_check');

        $guest = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['is_guest' => true]);
        $this->app['auth']->forgetGuards();
        $this->search(['Authorization' => 'Bearer '.$guest->createToken('g')->plainTextToken])->assertStatus(422);
    }

    public function test_the_phone_app_check_page_shows_the_widget_with_its_own_tight_policy(): void
    {
        $this->switchOn();
        $res = $this->get('/api/bot-check/widget')->assertOk();
        $this->assertStringContainsString('0xSITEKEY', $res->getContent());
        $this->assertStringContainsString('ReactNativeWebView', $res->getContent());
        $this->assertStringNotContainsString('sekret', $res->getContent());
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://challenges.cloudflare.com', $csp);
        $this->assertStringContainsString("default-src 'none'", $csp);
    }

    /** Every public way in that is not read-only carries the check (new ones too). */
    public function test_every_public_write_and_search_route_has_the_bot_check(): void
    {
        $exempt = [
            'api/payments/webhooks/{gateway}',   // gateways, signature-checked
            'api/payments/hosted/{gateway}/return', // PayU/CCAvenue post back here; hash, key or API checked
            'api/whatsapp/webhook',              // Meta, signature-checked (X-Hub-Signature-256)
            'api/partner/v1/token',              // partner API keys
            'api/bot-check',                     // where the check is solved
            'api/passport-scans/{uuid}',         // secret per-scan link from a checked upload
            'api/security/csp-report',           // browsers' policy reports (no person behind them; log only, throttled)
            'api/assistant/voice/turn',          // voice platform, shared secret or HMAC checked
            'api/assistant/voice/greeting',      // voice platform, shared secret or HMAC checked
            'api/assistant/voice/plivo/answer',  // Plivo, X-Plivo-Signature-V3 checked
            'api/assistant/voice/plivo/input',   // Plivo, X-Plivo-Signature-V3 checked
        ];
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $mw = $route->gatherMiddleware();
            $public = ! collect($mw)->contains(fn ($m) => is_string($m) && (str_starts_with($m, 'auth') || str_starts_with($m, 'partner.api')));
            $write = array_diff($route->methods(), ['GET', 'HEAD']) !== [];
            if (! str_starts_with($uri, 'api/') || ! $public || ! $write || in_array($uri, $exempt, true)) {
                continue;
            }
            if (! in_array('captcha', $mw, true)) {
                $missing[] = implode('|', $route->methods()).' '.$uri;
            }
        }
        $this->assertSame([], $missing, "Public routes without the bot check:\n".implode("\n", $missing));
    }
}
