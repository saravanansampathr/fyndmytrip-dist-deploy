<?php

namespace Tests\Feature;

use App\Domains\Auth\Services\LoginOtpService;
use App\Domains\Auth\Services\TwoFactorService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * "Login with OTP": a one-time code by email / SMS instead of the password,
 * for everyone, and on day one for people moved over from the old portal
 * who have no password here yet.
 */
class OtpLoginTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $acme;

    const FMT = ['X-Storefront-Host' => 'www.fyndmytrip.com'];

    const FMT_APP = ['X-Storefront-Host' => 'www.fyndmytrip.com', 'X-Client' => 'fyndmytrip-app/1'];

    const ACME = ['X-Storefront-Host' => 'acmetravel.com'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->acme = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
    }

    protected function ask(string $login, array $h = self::FMT)
    {
        return $this->flushHeaders()->withHeaders($h)->postJson('/api/auth/otp/request', ['login' => $login]);
    }

    protected function verify(string $login, string $code, array $h = self::FMT, array $extra = [])
    {
        return $this->flushHeaders()->withHeaders($h)->postJson('/api/auth/otp/verify', ['login' => $login, 'code' => $code] + $extra);
    }

    /** The code in the last sign-in email (subject "123456 is your ... sign-in code"). */
    protected function mailedCode(?string $to = null): ?string
    {
        $messages = Mail::getSymfonyTransport()->messages();
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $m = $messages[$i]->getOriginalMessage();
            if (($to === null || $m->getTo()[0]->getAddress() === $to) && preg_match('/^(\d{6}) is your .* sign-in code$/', (string) $m->getSubject(), $x)) {
                return $x[1];
            }
        }

        return null;
    }

    protected function mailCount(): int
    {
        return count(Mail::getSymfonyTransport()->messages());
    }

    public function test_code_by_email_signs_in_once_and_is_not_stored_in_clear(): void
    {
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'otp@cust.test', 'name' => 'Priya S']);

        $this->ask('OTP@cust.test')->assertOk()->assertJsonPath('message', 'If this email has an account, we have sent a 6-digit code to it.');
        $code = $this->mailedCode('otp@cust.test');
        $this->assertNotNull($code);
        $body = Mail::getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('Hello Priya S', $body);
        $this->assertStringContainsString('expires in 10 minutes', $body);

        $row = DB::table('login_otps')->where('user_id', $u->id)->first();
        $this->assertSame('email', $row->channels);
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(64, strlen($row->code_hash));
        $this->assertDatabaseMissing('login_otps', ['code_hash' => $code]);

        $r = $this->verify('otp@cust.test', $code)->assertOk();
        $this->assertSame($u->id, $r->json('user.id'));
        $this->assertNotEmpty($r->json('token'));
        $this->assertNotNull($u->fresh()->last_login_at);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'login_ok', 'user_id' => $u->id, 'subject_type' => 'Security']);
        $this->assertSame('otp', json_decode(DB::table('admin_audit_logs')->where('action', 'login_ok')->value('changes'), true)['method']);

        // Works once only.
        $this->verify('otp@cust.test', $code)->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_moved_over_account_without_a_password_signs_in_with_a_code(): void
    {
        // Old-portal customer brought over without a usable password.
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'old@cust.test', 'password_hash' => '']);
        $this->flushHeaders()->withHeaders(self::FMT)->postJson('/api/auth/login', ['email' => 'old@cust.test', 'password' => 'anything'])->assertStatus(422);

        $this->ask('old@cust.test', self::FMT_APP)->assertOk();
        $this->assertSame($u->id, $this->verify('old@cust.test', $this->mailedCode(), self::FMT_APP)->assertOk()->json('user.id'));

        // An agent's staff user in the portal too.
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Old Agency']);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT, ['email' => 'agent@old.test', 'password_hash' => '']);
        $this->ask('agent@old.test', [])->assertOk();
        $this->assertSame($agent->id, $this->verify('agent@old.test', $this->mailedCode(), [])->assertOk()->json('user.id'));
    }

    public function test_mobile_number_in_any_spelling(): void
    {
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'mob@cust.test', 'phone' => '9876543210']);

        // No SMS provider connected: the code also goes to the account's email.
        $this->ask('+91 98765-43210')->assertOk()->assertJsonPath('message', 'If this mobile number has an account, we have sent a 6-digit code by SMS (and to the email on the account).');
        $code = $this->mailedCode('mob@cust.test');
        $this->assertNotNull($code);
        $this->assertSame('email', DB::table('login_otps')->where('user_id', $u->id)->value('channels'));

        // Same number typed another way: same per-number limit...
        $this->ask('09876543210')->assertStatus(429);
        // ...and the code signs in whichever way the number is typed.
        $this->assertSame($u->id, $this->verify('919876543210', $code)->assertOk()->json('user.id'));

        // Saved with +91 and spaces: still found.
        $v = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'mob2@cust.test', 'phone' => '+91 91234 56789']);
        $this->ask('9123456789')->assertOk();
        $this->assertSame($v->id, $this->verify('9123456789', $this->mailedCode('mob2@cust.test'))->assertOk()->json('user.id'));
    }

    public function test_sms_goes_out_when_a_provider_is_connected(): void
    {
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'sms@cust.test', 'phone' => '9811122233']);
        $sent = new \ArrayObject;
        $this->app->instance(\App\Domains\Notifications\Services\ChannelSender::class, new class($sent) extends \App\Domains\Notifications\Services\ChannelSender
        {
            public function __construct(public \ArrayObject $sent) {}

            public function send(...$a): ?string
            {
                $this->sent[] = $a;

                return 'msg-1';
            }
        });
        DB::table('notification_gateway_configs')->insert([
            'tenant_id' => null, 'channel' => 'sms', 'provider' => 'msg91', 'is_active' => true,
            'credentials_encrypted' => Crypt::encryptString('{}'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->ask('9811122233')->assertOk();
        $sms = collect($sent->getArrayCopy())->firstWhere(0, 'sms');
        $this->assertNotNull($sms);
        $this->assertSame('9811122233', $sms[2]);
        $this->assertMatchesRegularExpression('/^\d{6} is your .* sign-in code\. Valid 10 min\. Do not share it with anyone\.$/', $sms[4]);
        $this->assertSame('sms,email', DB::table('login_otps')->where('user_id', $u->id)->value('channels'));
        preg_match('/^(\d{6})/', $sms[4], $m);
        $this->verify('9811122233', $m[1])->assertOk();
    }

    public function test_same_answer_for_unknown_accounts_and_nothing_sent(): void
    {
        $known = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'known@cust.test']);
        $a = $this->ask('known@cust.test')->assertOk()->json();
        $before = $this->mailCount();
        $b = $this->ask('nobody@cust.test')->assertOk()->json();
        $this->assertSame($a, $b);
        $this->assertSame($before, $this->mailCount());
        $this->ask('9000000001')->assertOk();
        $this->assertSame($before, $this->mailCount());

        // Blocked and guest accounts get nothing either.
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'blocked@cust.test', 'status' => User::STATUS_SUSPENDED]);
        $this->ask('blocked@cust.test')->assertOk();
        $this->assertSame($before, $this->mailCount());
        $this->assertSame(1, DB::table('login_otps')->count());
        $this->assertSame($known->id, DB::table('login_otps')->value('user_id'));

        // Five asks a minute from one address, whatever the account.
        $this->ask('other@cust.test')->assertOk();
        $this->ask('another@cust.test')->assertStatus(429);
    }

    public function test_bad_input(): void
    {
        $this->ask('not-an-email@')->assertStatus(422)->assertJsonValidationErrors('login');
        $this->ask('12')->assertStatus(422)->assertJsonValidationErrors('login');
        $this->verify('x@cust.test', '')->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_wrong_codes_throw_the_code_away_and_lock_like_passwords(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'guess@cust.test']);
        $this->ask('guess@cust.test')->assertOk();
        $code = $this->mailedCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->verify('guess@cust.test', $wrong)->assertStatus(422);
        }
        $this->assertNotNull(DB::table('login_otps')->value('consumed_at'));
        $this->assertSame(5, (int) DB::table('login_otps')->value('attempts'));
        // Locked now (same lock as wrong passwords), and the right code is dead anyway.
        $this->verify('guess@cust.test', $code)->assertStatus(429);
        $this->flushHeaders()->withHeaders(self::FMT)->postJson('/api/auth/login', ['email' => 'guess@cust.test', 'password' => 'password'])->assertStatus(429);
    }

    public function test_code_expires_and_a_new_code_replaces_the_old_one(): void
    {
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'exp@cust.test']);
        $this->ask('exp@cust.test')->assertOk();
        $first = $this->mailedCode();

        // Too soon for another code.
        $this->ask('exp@cust.test')->assertStatus(429)->assertJsonStructure(['resend_after']);

        $this->travel(61)->seconds();
        $this->ask('exp@cust.test')->assertOk();
        $second = $this->mailedCode();
        if ($first !== $second) {
            $this->verify('exp@cust.test', $first)->assertStatus(422);
        }
        $this->travel(11)->minutes();
        $this->verify('exp@cust.test', $second)->assertStatus(422);

        $this->ask('exp@cust.test')->assertOk();
        $this->assertSame($u->id, $this->verify('exp@cust.test', $this->mailedCode())->assertOk()->json('user.id'));
    }

    public function test_hourly_cap_per_account(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'cap@cust.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->ask('cap@cust.test')->assertOk();
            $this->travel(61)->seconds();
        }
        $this->ask('cap@cust.test')->assertStatus(429)->assertJsonFragment(['message' => 'Too many codes asked for. Please try again in 55 minute(s), or sign in with your password.']);
    }

    public function test_each_brand_only_signs_in_its_own_accounts(): void
    {
        $fmt = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $this->createUserForTenant($this->acme, User::ROLE_CUSTOMER, ['email' => 'acme@cust.test']);

        $before = $this->mailCount();
        $this->ask('acme@cust.test', self::FMT)->assertOk();
        $this->assertSame($before, $this->mailCount());

        // A code asked for on FyndMyTrip does not sign in on Acme's site.
        $this->ask('fmt@cust.test', self::FMT)->assertOk();
        $code = $this->mailedCode();
        $this->verify('fmt@cust.test', $code, self::ACME)->assertStatus(422);
        $this->assertSame($fmt->id, $this->verify('fmt@cust.test', $code, self::FMT)->assertOk()->json('user.id'));
    }

    public function test_authenticator_app_still_asked_and_code_kept_meanwhile(): void
    {
        $u = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => '2fa@cust.test']);
        $tf = app(TwoFactorService::class);
        $secret = $tf->generateSecret();
        $u->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => now()])->save();

        $this->ask('2fa@cust.test')->assertOk();
        $code = $this->mailedCode();
        $this->verify('2fa@cust.test', $code)->assertStatus(422)->assertJsonPath('two_factor_required', true);
        $this->assertNull(DB::table('login_otps')->value('consumed_at'));
        $this->verify('2fa@cust.test', $code, self::FMT, ['two_factor_code' => $tf->code($secret)])->assertOk();
    }

    public function test_can_be_switched_off(): void
    {
        config(['security.otp_login.enabled' => false]);
        $this->ask('x@cust.test')->assertNotFound();
        $this->verify('x@cust.test', '123456')->assertNotFound();
    }

    public function test_code_check_helper_is_keyed(): void
    {
        $this->assertNotSame(LoginOtpService::hash(1, '123456'), LoginOtpService::hash(2, '123456'));
        $this->assertSame(64, strlen(LoginOtpService::hash(1, '123456')));
    }
}
