<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Visa price split: visa (government) fee + our service fee = total, set in the CRM. */
class VisaFeeSplitTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_the_crm_sets_both_fees_and_the_site_shows_the_split(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_STAFF), ['*']);
        $id = $this->postJson('/api/visa-products', [
            'destination_country' => 'AE', 'destination_country_name' => 'United Arab Emirates', 'visa_type' => '30-day tourist',
            'government_fee' => 6200, 'service_fee' => 1299, 'status' => 'active',
        ])->assertCreated()->json('data.id');
        $p = \App\Domains\Visa\Models\VisaProduct::query()->findOrFail($id);
        $this->assertSame('7499.00', (string) $p->sell_price);

        $row = $this->getJson('/api/visa?destination_country=AE')->assertOk()->json('data.0');
        $this->assertSame('6200.00', $row['visa_fee']);
        $this->assertEqualsWithDelta((float) $row['sell_price'], (float) $row['visa_fee'] + (float) $row['our_service_fee'], 0.01);

        // The old way (net price plus markup) still works.
        $this->postJson('/api/visa-products', [
            'destination_country' => 'SG', 'destination_country_name' => 'Singapore', 'visa_type' => 'Tourist', 'net_price' => 2500,
        ])->assertCreated();
    }
}
