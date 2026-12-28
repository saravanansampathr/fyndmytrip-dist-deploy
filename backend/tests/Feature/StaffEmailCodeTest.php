<?php

namespace Tests\Feature;

use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Staff sign in with their password plus a code sent to their email (Dec 28 2026).
 * Logins with the authenticator app keep the app; other roles keep the password alone.
 */
class StaffEmailCodeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    const FMT = ['X-Storefront-Host' => 'www.fyndmytrip.com'];

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->artisan('security:staff-email-code')->assertSuccessful();
    }

    protected function login(string $email, ?string $code = null)
    {
        return $this->flushHeaders()->withHeaders(self::FMT)->postJson('/api/auth/login', ['email' => $email, 'password' => 'password'] + ($code !== null ? ['two_factor_code' => $code] : []));
    }

    protected function mailedCode(string $to): ?string
    {
        $messages = Mail::getSymfonyTransport()->messages();
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $m = $messages[$i]->getOriginalMessage();
            if ($m->getTo()[0]->getAddress() === $to && preg_match('/^(\d{6}) is your .* sign-in code$/', (string) $m->getSubject(), $x)) {
                return $x[1];
            }
        }

        return null;
    }

    public function test_staff_get_a_code_by_email_after_the_right_password(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'desk@fmt.test']);

        $this->login('desk@fmt.test')->assertStatus(422)
            ->assertJsonPath('two_factor_required', true)->assertJsonPath('two_factor_method', 'email')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'd•••k@fmt.test'));
        $code = $this->mailedCode('desk@fmt.test');
        $this->assertNotNull($code);

        $this->login('desk@fmt.test', '000000' === $code ? '111111' : '000000')->assertStatus(422)->assertJsonPath('two_factor_method', 'email');
        $this->login('desk@fmt.test', $code)->assertOk()->assertJsonStructure(['token']);
        // The code worked once.
        $this->login('desk@fmt.test', $code)->assertStatus(422);
    }

    public function test_a_wrong_password_sends_no_code(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'desk@fmt.test']);
        $this->flushHeaders()->withHeaders(self::FMT)->postJson('/api/auth/login', ['email' => 'desk@fmt.test', 'password' => 'wrong'])->assertStatus(422)
            ->assertJsonMissingPath('two_factor_method');
        $this->assertNull($this->mailedCode('desk@fmt.test'));
    }

    public function test_a_new_code_waits_a_minute(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'desk@fmt.test']);
        $this->login('desk@fmt.test')->assertStatus(422);
        $this->login('desk@fmt.test')->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'already sent'));
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('login_otps')->count());
    }

    public function test_authenticator_app_users_keep_the_app(): void
    {
        $owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@fmt.test']);
        $owner->forceFill(['two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();

        $this->login('owner@fmt.test')->assertStatus(422)->assertJsonPath('two_factor_required', true)->assertJsonMissingPath('two_factor_method');
        $this->assertNull($this->mailedCode('owner@fmt.test'));
    }

    public function test_partners_and_customers_keep_the_password_alone(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        $this->createUserForTenant($agency, User::ROLE_AGENT, ['email' => 'agent@sky.test']);
        $this->login('agent@sky.test')->assertOk();
    }

    public function test_the_command_turns_it_off_again(): void
    {
        $this->artisan('security:staff-email-code --off')->assertSuccessful();
        $this->assertSame([], app(SettingsService::class)->get('security')['email_code_roles']);
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'desk@fmt.test']);
        $this->login('desk@fmt.test')->assertOk();
    }
}
