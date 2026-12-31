<?php

namespace Tests\Feature;

use App\Domains\Auth\Services\LoginOtpService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * A traveller's email or mobile decides where reset links and sign-in codes
 * go, so changing either needs the password or a code sent to the old
 * contact (audit SEC-10, 30 Dec 2026). A stolen session alone can't do it.
 */
class TravellerContactChangeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $traveller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->traveller = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, [
            'email' => 'asha@example.com', 'phone' => '+919840000001', 'password_hash' => Hash::make('Asha-pass-1'),
        ]);
        Sanctum::actingAs($this->traveller, ['*']);
    }

    private function codeFor(User $user, string $code = '482913'): string
    {
        DB::table('login_otps')->insert([
            'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'channels' => 'email',
            'code_hash' => LoginOtpService::hash($user->id, $code), 'attempts' => 0,
            'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $code;
    }

    public function test_a_stolen_session_cannot_change_the_email_or_mobile(): void
    {
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'email' => 'attacker@example.com'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'phone' => '+919999999999'])->assertStatus(422);
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'email' => 'attacker@example.com', 'current_password' => 'wrong'])->assertStatus(422);
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'email' => 'attacker@example.com', 'contact_code' => '000000'])->assertStatus(422);

        $this->assertSame('asha@example.com', $this->traveller->fresh()->email);
        $this->assertSame('+919840000001', $this->traveller->fresh()->phone);
    }

    public function test_the_password_allows_the_change(): void
    {
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'email' => 'asha.new@example.com', 'current_password' => 'Asha-pass-1'])->assertOk();
        $this->assertSame('asha.new@example.com', $this->traveller->fresh()->email);
    }

    public function test_a_code_sent_to_the_old_contact_allows_the_change_once(): void
    {
        $code = $this->codeFor($this->traveller);
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'phone' => '+919840000002', 'contact_code' => $code])->assertOk();
        $this->assertSame('+919840000002', $this->traveller->fresh()->phone);

        // The code is used up.
        $this->putJson('/api/auth/profile', ['name' => 'Asha', 'phone' => '+919840000003', 'contact_code' => $code])->assertStatus(422);
    }

    public function test_name_only_edits_need_nothing_extra(): void
    {
        $this->putJson('/api/auth/profile', ['name' => 'Asha Rao', 'email' => 'asha@example.com', 'phone' => '+919840000001'])->assertOk();
        $this->assertSame('Asha Rao', $this->traveller->fresh()->name);
    }

    public function test_business_logins_still_need_their_password_not_a_code(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'staff@example.com', 'password_hash' => Hash::make('Staff-pass-1')]);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($staff, ['*']);

        $code = $this->codeFor($staff);
        $this->putJson('/api/auth/profile', ['name' => 'Staff', 'email' => 'x@example.com', 'contact_code' => $code])->assertStatus(422);
        $this->postJson('/api/auth/profile/contact-code')->assertForbidden();
    }
}
