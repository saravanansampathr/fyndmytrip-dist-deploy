<?php

namespace Tests\Feature;

use App\Domains\Visa\Models\VisaCountryFee;
use App\Domains\Visa\Models\VisaProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Embassy visa fee per country (Saravanan, 23 Dec 2026): every visa shows
 * visa fee + FyndMyTrip charge + GST, using the official fee where the CRM has none.
 */
class VisaCountryFeeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_import_plans_first_then_loads_every_country(): void
    {
        $this->artisan('visa:import-country-fees')->assertSuccessful();
        $this->assertSame(0, VisaCountryFee::query()->count());

        $this->artisan('visa:import-country-fees', ['--apply' => true])->assertSuccessful();
        $this->assertGreaterThan(190, VisaCountryFee::query()->count());
        $gb = VisaCountryFee::forCountry('gb');
        $this->assertSame('fee', $gb->status);
        $this->assertSame('GBP', $gb->fee_currency);
        $this->assertNotNull($gb->source_url);
        $this->assertSame(0.0, VisaCountryFee::forCountry('TH')->knownFeeInr());
    }

    public function test_a_fee_edited_in_the_crm_is_kept_and_shown_on_the_site(): void
    {
        $this->artisan('visa:import-country-fees', ['--apply' => true]);
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_STAFF), ['*']);

        $this->putJson('/api/admin/visa-country-fees/vn', ['status' => 'fee', 'fee_inr' => 2350, 'fee_amount' => 25, 'fee_currency' => 'usd',
            'source_url' => 'https://evisa.gov.vn/'])->assertOk()->assertJsonPath('data.fee_inr', '2350.00');
        $this->artisan('visa:import-country-fees', ['--apply' => true]);
        $this->assertSame('2350.00', (string) VisaCountryFee::forCountry('VN')->fee_inr);

        $fees = $this->getJson('/api/visa-service-fees')->assertOk()->json('data.country_fees');
        $this->assertSame('2350.00', $fees['VN']['fee']);
        $this->assertTrue($fees['TH']['free']);
        $this->assertArrayNotHasKey('AF', $fees); // not confirmed: the site keeps "plus the embassy visa fee"
    }

    public function test_only_platform_staff_edit_fees(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/admin/visa-country-fees')->assertForbidden();
        $this->putJson('/api/admin/visa-country-fees/GB', ['status' => 'fee', 'fee_inr' => 1])->assertForbidden();
    }

    public function test_products_without_an_embassy_fee_are_repriced_by_the_rule(): void
    {
        $gb = VisaProduct::query()->create(['destination_country' => 'GB', 'destination_country_name' => 'United Kingdom', 'visa_type' => 'Standard Visitor Visa',
            'net_price' => 14500, 'sell_price' => 15950, 'status' => 'active']);
        $af = VisaProduct::query()->create(['destination_country' => 'AF', 'destination_country_name' => 'Afghanistan', 'visa_type' => 'Tourist',
            'net_price' => 9000, 'sell_price' => 9900, 'status' => 'active']);

        $this->artisan('visa:import-country-fees', ['--apply' => true, '--products' => true])->assertSuccessful();

        $gb->refresh();
        $fee = (float) VisaCountryFee::forCountry('GB')->fee_inr;
        $this->assertSame(number_format($fee, 2, '.', ''), (string) $gb->government_fee);
        $this->assertSame('10000.00', (string) $gb->service_fee);
        $this->assertSame(number_format($fee + 10000 + 1800, 2, '.', ''), (string) $gb->sell_price);
        $this->assertNull($af->fresh()->government_fee); // unconfirmed: left alone
        $this->assertSame('9900.00', (string) $af->fresh()->sell_price);
    }
}
