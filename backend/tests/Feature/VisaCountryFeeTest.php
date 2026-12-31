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

    public function test_a_visa_on_the_last_imported_fee_follows_the_new_fee_and_keeps_its_service_charge(): void
    {
        $this->artisan('visa:import-country-fees', ['--apply' => true]);
        VisaCountryFee::query()->where('country_code', 'RU')->update(['fee_inr' => 4000]);
        $ru = VisaProduct::query()->create(['destination_country' => 'RU', 'destination_country_name' => 'Russia', 'visa_type' => 'e-Visa',
            'government_fee' => 4000, 'service_fee' => 7500, 'net_price' => 4000, 'sell_price' => 12850, 'status' => 'active']);
        $hand = VisaProduct::query()->create(['destination_country' => 'RU', 'destination_country_name' => 'Russia', 'visa_type' => 'Business',
            'government_fee' => 6100, 'service_fee' => 10000, 'net_price' => 6100, 'sell_price' => 17900, 'status' => 'active']);

        $this->artisan('visa:import-country-fees', ['--apply' => true, '--products' => true])->assertSuccessful();

        $fee = (float) VisaCountryFee::forCountry('RU')->fee_inr;
        $this->assertNotEquals(4000.0, $fee);
        $ru->refresh();
        $this->assertSame(number_format($fee, 2, '.', ''), (string) $ru->government_fee);
        $this->assertSame('7500.00', (string) $ru->service_fee);
        $this->assertSame(number_format($fee + 7500 + 1350, 2, '.', ''), (string) $ru->sell_price);
        $this->assertSame('6100.00', (string) $hand->fresh()->government_fee); // set by hand: kept
    }

    public function test_countries_with_an_official_fee_get_an_applyable_visa(): void
    {
        $this->artisan('visa:import-country-fees', ['--create-products' => true])->assertSuccessful();
        $this->assertSame(0, VisaProduct::query()->count()); // plan only

        VisaProduct::query()->create(['destination_country' => 'GB', 'destination_country_name' => 'United Kingdom', 'visa_type' => 'Standard Visitor Visa',
            'net_price' => 14500, 'sell_price' => 15950, 'status' => 'active']);
        $this->artisan('visa:import-country-fees', ['--apply' => true, '--create-products' => true])->assertSuccessful();

        $this->assertSame(1, VisaProduct::query()->where('destination_country', 'GB')->count()); // existing visa: no second one
        $this->assertSame(0, VisaProduct::query()->where('destination_country', 'TH')->count()); // no visa fee
        $this->assertSame(0, VisaProduct::query()->where('destination_country', 'TR')->count()); // fee not confirmed

        $ru = VisaProduct::query()->where('destination_country', 'RU')->sole();
        $fee = (float) VisaCountryFee::forCountry('RU')->fee_inr;
        $this->assertSame('active', $ru->status);
        $this->assertNull($ru->tenant_id);
        $this->assertSame('single', $ru->entry_type);
        $this->assertSame(30, $ru->stay_days);
        $this->assertSame('in 5 working days', $ru->processing_time_label);
        $this->assertContains('Passport copy', $ru->documents_required);
        $this->assertSame(number_format($fee, 2, '.', ''), (string) $ru->government_fee);
        $this->assertSame('10000.00', (string) $ru->service_fee);
        $this->assertSame(number_format($fee + 10000 + 1800, 2, '.', ''), (string) $ru->sell_price);

        $this->assertSame(0, VisaProduct::query()->where('destination_country', 'CN')->count()); // only business or multi-entry visas listed
        $this->assertSame('Tourist visa for 30 Days', VisaProduct::query()->where('destination_country', 'EG')->sole()->visa_type);
        $this->getJson('/api/visa?destination_country=RU')->assertOk()->assertJsonFragment(['destination_country' => 'RU']);
    }

    public function test_catalogue_durations_read_as_days(): void
    {
        $days = fn ($t) => \App\Domains\Visa\Services\VisaCatalogueProduct::days($t);
        $this->assertSame(30, $days('30 days'));
        $this->assertSame(180, $days('06 month'));
        $this->assertSame(180, $days('Up to 6 months'));
        $this->assertSame(3650, $days('10 year'));
        $this->assertSame(2, $days('48 Hours'));
        $this->assertNull($days('As per embassy'));
    }
}
