<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Replacing the old vendor app: customer import (customers:import) and the forced-update setting. */
class OldAppMigrationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
    }

    protected function csv(string $body): string
    {
        $f = tempnam(sys_get_temp_dir(), 'imp').'.csv';
        file_put_contents($f, $body);

        return $f;
    }

    public function test_import_creates_customers_who_can_sign_in(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'existing@example.test', 'name' => 'Keep Me', 'phone' => '+919800000001']);
        // $2b$ is what Node/Python bcrypt write; it must keep working.
        $oldHash = '$2b$'.substr(password_hash('oldpass123', PASSWORD_BCRYPT, ['cost' => 4]), 4);

        $file = $this->csv("\xEF\xBB\xBFName,Email,Phone,Password_Hash,Other\n"
            ."Asha Rao,ASHA@example.test,+91 98000 00002,{$oldHash},x\n"
            ."Ravi,ravi@example.test,+919800000001,,\n"          // phone already used: account kept, phone dropped
            ."Again,asha@example.test,,,\n"                       // duplicate in the file
            ."Existing,existing@example.test,,,\n"                // already has an account
            ."No email,not-an-email,,,\n"
            .",,,,\n"
            ."Plain,plain@example.test,,md5:abcdef,\n");          // not bcrypt: reset needed

        $this->artisan('customers:import', ['file' => $file])
            ->expectsOutputToContain('Created 3 customers (1 keep their old password')
            ->expectsOutputToContain('Skipped: 2 already have an account, 1 without a valid email. Phone left empty for 1')
            ->assertSuccessful();

        $asha = User::query()->where('email', 'asha@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_CUSTOMER, $asha->role);
        $this->assertSame('+919800000002', $asha->phone);
        $this->assertSame((int) $this->master->id, (int) $asha->tenant_id);
        $this->assertTrue(Wallet::query()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $asha->id)->exists());
        $this->assertNull(User::query()->where('email', 'ravi@example.test')->value('phone'));
        $this->assertSame('Keep Me', User::query()->where('email', 'existing@example.test')->value('name'));

        // Old password works on the new app.
        $this->postJson('/api/auth/login', ['email' => 'asha@example.test', 'password' => 'oldpass123'])
            ->assertOk()->assertJsonStructure(['token']);

        // No usable password: "Forgot password?" sets one.
        $this->postJson('/api/auth/login', ['email' => 'plain@example.test', 'password' => 'whatever1'])->assertStatus(422);
        $this->postJson('/api/auth/forgot-password', ['email' => 'plain@example.test'])->assertOk();
        DB::table('password_reset_tokens')->where('email', 'plain@example.test')->update(['token' => Hash::make('CODE1234')]);
        $this->postJson('/api/auth/reset-password', ['email' => 'plain@example.test', 'token' => 'CODE1234', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'plain@example.test', 'password' => 'newpass123'])->assertOk();
    }

    public function test_dry_run_changes_nothing_and_bad_files_fail(): void
    {
        $this->artisan('customers:import', ['file' => $this->csv("email,name\na@example.test,A\n"), '--dry-run' => true])
            ->expectsOutputToContain('Would create 1 customers')->assertSuccessful();
        $this->assertFalse(User::query()->where('email', 'a@example.test')->exists());

        $this->artisan('customers:import', ['file' => $this->csv("name,phone\nA,1\n")])->assertFailed();
        $this->artisan('customers:import', ['file' => '/nonexistent.csv'])->assertFailed();
    }

    public function test_import_into_a_chosen_tenant(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme', 'custom_domain' => 'acme.test']);
        $this->artisan('customers:import', ['file' => $this->csv("email\nb@example.test\n"), '--tenant' => $wl->id])->assertSuccessful();
        $this->assertSame((int) $wl->id, (int) User::query()->where('email', 'b@example.test')->value('tenant_id'));
    }

    public function test_public_settings_carry_the_minimum_app_builds(): void
    {
        $this->getJson('/api/platform-settings/public')->assertOk()
            ->assertJsonPath('data.mobile_app.android_min_build', 0)
            ->assertJsonPath('data.mobile_app.ios_min_build', 0);

        config(['services.mobile_app.min_build_android' => 62, 'services.mobile_app.min_build_ios' => 17]);
        $this->getJson('/api/platform-settings/public')->assertOk()
            ->assertJsonPath('data.mobile_app.android_min_build', 62)
            ->assertJsonPath('data.mobile_app.ios_min_build', 17);
    }

    public function test_super_admin_sets_the_latest_and_lowest_app_builds(): void
    {
        \Laravel\Sanctum\Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->putJson('/api/platform-settings', ['app_versions' => ['android_latest_build' => 57, 'android_min_build' => 50, 'ios_latest_build' => 9, 'ios_min_build' => 0]])->assertOk();

        config(['services.mobile_app.min_build_android' => 52]);
        $this->getJson('/api/platform-settings/public')->assertOk()
            ->assertJsonPath('data.mobile_app.android_latest_build', 57)
            ->assertJsonPath('data.mobile_app.android_min_build', 52) // the higher of .env and the portal
            ->assertJsonPath('data.mobile_app.ios_latest_build', 9);
    }
}
