<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Inventory\Models\CruiseInventoryItem;
use App\Domains\Suppliers\Adapters\MockCruiseSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Phase 3's fifth and final real-booking-flow vertical: Cruise's real
 * search -> hold -> confirm flow, against MockCruiseSupplierAdapter — the
 * same end-to-end shape BusBookingFlowTest/HotelBookingFlowTest/
 * CabBookingFlowTest/InsuranceBookingFlowTest cover for their modules, with
 * a single point-to-point sailing (route + specific sail date) in place of
 * a transit leg, a stay, a ride or a date-agnostic policy.
 */
class CruiseBookingFlowTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function seedCruiseSupplier(int $tenantId): Supplier
    {
        $supplier = Supplier::create([
            'code' => 'MOCKCRUISE',
            'name' => 'Mock Cruise Supplier',
            'supported_modules' => ['cruise'],
            'adapter_class' => MockCruiseSupplierAdapter::class,
        ]);

        TenantSupplierConfig::create([
            'tenant_id' => $tenantId,
            'supplier_id' => $supplier->id,
            'credentials_encrypted' => ['api_key' => 'test'],
            'is_active' => true,
            'priority_order' => 1,
        ]);

        return $supplier;
    }

    public function test_full_search_hold_confirm_flow_debits_the_wallet_and_confirms_the_booking(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, '200000.00', WalletLedgerEntry::REF_TOPUP);

        Sanctum::actingAs($customer, ['*']);

        $sailDate = now()->addDays(20)->toDateString();

        $searchResponse = $this->postJson('/api/cruises/search', [
            'departure_port' => 'Chennai',
            'arrival_port' => 'Colombo',
            'sail_date' => $sailDate,
            'travellers' => 2,
        ]);

        $searchResponse->assertOk();
        $offers = $searchResponse->json('data.offers');
        $this->assertNotEmpty($offers, 'Mock cruise supplier should return at least one offer.');

        $offer = $offers[0];
        $this->assertArrayHasKey('gross_amount', $offer);
        $this->assertArrayHasKey('ship_name', $offer);
        $this->assertArrayHasKey('nights', $offer);

        $holdResponse = $this->postJson('/api/cruises/bookings', [
            'supplier_code' => $offer['supplier_code'],
            'external_id' => $offer['external_id'],
            'segment' => $offer['segments'][0],
            'sail_date' => $sailDate,
            'passengers' => [
                ['name' => 'Jane Traveller'],
                ['name' => 'John Traveller'],
            ],
        ]);

        $holdResponse->assertCreated();
        $bookingId = $holdResponse->json('data.id');

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status);
        $this->assertSame(Booking::MODULE_CRUISE, $booking->module);
        $this->assertFalse((bool) $booking->is_international);
        $this->assertNotNull($booking->supplier_booking_ref);
        $this->assertCount(1, $booking->segments);
        $this->assertCount(2, $booking->passengers);
        $this->assertNotNull($booking->metadata['cruise_line'] ?? null, 'hold() must populate cruise_line for the ticket PDF.');
        $this->assertNotNull($booking->metadata['ship_name'] ?? null, 'hold() must populate ship_name for the ticket PDF.');
        $this->assertNotNull($booking->travel_date_end, 'hold() must compute travel_date_end from the sailing nights.');

        $grossAmount = $booking->gross_amount;

        $confirmResponse = $this->confirmViaWallet("/api/cruises/bookings/{$bookingId}/confirm", $bookingId);

        $confirmResponse->assertOk()->assertJsonPath('data.status', Booking::STATUS_TICKETED);

        $booking->refresh();
        $this->assertSame(Booking::STATUS_TICKETED, $booking->status);
        $this->assertNotEmpty($booking->metadata['ticket_numbers'] ?? []);

        $expectedBalance = (string) BigDecimal::of('200000.00')->minus(BigDecimal::of((string) $grossAmount))->toScale(2);
        $this->assertSame($expectedBalance, $wallet->fresh()->balance);
    }

    public function test_confirm_fails_with_402_when_wallet_balance_is_insufficient(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        // Deliberately no wallet top-up.

        Sanctum::actingAs($customer, ['*']);

        $sailDate = now()->addDays(20)->toDateString();

        $offer = $this->postJson('/api/cruises/search', [
            'departure_port' => 'Chennai',
            'arrival_port' => 'Colombo',
            'sail_date' => $sailDate,
        ])->json('data.offers.0');

        $bookingId = $this->postJson('/api/cruises/bookings', [
            'supplier_code' => $offer['supplier_code'],
            'external_id' => $offer['external_id'],
            'segment' => $offer['segments'][0],
            'sail_date' => $sailDate,
            'passengers' => [['name' => 'Broke Traveller']],
        ])->json('data.id');

        $this->confirmViaWallet("/api/cruises/bookings/{$bookingId}/confirm", $bookingId)->assertStatus(402);

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status, 'A failed payment must not advance the booking status.');
    }

    public function test_own_inventory_offer_holds_and_decrements_capacity(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, '200000.00', WalletLedgerEntry::REF_TOPUP);

        Sanctum::actingAs($customer, ['*']);

        $sailDate = now()->addDays(20)->toDateString();

        $item = CruiseInventoryItem::create([
            'tenant_id' => null,
            'title' => 'Chennai-Colombo Getaway',
            'cruise_line' => 'Test Cruise Line',
            'ship_name' => 'Test Voyager',
            'departure_port' => 'Chennai',
            'arrival_port' => 'Colombo',
            'departure_date' => $sailDate,
            'nights' => 4,
            'cabin_type' => 'Ocean View',
            'is_refundable' => true,
            'capacity' => 2,
            'net_price' => '18000.00',
        ]);

        $offers = $this->postJson('/api/cruises/search', [
            'departure_port' => 'Chennai',
            'arrival_port' => 'Colombo',
            'sail_date' => $sailDate,
        ])->json('data.offers');

        $ownOffer = collect($offers)->firstWhere('supplier_code', CruiseInventoryItem::SUPPLIER_CODE);
        $this->assertNotNull($ownOffer, 'Own-inventory cruise offer should appear in search results.');
        $this->assertSame('inv-'.$item->id, $ownOffer['external_id']);

        $bookingId = $this->postJson('/api/cruises/bookings', [
            'supplier_code' => $ownOffer['supplier_code'],
            'external_id' => $ownOffer['external_id'],
            'segment' => $ownOffer['segments'][0],
            'sail_date' => $sailDate,
            'passengers' => [['name' => 'Own Inventory Traveller']],
        ])->json('data.id');

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status);
        $this->assertSame(1, $item->fresh()->capacity, 'Holding one cabin should decrement own-inventory capacity by one.');

        $this->confirmViaWallet("/api/cruises/bookings/{$bookingId}/confirm", $bookingId)->assertOk();
        $this->assertSame(Booking::STATUS_TICKETED, $booking->fresh()->status);
    }

    public function test_search_card_options_list_destinations_months_nights_and_cruise_lines(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);
        CruiseInventoryItem::create([
            'tenant_id' => null, 'title' => 'Andaman hop', 'cruise_line' => 'Island Ferries Co', 'ship_name' => 'Island Star',
            'departure_port' => 'Havelock', 'arrival_port' => 'Port Blair', 'departure_date' => now()->addDays(10)->toDateString(),
            'nights' => 2, 'cabin_type' => 'Interior', 'is_refundable' => true, 'capacity' => 4, 'net_price' => '9000.00',
        ]);

        $data = $this->getJson('/api/cruises/options')->assertOk()->json('data');

        $cities = collect($data['destinations'])->pluck('city');
        $this->assertContains('Chennai', $cities);
        $this->assertContains('Agatti', $cities);
        $this->assertContains('Havelock', $cities, 'Ports our own inventory sails from are listed too.');
        $this->assertSame(1, $cities->filter(fn ($c) => $c === 'Port Blair')->count(), 'No duplicate cities.');
        $this->assertSame(now()->format('Y-m'), $data['months'][0]['value']);
        $this->assertSame(['1-3', '4-6', '7-9', '10-13', '14+'], array_column($data['nights'], 'value'));
        $this->assertContains('Island Ferries Co', $data['cruise_lines']);
        $this->assertContains('Sundram Seas Cruises', $data['cruise_lines']);
    }

    public function test_month_search_finds_sailings_calling_at_the_city_and_filters_by_nights_and_line(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);
        $month = now()->addMonths(2)->format('Y-m');
        CruiseInventoryItem::create([
            'tenant_id' => null, 'title' => 'Kochi weekend', 'cruise_line' => 'Test Cruise Line', 'ship_name' => 'Test Voyager',
            'departure_port' => 'Kochi', 'arrival_port' => 'Agatti', 'departure_date' => $month.'-12',
            'nights' => 3, 'cabin_type' => 'Balcony', 'is_refundable' => true, 'capacity' => 4, 'net_price' => '15000.00',
        ]);

        $all = $this->postJson('/api/cruises/search', ['destination' => 'Kochi', 'sail_month' => $month])
            ->assertOk()->json('data');
        $this->assertSame('Kochi', $all['destination']);
        $this->assertNotEmpty($all['offers']);
        foreach ($all['offers'] as $offer) {
            $this->assertStringStartsWith($month, $offer['sail_date'], 'Every sailing leaves in the month picked.');
            $segment = $offer['segments'][0];
            $calls = $segment['ports'] ?? [$segment['origin'], $segment['destination']];
            $this->assertContains('Kochi', $calls, 'Every sailing calls at the destination picked.');
        }
        $this->assertNotNull(collect($all['offers'])->firstWhere('supplier_code', CruiseInventoryItem::SUPPLIER_CODE));

        $short = $this->postJson('/api/cruises/search', ['destination' => 'Kochi', 'sail_month' => $month, 'nights' => '1-3'])
            ->assertOk()->json('data.offers');
        foreach ($short as $offer) {
            $this->assertLessThanOrEqual(3, $offer['nights']);
        }

        $line = $this->postJson('/api/cruises/search', ['destination' => 'Kochi', 'sail_month' => $month, 'cruise_line' => 'Test Cruise Line'])
            ->assertOk()->json('data.offers');
        $this->assertNotEmpty($line);
        $this->assertSame(['Test Cruise Line'], array_values(array_unique(array_column($line, 'carrier_or_provider'))));

        $this->postJson('/api/cruises/search', ['destination' => 'Kochi', 'sail_month' => now()->subMonthNoOverflow()->format('Y-m')])
            ->assertStatus(422);
        $this->postJson('/api/cruises/search', ['destination' => 'Kochi', 'sail_month' => $month, 'nights' => '2-5'])
            ->assertStatus(422);
    }

    public function test_a_sailing_from_a_month_search_can_be_held_on_its_own_date(): void
    {
        $master = $this->createMasterTenant();
        $this->seedCruiseSupplier($master->id);
        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);

        $offer = collect($this->postJson('/api/cruises/search', [
            'destination' => 'Chennai', 'sail_month' => now()->addMonth()->format('Y-m'), 'travellers' => 2,
        ])->assertOk()->json('data.offers'))->firstWhere('supplier_code', \App\Support\Security\SupplierAlias::encode('MOCKCRUISE'));
        $this->assertNotNull($offer);

        $hold = [
            'supplier_code' => $offer['supplier_code'],
            'external_id' => $offer['external_id'],
            'segment' => $offer['segments'][0],
            'passengers' => [['name' => 'Jane Traveller'], ['name' => 'John Traveller']],
        ];
        $other = date('Y-m-d', strtotime($offer['sail_date'].' +1 day'));
        $this->postJson('/api/cruises/bookings', $hold + ['sail_date' => $other])->assertStatus(422);

        $id = $this->postJson('/api/cruises/bookings', $hold + ['sail_date' => $offer['sail_date']])
            ->assertCreated()->json('data.id');
        $booking = Booking::withoutTenantScope()->findOrFail($id);
        $this->assertSame($offer['sail_date'], $booking->travel_date_start->toDateString());
        $this->assertSame($offer['segments'][0]['origin'], $booking->metadata['departure_port']);
    }
}
