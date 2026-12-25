<?php

namespace Tests\Feature;

use App\Domains\Holiday\Services\HolidayCatalogImporter;
use App\Domains\Suppliers\Adapters\MockCabSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockCruiseSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Search cards like the big OTAs (Saravanan, Dec 25 2026): hotel rooms with
 * adults, children and child ages; cab one way / round trip / multi-stop /
 * airport with times; cruise adults, children, infants; holiday trip length.
 */
class SearchFormsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function supplier(int $tenantId, string $code, string $module, string $adapter): void
    {
        $s = Supplier::create(['code' => $code, 'name' => $code, 'supported_modules' => [$module], 'adapter_class' => $adapter]);
        TenantSupplierConfig::create(['tenant_id' => $tenantId, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 'test'], 'is_active' => true, 'priority_order' => 1]);
    }

    public function test_hotel_rooms_with_children_and_ages_count_every_guest(): void
    {
        $master = $this->createMasterTenant();
        $this->supplier($master->id, 'MOCKHOTEL', 'hotel', MockHotelSupplierAdapter::class);
        $in = now()->addDays(10)->toDateString();
        $out = now()->addDays(12)->toDateString();

        $data = $this->postJson('/api/hotels/search', [
            'city' => 'Goa', 'check_in_date' => $in, 'check_out_date' => $out,
            'room_occupancy' => [['adults' => 2, 'children' => 1, 'child_ages' => [6]], ['adults' => 2, 'children' => 0]],
        ])->assertOk()->json('data');

        $this->assertSame(2, $data['rooms']);
        $this->assertSame(5, $data['guests']);
        $this->assertSame([6], $data['room_occupancy'][0]['child_ages']);
        $this->assertNotEmpty($data['offers']);
        $this->assertSame(2, $data['offers'][0]['rooms']);
    }

    public function test_hotel_child_without_an_age_is_refused(): void
    {
        $this->createMasterTenant();
        $this->postJson('/api/hotels/search', [
            'city' => 'Goa', 'check_in_date' => now()->addDays(10)->toDateString(), 'check_out_date' => now()->addDays(11)->toDateString(),
            'room_occupancy' => [['adults' => 2, 'children' => 2, 'child_ages' => [4]]],
        ])->assertStatus(422)->assertJsonValidationErrors(['room_occupancy.0.child_ages']);
    }

    public function test_hotel_rooms_and_guests_without_occupancy_still_work(): void
    {
        $master = $this->createMasterTenant();
        $this->supplier($master->id, 'MOCKHOTEL', 'hotel', MockHotelSupplierAdapter::class);
        $data = $this->postJson('/api/hotels/search', [
            'city' => 'Goa', 'check_in_date' => now()->addDays(10)->toDateString(), 'check_out_date' => now()->addDays(11)->toDateString(), 'rooms' => 1, 'guests' => 2,
        ])->assertOk()->json('data');
        $this->assertSame(2, $data['guests']);
        $this->assertNull($data['room_occupancy'] ?: null);
    }

    public function test_cab_round_trip_pays_both_legs_and_checkout_charges_the_same(): void
    {
        $master = $this->createMasterTenant();
        $this->supplier($master->id, 'MOCKCAB', 'cab', MockCabSupplierAdapter::class);
        $date = now()->addDays(5)->toDateString();
        $base = ['origin' => 'Chennai', 'destination' => 'Pondicherry', 'travel_date' => $date, 'passengers' => 2];

        $oneWay = $this->postJson('/api/cabs/search', $base)->assertOk()->json('data.offers.0');
        $round = $this->postJson('/api/cabs/search', $base + ['trip_type' => 'round_trip', 'pickup_time' => '07:30', 'return_date' => $date, 'return_time' => '20:00'])
            ->assertOk()->json('data');

        $offer = collect($round['offers'])->first(fn ($o) => $o['carrier_or_provider'] === $oneWay['carrier_or_provider'] && $o['car_type'] === $oneWay['car_type']);
        $this->assertNotNull($offer);
        $this->assertSame('round_trip', $round['trip']['trip_type']);
        // Same day back: two legs, no waiting day.
        $this->assertEqualsWithDelta((float) $oneWay['gross_amount'] * 2, (float) $offer['gross_amount'], 2.0);
        $this->assertSame($oneWay['included_km'] * 2, $offer['included_km']);
        $this->assertStringEndsWith('T07:30:00', $offer['segments'][0]['departure_at'], 'The pickup time asked for.');

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        app(WalletService::class)->credit($this->walletFor($customer), '50000.00', WalletLedgerEntry::REF_TOPUP);
        Sanctum::actingAs($customer, ['*']);
        $booking = $this->postJson('/api/cabs/bookings', [
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
            'travel_date' => $date, 'trip_type' => 'round_trip', 'pickup_time' => '07:30', 'return_date' => $date, 'return_time' => '20:00',
            'passengers' => [['name' => 'Asha Rao', 'age' => 34]],
        ])->assertCreated()->json('data');

        $this->assertEqualsWithDelta((float) $offer['gross_amount'], (float) $booking['gross_amount'], 2.0);
    }

    public function test_cab_round_trip_needs_a_return_after_the_pickup_and_multi_stop_needs_a_stop(): void
    {
        $this->createMasterTenant();
        $date = now()->addDays(5)->toDateString();
        $base = ['origin' => 'Chennai', 'destination' => 'Pondicherry', 'travel_date' => $date];
        $this->postJson('/api/cabs/search', $base + ['trip_type' => 'round_trip'])->assertStatus(422)->assertJsonValidationErrors(['return_date']);
        $this->postJson('/api/cabs/search', $base + ['trip_type' => 'round_trip', 'pickup_time' => '18:00', 'return_date' => $date, 'return_time' => '09:00'])
            ->assertStatus(422)->assertJsonValidationErrors(['return_date']);
        $this->postJson('/api/cabs/search', $base + ['trip_type' => 'multi_stop', 'stops' => []])->assertStatus(422)->assertJsonValidationErrors(['stops']);
    }

    public function test_cab_multi_stop_adds_a_share_per_stop(): void
    {
        $master = $this->createMasterTenant();
        $this->supplier($master->id, 'MOCKCAB', 'cab', MockCabSupplierAdapter::class);
        $base = ['origin' => 'Chennai', 'destination' => 'Pondicherry', 'travel_date' => now()->addDays(5)->toDateString()];
        $one = $this->postJson('/api/cabs/search', $base)->assertOk()->json('data.offers.0');
        $multi = collect($this->postJson('/api/cabs/search', $base + ['trip_type' => 'multi_stop', 'stops' => ['Mahabalipuram', 'Auroville']])->assertOk()->json('data.offers'))
            ->first(fn ($o) => $o['carrier_or_provider'] === $one['carrier_or_provider'] && $o['car_type'] === $one['car_type']);
        $this->assertEqualsWithDelta((float) $one['gross_amount'] * 1.3, (float) $multi['gross_amount'], 2.0);
        $this->assertSame('Multi-stop via Mahabalipuram, Auroville', $multi['trip_label']);
    }

    public function test_cruise_adults_children_infants_make_the_travellers(): void
    {
        $master = $this->createMasterTenant();
        $this->supplier($master->id, 'MOCKCRUISE', 'cruise', MockCruiseSupplierAdapter::class);
        $data = $this->postJson('/api/cruises/search', [
            'destination' => 'Chennai', 'sail_month' => now()->addMonth()->format('Y-m'), 'adults' => 2, 'children' => 1, 'infants' => 1, 'child_ages' => [7],
        ])->assertOk()->json('data');
        $this->assertSame(4, $data['travellers']);
        $this->assertSame(['adults' => 2, 'children' => 1, 'infants' => 1], $data['traveller_mix']);
    }

    public function test_holiday_list_filters_by_trip_length(): void
    {
        $this->createMasterTenant();
        $rows = [];
        foreach ([2, 4, 5, 8, 12] as $i => $n) {
            $rows[] = ['ref' => "SF-{$i}", 'name' => "Trip {$n}", 'price' => '30000', 'currency' => 'INR', 'destination_country' => 'ID', 'duration_nights' => $n, 'duration_days' => $n + 1, 'category' => 'Tour · Bali'];
        }
        app(HolidayCatalogImporter::class)->import($rows, ['supplier' => 'journeymeister', 'commit' => true, 'status' => 'active']);

        $this->assertSame(2, $this->getJson('/api/packages?nights=4-6')->json('total'));
        $this->assertSame(1, $this->getJson('/api/packages?nights=10%2B')->json('total'));
        $this->assertSame(5, $this->getJson('/api/packages?nights=nonsense')->json('total'));
    }
}
