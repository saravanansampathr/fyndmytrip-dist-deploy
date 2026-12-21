<?php

namespace Tests\Feature;

use App\Domains\Visa\Models\VisaProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Visa price: embassy visa fee + our service charge + GST on the service charge.
 * Service charge defaults to Rs 10,000 for UK, USA, Canada, Australia, New Zealand,
 * Ireland and Europe, Rs 5,000 elsewhere (config/visa.php); the CRM can override it.
 */
class VisaFeeSplitTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function staff(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_STAFF), ['*']);
    }

    public function test_the_crm_sets_both_fees_and_the_site_shows_the_split_with_gst(): void
    {
        $this->staff();
        $id = $this->postJson('/api/visa-products', [
            'destination_country' => 'AE', 'destination_country_name' => 'United Arab Emirates', 'visa_type' => '30-day tourist',
            'government_fee' => 6200, 'service_fee' => 1299, 'status' => 'active',
        ])->assertCreated()->json('data.id');
        // 6200 + 1299 + 18% of 1299 (233.82)
        $this->assertSame('7732.82', (string) VisaProduct::query()->findOrFail($id)->sell_price);

        $row = $this->getJson('/api/visa?destination_country=AE')->assertOk()->json('data.0');
        $this->assertSame('6200.00', $row['visa_fee']);
        $this->assertSame('18.00', $row['gst_percent']);
        $this->assertEqualsWithDelta((float) $row['sell_price'], (float) $row['visa_fee'] + (float) $row['our_service_fee'] + (float) $row['gst_amount'], 0.01);

        // The old way (net price plus markup) still works.
        $this->postJson('/api/visa-products', [
            'destination_country' => 'SG', 'destination_country_name' => 'Singapore', 'visa_type' => 'Tourist', 'net_price' => 2500,
        ])->assertCreated();
    }

    public function test_the_service_charge_defaults_by_country_when_left_empty(): void
    {
        $this->staff();
        $make = fn (string $cc, string $name, int $fee) => VisaProduct::query()->findOrFail($this->postJson('/api/visa-products', [
            'destination_country' => $cc, 'destination_country_name' => $name, 'visa_type' => 'Tourist', 'government_fee' => $fee,
        ])->assertCreated()->json('data.id'));

        $uk = $make('GB', 'United Kingdom', 12000);
        $this->assertSame('10000.00', (string) $uk->service_fee);
        $this->assertSame('23800.00', (string) $uk->sell_price); // 12000 + 10000 + 1800 GST

        $fr = $make('FR', 'France', 8000);
        $this->assertSame('10000.00', (string) $fr->service_fee);

        $th = $make('TH', 'Thailand', 2000);
        $this->assertSame('5000.00', (string) $th->service_fee);
        $this->assertSame('7900.00', (string) $th->sell_price); // 2000 + 5000 + 900 GST

        $this->getJson('/api/visa-products/service-fee?country=nz')->assertOk()
            ->assertJsonPath('data.service_fee', '10000.00')->assertJsonPath('data.gst_amount', '1800.00');
        $this->getJson('/api/visa-products/service-fee?country=VN')->assertOk()
            ->assertJsonPath('data.service_fee', '5000.00')->assertJsonPath('data.gst_amount', '900.00');
    }

    public function test_public_service_fee_rule_lists_premium_countries(): void
    {
        $r = $this->getJson('/api/visa-service-fees')->assertOk()->json('data');
        $this->assertSame('10000.00', $r['premium']);
        $this->assertSame('5000.00', $r['standard']);
        $this->assertContains('GB', $r['premium_countries']);
        $this->assertNotContains('TH', $r['premium_countries']);
    }
}
