<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Dec 30: the phone app renews a login once a day while it is used. */
class SessionRenewalTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function tokenFor(User $user, int $ageHours): string
    {
        $plain = $user->issueApiToken('api');
        $id = (int) explode('|', $plain)[0];
        PersonalAccessToken::query()->whereKey($id)->update(['created_at' => now()->subHours($ageHours)]);

        return $plain;
    }

    public function test_a_customer_login_older_than_a_day_is_swapped_for_a_fresh_30_day_one(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $old = $this->tokenFor($user, 30);

        $res = $this->withToken($old)->postJson('/api/auth/refresh')->assertOk()->assertJsonPath('refreshed', true);
        $new = $res->json('token');
        $this->assertNotEquals($old, $new);
        $row = PersonalAccessToken::findToken($new);
        $this->assertTrue($row->expires_at->gt(now()->addDays(29)));
        $this->assertNull(PersonalAccessToken::findToken($old), 'the old login is removed');
    }

    public function test_a_fresh_login_is_left_alone(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $tok = $this->tokenFor($user, 2);

        $this->withToken($tok)->postJson('/api/auth/refresh')->assertOk()->assertJsonPath('refreshed', false);
        $this->assertNotNull(PersonalAccessToken::findToken($tok));
    }

    public function test_staff_logins_are_not_renewed_until_the_admin_adds_the_role(): void
    {
        $master = $this->createMasterTenant();
        $staff = $this->createUserForTenant($master, User::ROLE_STAFF);
        $tok = $this->tokenFor($staff, 30);

        $this->withToken($tok)->postJson('/api/auth/refresh')->assertOk()->assertJsonPath('refreshed', false);
        $this->assertNotNull(PersonalAccessToken::findToken($tok));
    }

    public function test_agents_get_30_days_in_the_app_and_staff_hours_on_the_website(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createUserForTenant($master, User::ROLE_AGENT, ['email' => 'agent1@example.test']);

        $app = $this->withHeader('X-Client', 'fyndmytrip-app')->postJson('/api/auth/login', ['email' => 'agent1@example.test', 'password' => 'password'])->assertOk()->json('token');
        $row = PersonalAccessToken::findToken($app);
        $this->assertSame('api-app', $row->name);
        $this->assertTrue($row->expires_at->gt(now()->addDays(29)), 'agent app login lasts 30 days');

        $this->flushHeaders();
        $web = $this->postJson('/api/auth/login', ['email' => 'agent1@example.test', 'password' => 'password'])->assertOk()->json('token');
        $row = PersonalAccessToken::findToken($web);
        $this->assertSame('api', $row->name);
        $this->assertTrue($row->expires_at->lt(now()->addHours(13)), 'agent website login keeps the staff hours');
    }

    public function test_staff_and_admin_keep_12_hours_in_the_app_too(): void
    {
        $master = $this->createMasterTenant();
        // Agency staff logins too (Dec 30: "for staff auto 12 hours, Only agents, pax have 30 days").
        foreach ([User::ROLE_STAFF, User::ROLE_SUPER_ADMIN, User::ROLE_STAFF_USER] as $role) {
            $u = $this->createUserForTenant($master, $role);
            $row = PersonalAccessToken::findToken($u->issueApiToken('api', true));
            $this->assertTrue($row->expires_at->lt(now()->addHours(13)), "$role app login keeps 12 hours");
        }
    }

    public function test_an_agent_app_login_is_renewed_but_a_website_one_is_not(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createUserForTenant($master, User::ROLE_AGENT);
        $app = $agent->issueApiToken('api', true);
        $web = $agent->issueApiToken('api');
        foreach ([$app, $web] as $t) {
            PersonalAccessToken::query()->whereKey((int) explode('|', $t)[0])->update(['created_at' => now()->subHours(30)]);
        }

        $this->withToken($app)->postJson('/api/auth/refresh')->assertOk()->assertJsonPath('refreshed', true);
        $this->app['auth']->forgetGuards();
        $this->withToken($web)->postJson('/api/auth/refresh')->assertOk()->assertJsonPath('refreshed', false);
    }
}
