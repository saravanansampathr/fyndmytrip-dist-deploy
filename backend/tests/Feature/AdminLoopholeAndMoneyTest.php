<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Cashback\Models\CashbackRule;
use App\Domains\Cashback\Services\CashbackService;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Second round of the December 2026 access review, after Saravanan asked
 * for "no other option or loophole in any way" to reach a super admin, and
 * no free tickets "in any movement" (docs/security/ACCESS_REVIEW_2026-12-22.md,
 * section 1b).
 */
class AdminLoopholeAndMoneyTest extends TestCase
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
        $this->superAdmin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com', 'password_hash' => Hash::make('Owner-pass-1')]);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'staff@example.com', 'password_hash' => Hash::make('Staff-pass-1')]);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user, ['*']);

        return $this;
    }

    // ---- 1. No route lets anyone below super admin act on a super admin ---

    /**
     * Every write route that names a user in its address, called against
     * the super admin by a staff login, a partner admin and an agent. None
     * may succeed. A new route of this kind is covered automatically.
     */
    public function test_no_route_that_names_a_user_lets_others_change_a_super_admin(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $agentTenant = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $callers = [
            'staff' => $this->staff,
            'partner admin' => $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN),
            'agent' => $this->createUserForTenant($agentTenant, User::ROLE_AGENT),
        ];
        $hash = $this->superAdmin->password_hash;

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || ! preg_match('/\{(user|targetUser)\}/', $uri)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                $url = '/'.strtr($uri, ['{tenant}' => $this->master->id, '{user}' => $this->superAdmin->id, '{targetUser}' => $this->superAdmin->id, '{action}' => 'revoke']);
                foreach ($callers as $who => $caller) {
                    $status = $this->as($caller)->json($method, $url, [
                        'role' => User::ROLE_STAFF, 'status' => User::STATUS_SUSPENDED, 'email' => 'evil@example.com', 'name' => 'x',
                        'grant' => [], 'revoke' => ['booking.view'], 'credit_limit' => 100000, 'credit_terms' => 'weekly', 'credit_status' => 'active',
                        'designation' => 'x',
                    ])->status();
                    $this->assertGreaterThanOrEqual(400, $status, "{$who}: {$method} {$url} answered {$status}");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(20, $checked);
        $fresh = $this->superAdmin->fresh();
        $this->assertSame($hash, $fresh->password_hash);
        $this->assertSame('owner@example.com', $fresh->email);
        $this->assertSame(User::ROLE_SUPER_ADMIN, $fresh->role);
        $this->assertSame(User::STATUS_ACTIVE, $fresh->status);
    }

    public function test_a_super_admin_can_still_do_all_of_it(): void
    {
        $this->as($this->superAdmin)->postJson("/api/tenants/{$this->master->id}/users/{$this->staff->id}/reset-password")->assertOk();
        $this->as($this->superAdmin)->putJson("/api/tenants/{$this->master->id}/users/{$this->staff->id}", ['status' => User::STATUS_SUSPENDED])->assertOk();
        $this->as($this->superAdmin)->putJson("/api/staff-cards/{$this->staff->id}", ['designation' => 'Ops'])->assertOk();
    }

    // ---- 2. Sign-in side doors ------------------------------------------

    public function test_admins_cannot_sign_in_with_a_one_time_code_alone(): void
    {
        config(['security.otp_login.enabled' => true]);
        $h = ['X-Storefront-Host' => 'www.fyndmytrip.com'];
        $this->withHeaders($h)->postJson('/api/auth/otp/request', ['login' => 'owner@example.com'])->assertOk();
        $code = null;
        foreach (\Illuminate\Support\Facades\Mail::getSymfonyTransport()->messages()->reverse() as $m) {
            if (preg_match('/^(\d{6}) is your .* sign-in code$/', (string) $m->getOriginalMessage()->getSubject(), $x)) {
                $code = $x[1];
                break;
            }
        }
        $this->assertNotNull($code, 'the test needs the mailed code');

        $this->flushHeaders()->withHeaders($h)->postJson('/api/auth/otp/verify', ['login' => 'owner@example.com', 'code' => $code])
            ->assertStatus(422)->assertJsonMissingPath('token');
    }

    public function test_a_business_login_needs_its_password_to_change_its_email_or_mobile(): void
    {
        $this->as($this->staff)->putJson('/api/auth/profile', ['name' => 'Staff', 'email' => 'attacker@example.com'])->assertStatus(422);
        $this->as($this->staff)->putJson('/api/auth/profile', ['name' => 'Staff', 'phone' => '+919999999999'])->assertStatus(422);
        $this->assertSame('staff@example.com', $this->staff->fresh()->email);

        $this->as($this->staff)->putJson('/api/auth/profile', ['name' => 'Staff', 'email' => 'new@example.com', 'current_password' => 'Staff-pass-1'])->assertOk();
        $this->as($this->staff)->putJson('/api/auth/profile', ['name' => 'Renamed', 'email' => 'new@example.com'])->assertOk();
    }

    public function test_a_role_that_must_use_two_factor_cannot_switch_it_off(): void
    {
        app(SettingsService::class)->put('security', ['require_2fa_roles' => [User::ROLE_STAFF]]);
        $this->staff->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        $this->as($this->staff->fresh())->postJson('/api/auth/two-factor/disable', ['password' => 'Staff-pass-1'])->assertForbidden();
        $this->assertNotNull($this->staff->fresh()->two_factor_confirmed_at);
    }

    // ---- 3. No free or below-cost tickets -------------------------------

    protected function heldFlight(User $customer, string $gross = '1000.00', string $net = '900.00'): Booking
    {
        return Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => $gross, 'total_amount' => $gross, 'supplier_net_amount' => $net,
            'status' => Booking::STATUS_HELD, 'travel_date_start' => now()->addDays(10)->toDateString(),
        ]);
    }

    public function test_a_full_value_coupon_only_gives_away_our_margin(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Coupon::query()->create(['tenant_id' => $this->master->id, 'code' => 'FREE100', 'discount_type' => Coupon::DISCOUNT_PERCENTAGE, 'value' => 100,
            'min_booking_amount' => 0, 'applicable_modules' => [Booking::MODULE_FLIGHT], 'max_uses_per_user' => 5, 'status' => Coupon::STATUS_ACTIVE, 'valid_from' => now()->subDay(), 'valid_to' => now()->addMonth()]);
        $b = $this->heldFlight($customer);

        $this->as($customer)->postJson("/api/flights/bookings/{$b->id}/coupon", ['code' => 'FREE100'])->assertOk();

        $b->refresh();
        $this->assertSame('100.00', (string) $b->discount_amount);
        $this->assertSame('900.00', (string) $b->total_amount);
    }

    public function test_a_booking_below_cost_can_never_be_confirmed(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = $this->heldFlight($customer);
        $b->forceFill(['discount_amount' => '1000.00', 'total_amount' => '0.00'])->save();

        $this->expectException(\RuntimeException::class);
        $b->forceFill(['status' => Booking::STATUS_CONFIRMED])->save();
    }

    public function test_cashback_never_goes_past_our_margin(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = $this->heldFlight($customer);
        $b->forceFill(['discount_amount' => '60.00', 'total_amount' => '940.00'])->save();
        $rule = new CashbackRule(['calc_type' => CashbackRule::CALC_PERCENTAGE, 'value' => 100]);

        $this->assertSame('40.00', app(CashbackService::class)->computeAmount($rule, $b));
    }

    public function test_a_super_admin_may_choose_to_pay_for_promotions_below_cost(): void
    {
        app(SettingsService::class)->put('security', ['promotions_below_cost' => true]);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = $this->heldFlight($customer);

        $this->assertSame('1000.00', (string) $b->promotionAllowance());
    }

    // ---- 4. Super admin only switches -----------------------------------

    public function test_money_actions_switch_keeps_staff_to_bookings_and_support(): void
    {
        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        $body = ['credit_limit' => 50000, 'credit_terms' => 'weekly', 'credit_status' => 'active'];

        $this->as($this->staff)->patchJson("/api/credit/{$agent->id}", $body)->assertSuccessful();

        app(SettingsService::class)->put('security', ['money_actions_super_admin_only' => true]);
        $this->as($this->staff)->patchJson("/api/credit/{$agent->id}", $body)->assertForbidden();
        $this->as($this->staff)->postJson('/api/admin/loyalty/adjust', ['user_id' => $agent->id, 'points' => 1000, 'note' => 'x'])->assertForbidden();
        $this->as($this->staff)->postJson('/api/cashback-rules', [])->assertForbidden();
        $this->as($this->staff)->getJson('/api/credit')->assertOk();
        $this->as($this->superAdmin)->patchJson("/api/credit/{$agent->id}", $body)->assertSuccessful();
    }

    public function test_back_office_switch_leaves_staff_only_their_own_account(): void
    {
        app(SettingsService::class)->put('security', ['back_office_super_admin_only' => true]);

        $this->as($this->staff)->getJson('/api/admin/settings')->assertForbidden();
        $this->as($this->staff)->getJson('/api/credit')->assertForbidden();
        $this->as($this->staff)->getJson('/api/auth/me')->assertOk();
        $this->as($this->superAdmin)->getJson('/api/admin/settings')->assertOk();
    }

    public function test_only_a_super_admin_can_turn_the_switches_on_or_off(): void
    {
        $this->as($this->staff)->putJson('/api/admin/settings/security', ['money_actions_super_admin_only' => false])->assertForbidden();
        $this->as($this->superAdmin)->putJson('/api/admin/settings/security', ['money_actions_super_admin_only' => true, 'back_office_super_admin_only' => true, 'promotions_below_cost' => false])->assertOk();
        $this->assertTrue((bool) app(SettingsService::class)->value('security', 'money_actions_super_admin_only'));
    }
}
