<?php

namespace Tests\Feature;

use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * "Require two-factor" (Saravanan, Dec 23) without locking anyone out:
 * the switch waits for a super admin with two-factor, everyone else is
 * sent to set it up, and a server-only reset exists for a lost phone.
 */
class RequireTwoFactorCommandTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function enrol(User $u): void
    {
        $u->forceFill(['two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
    }

    public function test_it_waits_until_a_super_admin_has_two_factor_then_requires_it_for_admin_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $master = $this->createMasterTenant();
        $owner = $this->createUserForTenant($master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $staff = $this->createUserForTenant($master, User::ROLE_STAFF, ['email' => 'staff@example.com']);
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $agent = $this->createUserForTenant($this->createChildTenant($wl, Tenant::TYPE_AGENT), User::ROLE_AGENT);

        $this->artisan('security:require-two-factor')->expectsOutputToContain('No active super admin has two-factor on yet')->assertFailed();
        $this->assertSame([], (array) app(SettingsService::class)->get('security')['require_2fa_roles']);

        $this->enrol($owner);
        $this->artisan('security:require-two-factor')->expectsOutputToContain('staff@example.com')->assertSuccessful();
        $this->assertEqualsCanonicalizing([User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN],
            (array) app(SettingsService::class)->get('security')['require_2fa_roles']);

        // The enrolled super admin works as before; staff and partner admins are sent to set it up; agents are not affected.
        Sanctum::actingAs($owner->fresh(), ['*']);
        $this->getJson('/api/money-approvals')->assertOk();
        foreach ([$staff, $partner] as $who) {
            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($who->fresh(), ['*']);
            $this->getJson('/api/admin/settings')->assertStatus(403)->assertJsonPath('two_factor_setup_required', true);
            $this->postJson('/api/auth/two-factor/setup')->assertSuccessful();
        }
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($agent->fresh(), ['*']);
        $this->getJson('/api/auth/me')->assertOk();

        $this->artisan('security:require-two-factor --off')->assertSuccessful();
        $this->assertSame([], (array) app(SettingsService::class)->get('security')['require_2fa_roles']);
    }

    public function test_the_server_only_reset_turns_two_factor_off_and_signs_the_login_out(): void
    {
        $master = $this->createMasterTenant();
        $owner = $this->createUserForTenant($master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $this->enrol($owner);
        $owner->createToken('t');

        $this->artisan('security:reset-two-factor owner@example.com --force')->assertSuccessful();
        $owner->refresh();
        $this->assertNull($owner->two_factor_confirmed_at);
        $this->assertSame(0, $owner->tokens()->count());
        $this->artisan('security:reset-two-factor nobody@example.com --force')->assertFailed();
    }
}
