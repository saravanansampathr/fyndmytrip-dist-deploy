<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayEnquiry;
use App\Domains\Holiday\Services\HolidayCatalogImporter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Customise a package: the request lands in the CRM for a revised quote. */
class HolidayEnquiryTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function package(): string
    {
        $this->createMasterTenant();
        app(HolidayCatalogImporter::class)->import([[
            'ref' => 'KE-1', 'name' => 'Kerala Backwaters', 'price' => '25000', 'currency' => 'INR', 'destination_country' => 'IN',
            'duration_nights' => 4, 'duration_days' => 5,
        ]], ['supplier' => 'journeymeister', 'commit' => true, 'status' => 'active']);

        return \App\Domains\Holiday\Models\HolidayPackage::query()->value('slug');
    }

    private function request(array $extra = []): array
    {
        return array_merge([
            'name' => 'Asha', 'email' => 'asha@example.com', 'phone' => '9800000000', 'adults' => 2, 'children' => 1,
            'nights' => 6, 'places' => [
                ['name' => 'Kochi', 'change' => 'keep', 'nights' => 2],
                ['name' => 'Alleppey', 'change' => 'remove'],
                ['name' => 'Munnar', 'change' => 'add', 'nights' => 2],
            ],
            'message' => 'Houseboat with AC please',
        ], $extra);
    }

    public function test_a_customisation_request_lands_in_the_crm_with_its_changes(): void
    {
        $slug = $this->package();
        $res = $this->postJson("/api/packages/{$slug}/customise", $this->request())->assertCreated();
        $this->assertSame(['Kochi: 2 nights', 'Remove Alleppey', 'Add Munnar (2 nights)', 'Trip length: 4 → 6 nights'], $res->json('changes'));

        $e = HolidayEnquiry::query()->firstOrFail();
        $this->assertSame('customise', $e->kind);
        $this->assertSame('new', $e->status);
        $this->assertSame(6, $e->requested_nights);

        $master = \App\Domains\Tenancy\Models\Tenant::query()->firstOrFail();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_STAFF), ['*']);
        $list = $this->getJson('/api/holiday-enquiries?kind=customise')->assertOk();
        $this->assertSame(1, $list->json('total'));
        $this->assertContains('Add Munnar (2 nights)', $list->json('data.0.change_lines'));

        $this->patchJson("/api/holiday-enquiries/{$e->id}", ['status' => 'quoted', 'quoted_amount' => 58000, 'staff_note' => 'Sent revised quote'])->assertOk();
        $this->assertNotNull($e->fresh()->quoted_at);
        $this->patchJson("/api/holiday-enquiries/{$e->id}", ['status' => 'confirmed'])->assertOk();
        $this->assertNotNull($e->fresh()->confirmed_at);
    }

    public function test_an_unchanged_request_is_refused_and_customers_cannot_open_the_crm(): void
    {
        $slug = $this->package();
        $this->postJson("/api/packages/{$slug}/customise", $this->request(['nights' => 4, 'message' => null, 'places' => [['name' => 'Kochi', 'change' => 'keep']]]))->assertStatus(422);

        $master = \App\Domains\Tenancy\Models\Tenant::query()->firstOrFail();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/holiday-enquiries')->assertForbidden();
    }
}
