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
}
