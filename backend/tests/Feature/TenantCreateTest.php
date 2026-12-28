<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** "Create sub-tenant" on the Tenants page (Dec 23 2026: it failed with a server error for everyone). */
class TenantCreateTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_super_admin_creates_a_white_label_under_the_master_account(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);

        $id = $this->postJson('/api/tenants', ['type' => 'white_label', 'name' => 'Partner [TEST]'])
            ->assertCreated()->json('data.id');

        $this->assertSame($master->id, Tenant::find($id)->parent_tenant_id);
    }
}
