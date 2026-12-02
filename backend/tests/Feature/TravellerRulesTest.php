<?php

namespace Tests\Feature;

use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockInsuranceSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Models\User;
use App\Support\TravellerRules;
use Database\Seeders\VisaSampleProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** DOB limits, adult/child/infant ages and 6-month passport validity. */
class TravellerRulesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_age_and_type_rules(): void
    {
        $this->assertSame(0, TravellerRules::age('2025-06-10', '2026-06-09'));
        $this->assertSame(1, TravellerRules::age('2025-06-10', '2026-06-10'));
        $this->assertSame(2, TravellerRules::age('2024-06-10', '2026-06-10'));
        // Infant who turns 2 before the return flight must book as a child.
        $this->assertNotNull(TravellerRules::flightTypeProblem('infant', '2024-06-20', '2026-06-10', '2026-06-25'));
        $this->assertNull(TravellerRules::flightTypeProblem('infant', '2024-06-20', '2026-06-10', '2026-06-15'));
        $this->assertNotNull(TravellerRules::flightTypeProblem('child', null, '2026-06-10', '2026-06-10'));
        $this->assertNotNull(TravellerRules::flightTypeProblem('child', '2014-01-01', '2026-06-10', '2026-06-10'));
        $this->assertNull(TravellerRules::flightTypeProblem('child', '2016-01-01', '2026-06-10', '2026-06-10'));
        $this->assertNotNull(TravellerRules::flightTypeProblem('adult', '2016-01-01', '2026-06-10', '2026-06-10'));
        $this->assertNull(TravellerRules::flightTypeProblem('adult', null, '2026-06-10', '2026-06-10'));
        $this->assertNotNull(TravellerRules::holidayTypeProblem('child_with_bed', '2025-01-01', '2026-06-10'));
        $this->assertTrue(TravellerRules::isOverseas('Thailand'));
        $this->assertFalse(TravellerRules::isOverseas('India'));
    }

    private function flightSetup(): void
    {
        $master = $this->createMasterTenant();
        $s = Supplier::create(['code' => 'MOCKAIR', 'name' => 'MOCKAIR', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);
    }

    public function test_flight_dob_cannot_be_future_and_must_match_type(): void
    {
        $this->flightSetup();
        $date = now()->addDays(20)->toDateString();
        $offer = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $date, 'adults' => 1])->assertOk()->json('data.legs.0.offers.0');
        $body = fn (array $pax) => [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $date,
            'passengers' => $pax,
        ];
        $adult = ['first_name' => 'Asha', 'last_name' => 'Rao', 'passenger_type' => 'adult'];

        $this->postJson('/api/flights/bookings', $body([$adult + ['dob' => now()->addDay()->toDateString()]]))->assertStatus(422)->assertJsonValidationErrors(['passengers.0.dob']);
        $this->postJson('/api/flights/bookings', $body([$adult + ['dob' => now()->toDateString()]]))->assertStatus(422)->assertJsonValidationErrors(['passengers.0.dob']);
        $this->postJson('/api/flights/bookings', $body([$adult, ['first_name' => 'Kid', 'last_name' => 'Rao', 'passenger_type' => 'child']]))->assertStatus(422)->assertJsonValidationErrors(['passengers.1.dob']);
        $this->postJson('/api/flights/bookings', $body([$adult, ['first_name' => 'Kid', 'last_name' => 'Rao', 'passenger_type' => 'child', 'dob' => now()->subYears(13)->toDateString()]]))->assertStatus(422)->assertJsonValidationErrors(['passengers.1.dob']);
        $this->postJson('/api/flights/bookings', $body([$adult + ['dob' => now()->subYears(30)->toDateString()], ['first_name' => 'Kid', 'last_name' => 'Rao', 'passenger_type' => 'child', 'dob' => now()->subYears(6)->toDateString()]]))->assertCreated();
    }

    public function test_round_trip_passport_needs_six_months_after_return(): void
    {
        $this->flightSetup();
        $out = now()->addDays(20)->toDateString();
        $back = now()->addDays(60)->toDateString();
        $offer = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'DXB', 'departure_date' => $out, 'adults' => 1])->assertOk()->json('data.legs.0.offers.0');
        $body = fn (string $expiry) => [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $out, 'travel_date_end' => $back,
            'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao', 'passenger_type' => 'adult', 'dob' => '1990-01-01', 'document_type' => 'passport', 'document_number' => 'Z1234567', 'passport_expiry_date' => $expiry]],
        ];
        // Valid 6 months after the outbound date but not after the return date.
        $this->postJson('/api/flights/bookings', $body(now()->addDays(20)->addMonths(6)->addDays(5)->toDateString()))
            ->assertStatus(422)->assertJsonValidationErrors(['passengers.0.passport_expiry_date']);
        $this->postJson('/api/flights/bookings', $body(now()->addDays(60)->addMonths(6)->addDays(1)->toDateString()))->assertCreated();
    }

    public function test_visa_and_overseas_insurance_need_valid_passport(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(VisaSampleProductSeeder::class);
        $s = Supplier::create(['code' => 'MOCKINSURANCE', 'name' => 'Mock Insurance Supplier', 'supported_modules' => ['insurance'], 'adapter_class' => MockInsuranceSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $travel = now()->addDays(30)->toDateString();
        $visa = $this->getJson('/api/visa?q=Thailand')->assertOk()->json('data.0');
        $apply = fn (array $a) => $this->postJson("/api/visa/{$visa['id']}/applications", ['travel_date' => $travel, 'applicants' => [['name' => 'Asha Rao', 'passport_number' => 'Z1234567'] + $a]]);
        $apply([])->assertStatus(422)->assertJsonValidationErrors(['applicants.0.passport_expiry_date']);
        $apply(['passport_expiry_date' => now()->addMonths(4)->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['applicants.0.passport_expiry_date']);
        $apply(['passport_expiry_date' => now()->addYears(2)->toDateString(), 'passport_issue_date' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['applicants.0.passport_issue_date']);
        $apply(['passport_expiry_date' => now()->addYears(2)->toDateString()])->assertCreated();

        $start = now()->addDays(10)->toDateString();
        $end = now()->addDays(17)->toDateString();
        $offer = $this->postJson('/api/insurance/search', ['destination' => 'Thailand', 'trip_start_date' => $start, 'trip_end_date' => $end, 'travellers' => 1])->assertOk()->json('data.offers.0');
        $hold = fn (string $dest, array $p) => $this->postJson('/api/insurance/bookings', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0], 'destination' => $dest, 'trip_start_date' => $start, 'trip_end_date' => $end, 'passengers' => [['name' => 'Asha Rao'] + $p]]);
        $hold('Thailand', [])->assertStatus(422)->assertJsonValidationErrors(['passengers.0.dob', 'passengers.0.passport_number', 'passengers.0.passport_expiry_date']);
        $hold('Thailand', ['dob' => '1990-01-01', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addMonths(5)->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['passengers.0.passport_expiry_date']);
        $hold('Thailand', ['dob' => '1990-01-01', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(3)->toDateString()])->assertCreated();
        $hold('India', [])->assertCreated();
    }
}
