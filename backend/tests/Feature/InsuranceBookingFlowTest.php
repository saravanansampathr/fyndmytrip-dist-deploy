<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Inventory\Models\InsuranceInventoryItem;
use App\Domains\Suppliers\Adapters\MockInsuranceSupplierAdapter;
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
 * Phase 3's real Insurance booking flow: search -> hold -> confirm,
 * against MockInsuranceSupplierAdapter — the same end-to-end shape
 * BusBookingFlowTest/HotelBookingFlowTest/CabBookingFlowTest cover for
 * their modules, with a policy purchase over the customer's own trip
 * window in place of a transit leg, a stay or a ride.
 */
class InsuranceBookingFlowTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function seedInsuranceSupplier(int $tenantId): Supplier
    {
        $supplier = Supplier::create([
            'code' => 'MOCKINSURANCE',
            'name' => 'Mock Insurance Supplier',
            'supported_modules' => ['insurance'],
            'adapter_class' => MockInsuranceSupplierAdapter::class,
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
        $this->seedInsuranceSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, '50000.00', WalletLedgerEntry::REF_TOPUP);

        Sanctum::actingAs($customer, ['*']);

        $tripStart = now()->addDays(10)->toDateString();
        $tripEnd = now()->addDays(17)->toDateString();

        $searchResponse = $this->postJson('/api/insurance/search', [
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
            'travellers' => 2,
        ]);

        $searchResponse->assertOk();
        $offers = $searchResponse->json('data.offers');
        $this->assertNotEmpty($offers, 'Mock insurance supplier should return at least one offer.');
        $this->assertSame(8, $searchResponse->json('data.trip_days'));

        $offer = $offers[0];
        $this->assertArrayHasKey('gross_amount', $offer);
        $this->assertArrayHasKey('coverage_amount', $offer);
        $this->assertArrayHasKey('policy_term_days', $offer);

        $holdResponse = $this->postJson('/api/insurance/bookings', [
            'supplier_code' => $offer['supplier_code'],
            'external_id' => $offer['external_id'],
            'segment' => $offer['segments'][0],
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
            'passengers' => [
                ['name' => 'Jane Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()],
                ['name' => 'John Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()],
            ],
        ]);

        $holdResponse->assertCreated();
        $bookingId = $holdResponse->json('data.id');

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status);
        $this->assertSame(Booking::MODULE_INSURANCE, $booking->module);
        $this->assertFalse((bool) $booking->is_international);
        $this->assertNotNull($booking->supplier_booking_ref);
        $this->assertCount(1, $booking->segments);
        $this->assertCount(2, $booking->passengers);
        $this->assertNotNull($booking->metadata['provider_name'] ?? null, 'hold() must populate provider_name for the policy PDF.');
        $this->assertNotNull($booking->metadata['coverage_amount'] ?? null, 'hold() must populate coverage_amount for the policy PDF.');

        $grossAmount = $booking->gross_amount;

        $confirmResponse = $this->confirmViaWallet("/api/insurance/bookings/{$bookingId}/confirm", $bookingId);

        $confirmResponse->assertOk()->assertJsonPath('data.status', Booking::STATUS_TICKETED);

        $booking->refresh();
        $this->assertSame(Booking::STATUS_TICKETED, $booking->status);
        $this->assertNotEmpty($booking->metadata['ticket_numbers'] ?? []);

        $expectedBalance = (string) BigDecimal::of('50000.00')->minus(BigDecimal::of((string) $grossAmount))->toScale(2);
        $this->assertSame($expectedBalance, $wallet->fresh()->balance);
    }

    public function test_confirm_fails_with_402_when_wallet_balance_is_insufficient(): void
    {
        $master = $this->createMasterTenant();
        $this->seedInsuranceSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        // Deliberately no wallet top-up.

        Sanctum::actingAs($customer, ['*']);

        $tripStart = now()->addDays(10)->toDateString();
        $tripEnd = now()->addDays(17)->toDateString();

        $offer = $this->postJson('/api/insurance/search', [
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
        ])->json('data.offers.0');

        $bookingId = $this->postJson('/api/insurance/bookings', [
            'supplier_code' => $offer['supplier_code'],
            'external_id' => $offer['external_id'],
            'segment' => $offer['segments'][0],
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
            'passengers' => [['name' => 'Broke Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()]],
        ])->json('data.id');

        $this->confirmViaWallet("/api/insurance/bookings/{$bookingId}/confirm", $bookingId)->assertStatus(402);

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status, 'A failed payment must not advance the booking status.');
    }

    public function test_own_inventory_offer_holds_and_decrements_capacity(): void
    {
        $master = $this->createMasterTenant();
        $this->seedInsuranceSupplier($master->id);

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, '50000.00', WalletLedgerEntry::REF_TOPUP);

        Sanctum::actingAs($customer, ['*']);

        $tripStart = now()->addDays(10)->toDateString();
        $tripEnd = now()->addDays(17)->toDateString();

        $item = InsuranceInventoryItem::create([
            'tenant_id' => null,
            'title' => 'Thailand Travel Cover',
            'plan_name' => 'Standard',
            'provider_name' => 'Test Insurance Co.',
            'coverage_amount' => '1500000.00',
            'policy_term_days' => 15,
            'is_refundable' => true,
            'capacity' => 2,
            'net_price' => '1200.00',
        ]);

        $offers = $this->postJson('/api/insurance/search', [
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
        ])->json('data.offers');

        $ownOffer = collect($offers)->firstWhere('supplier_code', InsuranceInventoryItem::SUPPLIER_CODE);
        $this->assertNotNull($ownOffer, 'Own-inventory insurance offer should appear in search results.');
        $this->assertSame('inv-'.$item->id, $ownOffer['external_id']);

        $bookingId = $this->postJson('/api/insurance/bookings', [
            'supplier_code' => $ownOffer['supplier_code'],
            'external_id' => $ownOffer['external_id'],
            'segment' => $ownOffer['segments'][0],
            'destination' => 'Thailand',
            'trip_start_date' => $tripStart,
            'trip_end_date' => $tripEnd,
            'passengers' => [['name' => 'Own Inventory Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()]],
        ])->json('data.id');

        $booking = Booking::withoutTenantScope()->findOrFail($bookingId);
        $this->assertSame(Booking::STATUS_HELD, $booking->status);
        $this->assertSame(1, $item->fresh()->capacity, 'Holding one policy should decrement own-inventory capacity by one.');

        $this->confirmViaWallet("/api/insurance/bookings/{$bookingId}/confirm", $bookingId)->assertOk();
        $this->assertSame(Booking::STATUS_TICKETED, $booking->fresh()->status);
    }

    public function test_the_premium_follows_each_travellers_age_and_the_destination(): void
    {
        $master = $this->createMasterTenant();
        $this->seedInsuranceSupplier($master->id);
        $start = now()->addDays(10)->toDateString();
        $end = now()->addDays(17)->toDateString();
        $search = fn (string $dest, array $dobs) => $this->postJson('/api/insurance/search', [
            'destination' => $dest, 'trip_start_date' => $start, 'trip_end_date' => $end, 'traveller_dobs' => $dobs,
        ])->assertOk()->json('data');
        $cheapest = fn (array $d) => min(array_map(fn ($o) => (float) $o['gross_amount'], $d['offers']));

        $young = $search('Thailand', [now()->subYears(30)->toDateString()]);
        $senior = $search('Thailand', [now()->subYears(66)->toDateString()]);
        $this->assertSame([30], $young['traveller_ages']);
        $this->assertSame('Asia & rest of world', $young['region']);
        $this->assertGreaterThan($cheapest($young) * 2, $cheapest($senior));
        $usa = $search('United States', [now()->subYears(30)->toDateString()]);
        $this->assertSame('USA & Canada', $usa['region']);
        $this->assertSame(1, $usa['travellers']);
    }
    public function test_the_search_carries_the_kind_of_cover_and_the_home_country(): void
    {
        $master = $this->createMasterTenant();
        $this->seedInsuranceSupplier($master->id);
        $base = ['destination' => 'Thailand', 'trip_start_date' => now()->addDays(10)->toDateString(), 'trip_end_date' => now()->addDays(17)->toDateString(), 'traveller_dobs' => [now()->subYears(30)->toDateString()]];

        $plain = $this->postJson('/api/insurance/search', $base)->assertOk()->json('data');
        $this->assertSame('individual', $plain['plan_type']);
        $this->assertSame('India', $plain['origin_country']);

        $student = $this->postJson('/api/insurance/search', $base + ['plan_type' => 'student', 'origin_country' => 'India'])->assertOk()->json('data');
        $this->assertSame('student', $student['plan_type']);

        $this->postJson('/api/insurance/search', $base + ['plan_type' => 'business'])->assertStatus(422)->assertJsonValidationErrors('plan_type');
    }
}
