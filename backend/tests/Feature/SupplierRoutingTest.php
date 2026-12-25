<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Suppliers\Services\OfferMatcher;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\Support\FakeRoutingSupplier;
use Tests\Support\FakeSupplierA;
use Tests\Support\FakeSupplierB;
use Tests\TestCase;

/**
 * Multi-supplier routing: suppliers switched on per service with a
 * priority, airline rules, the same flight from several suppliers listed
 * once at the best price, booking with the winning supplier and falling
 * back to the next, and the admin page's API.
 */
class SupplierRoutingTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected $master;

    protected User $admin;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        FakeRoutingSupplier::reset();
        config([
            'suppliers.adapters.FAKEA' => FakeSupplierA::class,
            'suppliers.adapters.FAKEB' => FakeSupplierB::class,
        ]);

        $this->master = $this->createMasterTenant();
        foreach (['FAKEA' => 'Supplier A', 'FAKEB' => 'Supplier B'] as $code => $name) {
            $supplier = Supplier::create(['code' => $code, 'name' => $name, 'supported_modules' => ['flight'], 'adapter_class' => 'x']);
            TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['k' => 'v'], 'is_active' => true, 'priority_order' => 1]);
        }

        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        app(WalletService::class)->credit($this->walletFor($this->customer), '50000.00', WalletLedgerEntry::REF_TOPUP);

        // FAKEA and FAKEB both sell IndiGo 6E-201 at 06:00 (spelt differently).
        FakeRoutingSupplier::$flights['FAKEA'] = [['6E-201', '06:00', '4000.00'], ['6E-305', '09:00', '5000.00']];
        FakeRoutingSupplier::$flights['FAKEB'] = [['6E 0201', '06:00', '3800.00'], ['AI-101', '12:00', '6000.00']];
    }

    protected function search(?User $as = null, int $days = 10): array
    {
        Sanctum::actingAs($as ?? $this->customer, ['*']);
        $res = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => now()->addDays($days)->toDateString()]);
        $res->assertOk();
        $offers = $res->json('data.legs.0.offers');
        // Travellers see stand-in supplier codes (HideSupplierCodes); read them back as real codes here.
        if (($as ?? $this->customer)->role === User::ROLE_CUSTOMER) {
            foreach ($offers as &$o) {
                $this->assertTrue(\App\Support\Security\SupplierAlias::isAlias($o['supplier_code']));
                $o['supplier_code'] = \App\Support\Security\SupplierAlias::decode($o['supplier_code']);
            }
            unset($o);
        }

        return $offers;
    }

    protected function offerFor(array $offers, string $flight): ?array
    {
        foreach ($offers as $o) {
            if (OfferMatcher::flightNumber($o['flight_number']) === $flight) {
                return $o;
            }
        }

        return null;
    }

    protected function saveRouting(array $body): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->putJson('/api/admin/supplier-routing/flight', array_merge([
            'mode' => 'lowest_price', 'merge_duplicates' => true, 'fallback_enabled' => true, 'max_fallback_increase_pct' => 5, 'suppliers' => [],
        ], $body))->assertOk();
    }

    protected function hold(array $offer)
    {
        Sanctum::actingAs($this->customer, ['*']);

        return $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => now()->addDays(10)->toDateString(),
            'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao', 'gender' => 'female']],
        ]);
    }

    public function test_the_same_flight_from_two_suppliers_is_listed_once_at_the_lower_price(): void
    {
        $offers = $this->search();

        $this->assertCount(3, $offers, 'The shared 6E-201 is listed once.');
        $shared = $this->offerFor($offers, '6E201');
        $this->assertSame('FAKEB', $shared['supplier_code']);
        $this->assertEquals(3800, (float) $shared['gross_amount']);
        $this->assertSame(2, $shared['compared_suppliers']);
        $this->assertTrue($shared['is_best_price']);
        // The public never sees which suppliers were compared or their prices.
        $this->assertArrayNotHasKey('price_comparison', $shared);
        $this->assertSame('FAKEA', $this->offerFor($offers, '6E305')['supplier_code']);
        $this->assertSame('FAKEB', $this->offerFor($offers, 'AI101')['supplier_code']);

        // The admin sees every supplier's price and the saving.
        $adminShared = $this->offerFor($this->search($this->admin), '6E201');
        $this->assertSame(['FAKEB', 'FAKEA'], array_column($adminShared['price_comparison'], 'supplier_code'));
        $this->assertEquals(200, (float) $adminShared['price_saving']);
    }

    public function test_priority_mode_books_with_the_preferred_supplier_even_if_dearer(): void
    {
        $this->saveRouting(['mode' => 'priority', 'suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1],
            ['code' => 'FAKEB', 'is_enabled' => true, 'priority' => 2],
        ]]);

        $shared = $this->offerFor($this->search(), '6E201');
        $this->assertSame('FAKEA', $shared['supplier_code']);
        $this->assertEquals(4000, (float) $shared['gross_amount']);
        $this->assertFalse($shared['is_best_price']);
    }

    public function test_a_supplier_switched_off_for_a_service_is_not_asked(): void
    {
        $this->saveRouting(['suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1],
            ['code' => 'FAKEB', 'is_enabled' => false, 'priority' => 2],
        ]]);

        $offers = $this->search();
        $this->assertSame(['FAKEA'], array_values(array_unique(array_column($offers, 'supplier_code'))));
        $this->assertArrayNotHasKey('FAKEB.search', FakeRoutingSupplier::$calls);
    }

    public function test_airline_rules_pick_which_supplier_sells_which_airline(): void
    {
        // IndiGo (6E) only from A; B may sell anything but IndiGo.
        $this->saveRouting(['suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1, 'include_carriers' => ['6E']],
            ['code' => 'FAKEB', 'is_enabled' => true, 'priority' => 2, 'exclude_carriers' => ['6E']],
        ]]);

        $offers = $this->search();
        $this->assertSame('FAKEA', $this->offerFor($offers, '6E201')['supplier_code'], 'B is cheaper but may not sell 6E.');
        $this->assertSame('FAKEB', $this->offerFor($offers, 'AI101')['supplier_code']);
        $this->assertCount(3, $offers);
    }

    public function test_failover_asks_the_next_supplier_only_when_the_first_fails(): void
    {
        $this->saveRouting(['mode' => 'failover', 'suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1],
            ['code' => 'FAKEB', 'is_enabled' => true, 'priority' => 2],
        ]]);

        $offers = $this->search();
        $this->assertSame(['FAKEA'], array_values(array_unique(array_column($offers, 'supplier_code'))));
        $this->assertArrayNotHasKey('FAKEB.search', FakeRoutingSupplier::$calls);

        FakeRoutingSupplier::$fail['FAKEA'] = ['search' => true];
        $offers = $this->search(null, 11);
        $this->assertSame(['FAKEB'], array_values(array_unique(array_column($offers, 'supplier_code'))));
    }

    public function test_booking_goes_to_the_winning_supplier(): void
    {
        $shared = $this->offerFor($this->search(), '6E201');
        $res = $this->hold($shared)->assertCreated();

        $booking = Booking::withoutTenantScope()->find($res->json('data.id'));
        $this->assertSame('FAKEB', $booking->supplier_code);
        $this->assertStringStartsWith('FAKEB-REF', $booking->supplier_booking_ref);
        $this->assertSame(['FAKEB', 'FAKEA'], array_column($booking->metadata['supplier_routing']['comparison'], 'supplier_code'));
        $this->assertArrayNotHasKey('fell_back_from', $booking->metadata['supplier_routing']);
    }

    public function test_booking_falls_back_to_the_next_supplier_when_the_cheapest_cannot_sell(): void
    {
        FakeRoutingSupplier::$flights['FAKEA'][0][2] = '3950.00'; // within 5% of 3,800
        $shared = $this->offerFor($this->search(), '6E201');
        $this->assertSame('FAKEB', $shared['supplier_code']);

        FakeRoutingSupplier::$fail['FAKEB'] = ['price' => true];
        $res = $this->hold($shared)->assertCreated();

        $booking = Booking::withoutTenantScope()->find($res->json('data.id'));
        $this->assertSame('FAKEA', $booking->supplier_code);
        $this->assertEquals(3950, (float) $booking->supplier_net_amount);
        $this->assertSame('FAKEB', $booking->metadata['supplier_routing']['fell_back_from']);
        $this->assertSame('FAKEA', $booking->metadata['leg_supplier_refs'][0]['supplier_code']);

        // Ticketing goes to the supplier that holds it.
        Sanctum::actingAs($this->customer, ['*']);
        $this->confirmViaWallet('/api/flights/bookings/'.$booking->id.'/confirm', $booking->id)->assertOk();
        $this->assertSame(1, FakeRoutingSupplier::$calls['FAKEA.confirm'] ?? 0);
        $this->assertArrayNotHasKey('FAKEB.confirm', FakeRoutingSupplier::$calls);
    }

    public function test_no_fallback_to_a_supplier_dearer_than_the_allowed_increase(): void
    {
        $shared = $this->offerFor($this->search(), '6E201'); // B 3,800 vs A 4,000 (+5.3%)
        FakeRoutingSupplier::$fail['FAKEB'] = ['price' => true];

        $this->hold($shared)->assertStatus(502);
        $this->assertArrayNotHasKey('FAKEA.price', FakeRoutingSupplier::$calls);

        // Allow up to 6% and it goes through with A.
        $this->saveRouting(['max_fallback_increase_pct' => 6]);
        $shared = $this->offerFor($this->search(), '6E201');
        $res = $this->hold($shared)->assertCreated();
        $this->assertSame('FAKEA', Booking::withoutTenantScope()->find($res->json('data.id'))->supplier_code);
    }

    public function test_fallback_can_be_switched_off(): void
    {
        $this->saveRouting(['fallback_enabled' => false, 'max_fallback_increase_pct' => 10]);
        $shared = $this->offerFor($this->search(), '6E201');
        FakeRoutingSupplier::$fail['FAKEB'] = ['price' => true];

        $this->hold($shared)->assertStatus(502);
    }

    public function test_a_failed_hold_moves_to_a_supplier_that_is_not_dearer(): void
    {
        // Priority picks A at 4,000; B sells the same flight at 3,800.
        $this->saveRouting(['mode' => 'priority', 'suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1],
            ['code' => 'FAKEB', 'is_enabled' => true, 'priority' => 2],
        ]]);
        $shared = $this->offerFor($this->search(), '6E201');
        $this->assertSame('FAKEA', $shared['supplier_code']);

        FakeRoutingSupplier::$fail['FAKEA'] = ['hold' => true];
        $res = $this->hold($shared)->assertCreated();

        $booking = Booking::withoutTenantScope()->find($res->json('data.id'));
        $this->assertSame('FAKEB', $booking->supplier_code);
        $this->assertStringStartsWith('FAKEB-REF', $booking->supplier_booking_ref);
        $this->assertEquals(4000, (float) $booking->gross_amount, 'The customer keeps the price they were quoted.');
        $this->assertSame('FAKEA', $booking->metadata['supplier_routing']['fell_back_from']);
    }

    public function test_merging_can_be_switched_off(): void
    {
        $this->saveRouting(['merge_duplicates' => false]);

        $this->assertCount(4, $this->search());
    }

    public function test_admin_page_lists_suppliers_per_service_stats_and_recommendations(): void
    {
        foreach (range(10, 15) as $days) {
            $this->search(null, $days);
        }

        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->getJson('/api/admin/supplier-routing')->assertOk();
        $flight = collect($res->json('data.modules'))->firstWhere('module', 'flight');
        $this->assertSame('lowest_price', $flight['mode']);
        $this->assertTrue($flight['is_default']);
        $byCode = collect($flight['suppliers'])->keyBy('code');
        $this->assertSame('live', $byCode['FAKEA']['status']);
        $this->assertSame(6, $byCode['FAKEB']['stats']['searches']);
        $this->assertSame(6, $byCode['FAKEB']['stats']['wins']);
        $this->assertEquals(100.0, $byCode['FAKEB']['stats']['win_rate']);
        $this->assertSame(0, $byCode['FAKEA']['stats']['wins']);
        // Contracted suppliers still waiting for API docs are shown as such.
        $this->assertSame('waiting_for_api', $byCode['AKBAR']['status']);
        $this->assertSame('waiting_for_api', $byCode['RIYA']['status']);
        $hotel = collect($res->json('data.modules'))->firstWhere('module', 'hotel');
        $this->assertContains('OYO', array_column($hotel['suppliers'], 'code'));

        $rec = collect($res->json('data.recommendations'))->firstWhere('carrier', '6E');
        $this->assertSame('FAKEB', $rec['supplier_code']);
        $this->assertSame(6, $rec['compared']);
        $this->assertStringContainsString('Supplier B was cheapest for airline 6E in 6 of 6', $rec['text']);

        // Saved routing is read back, and the change history records it.
        $this->saveRouting(['mode' => 'priority', 'suppliers' => [['code' => 'FAKEB', 'is_enabled' => false, 'priority' => 3, 'include_carriers' => ['AI', ' ', 'AI']]]]);
        $flight = collect($this->getJson('/api/admin/supplier-routing')->json('data.modules'))->firstWhere('module', 'flight');
        $b = collect($flight['suppliers'])->firstWhere('code', 'FAKEB');
        $this->assertFalse($b['is_enabled']);
        $this->assertSame(['AI'], $b['include_carriers']);
        $this->assertSame('priority', $flight['mode']);
        $this->assertTrue(DB::table('admin_audit_logs')->where('subject_type', 'SupplierRoutingPolicy')->exists());

        // Reset: back to the default.
        $this->deleteJson('/api/admin/supplier-routing/flight')->assertOk()->assertJsonPath('data.is_default', true);
    }

    public function test_live_price_comparison_shows_every_supplier_for_each_flight(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $res = $this->postJson('/api/admin/supplier-routing/compare', [
            'module' => 'flight', 'origin' => 'DEL', 'destination' => 'BOM', 'date' => now()->addDays(5)->toDateString(),
        ])->assertOk();

        $this->assertSame(3, $res->json('data.products'));
        $this->assertSame(1, $res->json('data.shared_products'));
        $first = $res->json('data.groups.0');
        $this->assertSame(['FAKEB', 'FAKEA'], array_column($first['suppliers'], 'supplier_code'));
        $this->assertSame('FAKEB', $first['cheapest_supplier']);
        $this->assertEquals(200, (float) $first['saving']);
        $summary = collect($res->json('data.summary'))->keyBy('supplier_code');
        $this->assertSame(1, $summary['FAKEB']['cheapest']);
        $this->assertSame(1, $summary['FAKEA']['only_here']);
    }

    public function test_only_supplier_admins_can_see_or_change_routing(): void
    {
        $agentTenant = $this->createChildTenant($this->master, \App\Domains\Tenancy\Models\Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($agentTenant, User::ROLE_AGENT), ['*']);
        $this->getJson('/api/admin/supplier-routing')->assertForbidden();
        $this->putJson('/api/admin/supplier-routing/flight', [])->assertForbidden();

        Sanctum::actingAs($this->customer, ['*']);
        $this->getJson('/api/admin/supplier-routing')->assertForbidden();
    }

    public function test_a_partner_inherits_the_master_routing_until_it_sets_its_own(): void
    {
        $this->saveRouting(['mode' => 'priority', 'suppliers' => [
            ['code' => 'FAKEA', 'is_enabled' => true, 'priority' => 1],
            ['code' => 'FAKEB', 'is_enabled' => true, 'priority' => 2],
        ]]);
        $wl = $this->createChildTenant($this->master, \App\Domains\Tenancy\Models\Tenant::TYPE_WHITE_LABEL);
        $partnerAdmin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);

        Sanctum::actingAs($partnerAdmin, ['*']);
        $flight = collect($this->getJson('/api/admin/supplier-routing')->assertOk()->json('data.modules'))->firstWhere('module', 'flight');
        $this->assertTrue($flight['inherited']);
        $this->assertSame('priority', $flight['mode']);

        $this->putJson('/api/admin/supplier-routing/flight', [
            'mode' => 'lowest_price', 'merge_duplicates' => true, 'fallback_enabled' => true, 'max_fallback_increase_pct' => 0, 'suppliers' => [],
        ])->assertOk()->assertJsonPath('data.inherited', false)->assertJsonPath('data.mode', 'lowest_price');

        $partnerCustomer = $this->createUserForTenant($wl, User::ROLE_CUSTOMER);
        $this->assertSame('FAKEB', $this->offerFor($this->search($partnerCustomer), '6E201')['supplier_code']);
        // The master's own customers still get priority routing.
        $this->assertSame('FAKEA', $this->offerFor($this->search(null, 12), '6E201')['supplier_code']);
    }

    public function test_suppliers_waiting_for_api_docs_are_never_asked(): void
    {
        $akbar = Supplier::query()->where('code', 'AKBAR')->firstOrFail();
        TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $akbar->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);

        $this->assertCount(3, $this->search());
        $this->assertSame(0, (int) DB::table('supplier_price_stats')->where('supplier_code', 'AKBAR')->sum('errors'));
    }

    public function test_demo_second_hotel_supplier_is_merged_into_one_list_and_booked_at_the_cheaper(): void
    {
        foreach ([
            ['MOCKHOTEL', \App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter::class],
            ['MOCKHOTEL2', \App\Domains\Suppliers\Adapters\MockHotelSupplierBAdapter::class],
        ] as [$code, $class]) {
            $s = Supplier::create(['code' => $code, 'name' => $code, 'supported_modules' => ['hotel'], 'adapter_class' => $class]);
            TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['k' => 'v'], 'is_active' => true, 'priority_order' => 1]);
        }
        $checkIn = now()->addDays(20)->toDateString();
        $checkOut = now()->addDays(22)->toDateString();

        $request = new \App\Domains\Suppliers\DTOs\SearchRequest(module: 'hotel', origin: 'Goa', destination: null, departureDate: $checkIn, returnDate: $checkOut);
        $a = app(\App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter::class)->searchAvailability($request, []);
        $b = app(\App\Domains\Suppliers\Adapters\MockHotelSupplierBAdapter::class)->searchAvailability($request, []);

        Sanctum::actingAs($this->customer, ['*']);
        $offers = $this->postJson('/api/hotels/search', ['city' => 'Goa', 'check_in_date' => $checkIn, 'check_out_date' => $checkOut])->assertOk()->json('data');
        $offers = $offers['offers'] ?? $offers;

        $keys = array_map(fn ($o) => OfferMatcher::key('hotel', $o), $offers);
        $this->assertCount(count(array_unique($keys)), $keys, 'Each hotel room is listed once.');
        $this->assertLessThan(count($a) + count($b), count($offers));
        $merged = array_values(array_filter($offers, fn ($o) => ($o['compared_suppliers'] ?? 1) > 1));
        $this->assertNotEmpty($merged);
        $this->assertContains(\App\Support\Security\SupplierAlias::encode('MOCKHOTEL2'), array_column($offers, 'supplier_code'));

        $pick = $merged[0];
        $res = $this->postJson('/api/hotels/bookings', [
            'supplier_code' => $pick['supplier_code'], 'external_id' => $pick['external_id'], 'segment' => $pick['segments'][0] ?? [],
            'check_in_date' => $checkIn, 'check_out_date' => $checkOut,
            'guests' => [['name' => 'Asha Rao', 'age' => 30]],
        ]);
        $res->assertCreated();
        $booking = Booking::withoutTenantScope()->find($res->json('data.id'));
        $this->assertSame(\App\Support\Security\SupplierAlias::decode($pick['supplier_code']), $booking->supplier_code);
        $this->assertCount(2, $booking->metadata['supplier_routing']['comparison']);
    }

    public function test_offer_matcher_treats_differently_spelt_products_as_the_same(): void
    {
        $this->assertSame('6E201', OfferMatcher::flightNumber('6E-0201'));
        $this->assertSame('6E201', OfferMatcher::flightNumber('6e 201'));
        $this->assertSame('AI101', OfferMatcher::flightNumber('AI101'));
        $this->assertSame('6E', OfferMatcher::carrierCode(['flight_number' => '6E 201']));

        $hotel = fn ($name, $room = 'Deluxe Room') => OfferMatcher::key('hotel', [
            'carrier_or_provider' => $name, 'fare_basis' => $room, 'meal_plan' => 'Breakfast', 'nights' => 2, 'star_rating' => 4,
            'segments' => [['origin' => 'Goa']],
        ]);
        $this->assertSame($hotel('The Grand Palm Hotel, Goa'), $hotel('Grand Palm'));
        $this->assertNotSame($hotel('Grand Palm'), $hotel('Grand Palm', 'Suite'));
        $this->assertSame(
            OfferMatcher::key('hotel', ['carrier_or_provider' => 'A', 'raw' => ['match_key' => 'GIATA-1'], 'fare_basis' => 'Std']),
            OfferMatcher::key('hotel', ['carrier_or_provider' => 'B totally different', 'raw' => ['match_key' => 'giata 1'], 'fare_basis' => 'STD']),
        );
    }
}
