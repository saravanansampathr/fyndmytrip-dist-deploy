<?php

namespace Tests\Feature;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * December 2026 access review (docs/security/ACCESS_REVIEW_2026-12-22.md):
 * staff logins cannot take over super admin accounts, FyndMyTrip's own
 * payment keys and sign-in rules are super admin only, and "two-factor
 * required" really blocks a login until it is set up.
 */
class AdminAccessHardeningTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $superAdmin;

    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->superAdmin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'staff@example.com']);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    protected function usersUrl(?User $user = null, string $suffix = ''): string
    {
        return "/api/tenants/{$this->master->id}/users".($user ? "/{$user->id}" : '').$suffix;
    }

    // ---- Staff cannot take over a super admin ---------------------------

    public function test_staff_cannot_reset_a_super_admins_password_or_two_factor(): void
    {
        $this->as($this->staff)->postJson($this->usersUrl($this->superAdmin, '/reset-password'))->assertForbidden();
        $this->as($this->staff)->postJson($this->usersUrl($this->superAdmin, '/reset-two-factor'))->assertForbidden();

        $this->assertSame($this->superAdmin->password_hash, $this->superAdmin->fresh()->password_hash);
    }

    public function test_staff_cannot_promote_themselves_or_create_a_super_admin(): void
    {
        $this->as($this->staff)->putJson($this->usersUrl($this->staff), ['role' => User::ROLE_SUPER_ADMIN])->assertForbidden();
        $this->as($this->staff)->postJson($this->usersUrl(), ['name' => 'Ghost', 'email' => 'ghost@example.com', 'role' => User::ROLE_SUPER_ADMIN])->assertForbidden();
        $this->as($this->staff)->postJson($this->usersUrl(), ['name' => 'Ghost', 'email' => 'ghost@example.com', 'role' => User::ROLE_STAFF])->assertForbidden();

        $this->assertSame(User::ROLE_STAFF, $this->staff->fresh()->role);
        $this->assertDatabaseMissing('users', ['email' => 'ghost@example.com']);
    }

    public function test_staff_cannot_suspend_a_super_admin_or_change_another_staff_login(): void
    {
        $other = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'other@example.com']);

        $this->as($this->staff)->putJson($this->usersUrl($this->superAdmin), ['status' => User::STATUS_SUSPENDED])->assertForbidden();
        $this->as($this->staff)->putJson($this->usersUrl($other), ['email' => 'mine@example.com'])->assertForbidden();
        $this->as($this->staff)->putJson($this->usersUrl($other, '/rights'), ['grant' => [], 'revoke' => ['booking.view']])->assertForbidden();

        $this->assertSame(User::STATUS_ACTIVE, $this->superAdmin->fresh()->status);
    }

    public function test_staff_still_manage_travellers_and_super_admins_manage_staff(): void
    {
        $traveller = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'traveller@example.com']);

        $this->as($this->staff)->postJson($this->usersUrl($traveller, '/reset-password'))->assertOk()->assertJsonStructure(['temporary_password']);
        $this->as($this->superAdmin)->postJson($this->usersUrl($this->staff, '/reset-password'))->assertOk();
        $this->as($this->superAdmin)->postJson($this->usersUrl(), ['name' => 'New Staff', 'email' => 'new@example.com', 'role' => User::ROLE_STAFF])->assertCreated();

        $this->assertTrue(AuditLog::query()->where('action', 'admin_reset_password')->where('subject_type', 'Security')->where('user_id', $this->staff->id)->exists());
    }

    public function test_nobody_changes_their_own_role_status_or_rights(): void
    {
        $this->as($this->superAdmin)->putJson($this->usersUrl($this->superAdmin), ['status' => User::STATUS_SUSPENDED])->assertForbidden();
        $this->as($this->superAdmin)->putJson($this->usersUrl($this->superAdmin), ['name' => 'Owner'])->assertOk();

        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $this->as($partner)->putJson("/api/tenants/{$wl->id}/users/{$partner->id}/rights", ['grant' => ['booking.view'], 'revoke' => []])->assertForbidden();
    }

    // ---- Own payment keys and sign-in rules are super admin only --------

    public function test_only_a_super_admin_changes_fyndmytrips_own_payment_keys(): void
    {
        $body = ['gateway' => 'razorpay', 'target' => 'platform', 'is_active' => true, 'credentials' => ['key_id' => 'rzp_live_STAFF', 'key_secret' => 'x', 'webhook_secret' => 'y']];
        $this->as($this->staff)->postJson('/api/payment-gateway-configs', $body)->assertForbidden();
        $this->as($this->staff)->postJson('/api/payment-gateway-configs', ['target' => 'own'] + $body)->assertForbidden();

        $config = PaymentGatewayConfig::query()->create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => 'rzp_live_REAL', 'key_secret' => 's', 'webhook_secret' => 'w']]);
        $this->as($this->staff)->putJson("/api/payment-gateway-configs/{$config->id}", ['credentials' => ['key_id' => 'rzp_live_STAFF']])->assertForbidden();
        $this->as($this->staff)->deleteJson("/api/payment-gateway-configs/{$config->id}")->assertForbidden();
        $this->assertSame('rzp_live_REAL', $config->fresh()->credentials_encrypted['key_id']);
    }

    public function test_a_partner_admin_still_manages_its_own_gateway(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $config = PaymentGatewayConfig::query()->create(['tenant_id' => $wl->id, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => 'rzp_live_P', 'key_secret' => 's', 'webhook_secret' => 'w']]);

        $this->as($partner)->deleteJson("/api/payment-gateway-configs/{$config->id}")->assertNoContent();
    }

    public function test_only_a_super_admin_changes_sign_in_security_and_alerts(): void
    {
        $this->as($this->staff)->putJson('/api/admin/settings/security', ['require_2fa_roles' => []])->assertForbidden();
        $this->as($this->staff)->putJson('/api/admin/settings/monitoring', ['alert_emails' => []])->assertForbidden();
        $this->as($this->staff)->putJson('/api/admin/settings/reviews', ['enabled' => true])->assertOk();
        $this->as($this->superAdmin)->putJson('/api/admin/settings/security', ['login_max_attempts' => 5])->assertOk();
    }

    // ---- Two-factor required really blocks the back office --------------

    public function test_a_login_that_must_use_two_factor_only_reaches_the_setup_pages(): void
    {
        app(SettingsService::class)->put('security', ['require_2fa_roles' => [User::ROLE_STAFF]]);

        $this->as($this->staff)->getJson('/api/admin/settings')->assertForbidden()->assertJsonPath('two_factor_setup_required', true);
        $this->as($this->staff)->getJson('/api/auth/me')->assertOk();
        $this->as($this->staff)->getJson('/api/auth/two-factor')->assertOk();
        $this->as($this->staff)->postJson('/api/auth/two-factor/setup')->assertOk();

        // Roles that are not on the list are not affected.
        $this->as($this->superAdmin)->getJson('/api/admin/settings')->assertOk();
    }

    public function test_once_two_factor_is_on_the_login_works_everywhere(): void
    {
        app(SettingsService::class)->put('security', ['require_2fa_roles' => [User::ROLE_STAFF]]);
        $this->staff->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        $this->as($this->staff->fresh())->getJson('/api/admin/settings')->assertOk();
    }

    // ---- Free payments never on the live API ----------------------------

    public function test_free_payments_and_debug_are_never_on_for_the_live_api_host(): void
    {
        foreach (['security.php', 'app.php'] as $file) {
            $_ENV['APP_URL'] = $_SERVER['APP_URL'] = 'https://api.fyndmytrip.com';
            putenv('APP_URL=https://api.fyndmytrip.com');
            putenv('PAYMENTS_ALLOW_SIMULATED=true');
            putenv('WALLET_ALLOW_FREE_TOPUP=true');
            putenv('APP_DEBUG=true');
            $_ENV['PAYMENTS_ALLOW_SIMULATED'] = $_SERVER['PAYMENTS_ALLOW_SIMULATED'] = 'true';
            $_ENV['WALLET_ALLOW_FREE_TOPUP'] = $_SERVER['WALLET_ALLOW_FREE_TOPUP'] = 'true';
            $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = 'true';
            try {
                $config = require config_path($file);
            } finally {
                foreach (['APP_URL', 'PAYMENTS_ALLOW_SIMULATED', 'WALLET_ALLOW_FREE_TOPUP', 'APP_DEBUG'] as $k) {
                    putenv($k);
                    unset($_ENV[$k], $_SERVER[$k]);
                }
            }
            if ($file === 'security.php') {
                $this->assertTrue($config['is_live_api']);
                $this->assertFalse($config['allow_simulated_payments']);
                $this->assertFalse($config['allow_free_wallet_topup']);
            } else {
                $this->assertFalse($config['debug']);
            }
        }
    }

    // ---- Server answers -------------------------------------------------

    public function test_a_signed_out_browser_gets_401_not_a_server_error(): void
    {
        $this->get('/api/admin/settings', ['Accept' => 'text/html'])->assertUnauthorized();
        $this->get('/api/wallet', ['Accept' => 'text/html'])->assertUnauthorized();
    }

    public function test_the_health_check_finds_a_backup_on_disk_after_the_cache_is_cleared(): void
    {
        $dir = storage_path('app/backups');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
        $file = $dir.'/database_test_'.uniqid().'.sql.gz';
        file_put_contents($file, str_repeat('x', 200));
        try {
            \Illuminate\Support\Facades\Cache::forget(\App\Domains\Settings\Services\SystemStatus::BACKUP_KEY);
            $public = app(\App\Domains\Settings\Services\SystemStatus::class)->report();
            $this->assertTrue($public['checks']['backup']['ok']);
            $this->assertArrayNotHasKey('files', $public['checks']['backup']['last']);
        } finally {
            @unlink($file);
        }
    }

    // ---- Optional office allow-list for staff ---------------------------

    public function test_staff_tokens_only_work_from_the_allowed_network_when_one_is_set(): void
    {
        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);

        config(['security.staff_ip_allowlist' => ['203.0.113.0/24']]);
        $this->as($this->staff)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->getJson('/api/admin/settings')->assertForbidden();
        $this->as($this->staff)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/api/admin/settings')->assertOk();
        // Agents and partners are never limited by it.
        $this->as($agent)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->getJson('/api/auth/me')->assertOk();

        config(['security.staff_ip_allowlist' => []]);
        $this->as($this->staff)->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->getJson('/api/admin/settings')->assertOk();
    }
}
