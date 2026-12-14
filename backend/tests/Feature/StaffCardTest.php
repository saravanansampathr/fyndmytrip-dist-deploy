<?php

namespace Tests\Feature;

use App\Domains\Cards\Models\StaffCard;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** ID cards and business cards: who can edit whose card, photos, QR verification. */
class StaffCardTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        Storage::fake('local');
    }

    public function test_agent_fills_and_renders_own_card_and_qr_verifies(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky Holidays', 'support_phone' => '+91 44 1234 5678']);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT, ['name' => 'Ravi Kumar']);
        Sanctum::actingAs($agent, ['*']);

        $r = $this->putJson("/api/staff-cards/{$agent->id}", [
            'designation' => 'Travel Consultant', 'employee_code' => 'SKY-007', 'blood_group' => 'O+',
            'valid_until' => now()->addYear()->toDateString(), 'design' => ['id_template' => 'aurora', 'primary' => '#0B3D91'],
        ])->assertOk()->json('data');
        $this->assertSame('Travel Consultant', $r['card']['designation']);
        $this->assertSame('Sky Holidays', $r['company']['name']);
        $this->assertSame('+91 44 1234 5678', $r['company']['phone']);
        $this->assertSame('valid', $r['card']['state']);
        $this->assertStringContainsString('/verify-card/', $r['verify_url']);

        $me = $this->getJson('/api/staff-cards/render?ids=me')->assertOk()->json('data.0');
        $this->assertSame('SKY-007', $me['card']['employee_code']);

        $token = StaffCard::query()->where('user_id', $agent->id)->value('verify_token');
        $this->app['auth']->forgetGuards();
        $v = $this->getJson("/api/staff-cards/verify/{$token}")->assertOk()->json('data');
        $this->assertSame(['valid', 'Ravi Kumar', 'Travel Consultant', 'Sky Holidays'], [$v['state'], $v['name'], $v['designation'], $v['company']]);
        $this->assertArrayNotHasKey('email', $v);
        $this->getJson('/api/staff-cards/verify/nope-not-a-token')->assertNotFound();
    }

    public function test_bad_input_is_refused(): void
    {
        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/staff-cards/{$agent->id}", ['blood_group' => 'Z+'])->assertStatus(422);
        $this->putJson("/api/staff-cards/{$agent->id}", ['website' => 'javascript:alert(1)'])->assertStatus(422);
        $this->putJson("/api/staff-cards/{$agent->id}", ['design' => ['primary' => 'red;}']])->assertStatus(422);
        $this->putJson("/api/staff-cards/{$agent->id}", ['joined_on' => '2026-05-01', 'valid_until' => '2026-01-01'])->assertStatus(422);
        // Nobody revokes their own card.
        $this->postJson("/api/staff-cards/{$agent->id}/revoke")->assertForbidden();
    }

    public function test_managers_reach_only_their_own_hierarchy(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Partner One']);
        $wlAdmin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN, ['name' => 'Asha Admin']);
        $childAgency = $this->createChildTenant($wl, Tenant::TYPE_AGENT, ['name' => 'Child Agency']);
        $childAgent = $this->createUserForTenant($childAgency, User::ROLE_AGENT, ['name' => 'Bala Agent']);
        $customer = $this->createUserForTenant($childAgency, User::ROLE_CUSTOMER, ['name' => 'Cara Customer']);
        $other = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT, ['name' => 'Other Agent']);
        $platformStaff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['name' => 'Dev Staff']);

        Sanctum::actingAs($wlAdmin, ['*']);
        $names = collect($this->getJson('/api/staff-cards?per_page=100')->assertOk()->json('data'))->pluck('name')->all();
        sort($names);
        $this->assertSame(['Asha Admin', 'Bala Agent'], $names);

        $this->putJson("/api/staff-cards/{$childAgent->id}", ['designation' => 'Sales'])->assertOk();
        $this->putJson("/api/staff-cards/{$other->id}", ['designation' => 'X'])->assertForbidden();
        $this->putJson("/api/staff-cards/{$platformStaff->id}", ['designation' => 'X'])->assertForbidden();
        $this->putJson("/api/staff-cards/{$customer->id}", ['designation' => 'X'])->assertForbidden();
        $this->getJson("/api/staff-cards/render?ids={$childAgent->id},{$other->id}")->assertForbidden();
        $this->assertSame(1, $this->getJson('/api/staff-cards?q=Bala')->json('total'));
        $this->assertSame(1, $this->getJson('/api/staff-cards?card=none')->json('total'));

        // A staff user without tenant.manage_users only sees their own card.
        $su = $this->createUserForTenant($wl, User::ROLE_STAFF_USER, ['name' => 'Siva Staff']);
        Sanctum::actingAs($su, ['*']);
        $this->assertSame(['Siva Staff'], collect($this->getJson('/api/staff-cards')->json('data'))->pluck('name')->all());
        $this->putJson("/api/staff-cards/{$childAgent->id}", ['designation' => 'X'])->assertForbidden();

        Sanctum::actingAs($customer, ['*']);
        $this->getJson('/api/staff-cards')->assertForbidden();
        $this->getJson('/api/staff-cards/render?ids=me')->assertForbidden();
    }

    public function test_revoke_new_qr_expiry_and_photo(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson("/api/staff-cards/render?ids={$agent->id}")->assertOk();
        $old = StaffCard::query()->where('user_id', $agent->id)->value('verify_token');

        $this->postJson("/api/staff-cards/{$agent->id}/revoke")->assertOk()->assertJsonPath('data.card.state', 'revoked');
        $this->getJson("/api/staff-cards/verify/{$old}")->assertOk()->assertJsonPath('data.state', 'revoked');
        $this->assertSame(1, $this->getJson('/api/staff-cards?card=revoked')->json('total'));
        $this->postJson("/api/staff-cards/{$agent->id}/reinstate")->assertOk()->assertJsonPath('data.card.state', 'valid');
        $this->postJson("/api/staff-cards/{$agent->id}/new-qr")->assertOk();
        $this->getJson("/api/staff-cards/verify/{$old}")->assertNotFound();

        $this->putJson("/api/staff-cards/{$agent->id}", ['joined_on' => '2020-01-01', 'valid_until' => now()->subDay()->toDateString()])->assertOk()->assertJsonPath('data.card.state', 'expired');
        $this->assertSame(1, $this->getJson('/api/staff-cards?card=expired')->json('total'));

        $agent->update(['status' => User::STATUS_SUSPENDED]);
        $this->putJson("/api/staff-cards/{$agent->id}", ['valid_until' => null])->assertOk()->assertJsonPath('data.card.state', 'revoked');

        $r = $this->post("/api/staff-cards/{$agent->id}/photo", ['photo' => UploadedFile::fake()->image('me.jpg', 300, 400)], ['Accept' => 'application/json'])->assertOk();
        $this->assertStringStartsWith('data:image/', $r->json('data.photo'));
        $this->assertTrue($r->json('data.card.has_photo'));
        $this->post("/api/staff-cards/{$agent->id}/photo", ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->deleteJson("/api/staff-cards/{$agent->id}/photo")->assertOk()->assertJsonPath('data.photo', null);
        $this->assertCount(0, Storage::disk('local')->files('staff-cards'));
    }
}
