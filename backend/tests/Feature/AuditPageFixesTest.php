<?php

namespace Tests\Feature;

use App\Domains\Corporate\Models\TripRequest;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Page-by-page audit (Dec 2026): screens that answered 403 on load. */
class AuditPageFixesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_partner_admin_sees_only_its_own_agents_trip_requests(): void
    {
        $master = $this->createMasterTenant();
        $partner = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Partner A']);
        $mine = $this->createChildTenant($partner, Tenant::TYPE_AGENT, ['name' => 'Agent of A']);
        $other = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Someone else']);
        $base = ['travellers' => 'X', 'module' => 'flight', 'destination' => 'BOM', 'depart_date' => now()->addDays(9)->toDateString(), 'status' => 'pending', 'estimated_amount' => 5000, 'purpose' => 'Meeting'];
        $a = $this->createUserForTenant($mine, User::ROLE_AGENT);
        $b = $this->createUserForTenant($other, User::ROLE_AGENT);
        $t1 = TripRequest::query()->create($base + ['tenant_id' => $mine->id, 'requested_by' => $a->id]);
        TripRequest::query()->create($base + ['tenant_id' => $other->id, 'requested_by' => $b->id]);

        Sanctum::actingAs($this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN));
        $r = $this->getJson('/api/corporate/trip-requests')->assertOk();
        $this->assertSame([$t1->id], array_column($r->json('data'), 'id'));
        $this->assertFalse($r->json('can_approve'));
        $this->assertSame(1, $r->json('meta.total'));
        // Asking for another partner's company gives nothing, not its rows.
        $this->assertCount(0, $this->getJson('/api/corporate/trip-requests?tenant_id='.$other->id)->json('data'));
        // Approving stays with the company's own approvers.
        $this->postJson("/api/corporate/trip-requests/{$t1->id}/approve")->assertForbidden();

        // An agent whose company has corporate travel off still gets the clear 403 message.
        Sanctum::actingAs($b);
        $this->getJson('/api/corporate/trip-requests')->assertForbidden()->assertJsonPath('message', 'Corporate travel is not switched on for your account.');
    }

    public function test_assignable_users_is_empty_for_people_who_cannot_assign_tickets(): void
    {
        $master = $this->createMasterTenant();
        $agency = $this->createChildTenant($master, Tenant::TYPE_AGENT);
        $this->createUserForTenant($master, User::ROLE_STAFF, ['name' => 'Desk Staff']);

        foreach ([User::ROLE_AGENT, User::ROLE_CUSTOMER] as $role) {
            Sanctum::actingAs($this->createUserForTenant($agency, $role));
            $this->getJson('/api/support-tickets/assignable-users')->assertExactJson(['data' => []]);
        }

        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN));
        $names = array_column($this->getJson('/api/support-tickets/assignable-users')->assertOk()->json('data'), 'name');
        $this->assertContains('Desk Staff', $names);
    }
}
