<?php

namespace Tests\Feature;

use App\Domains\Automation\Services\AutoTicketingService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\SupplierRoute;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * December 2026 supplier-balance audit: everything that could make us pay a
 * supplier (from our prepaid TBO / TripJack / Akbar balances) more than the
 * customer paid, or book something the customer did not pay for, by editing
 * requests in the browser or replaying them. One test per attack.
 */
class SupplierBalanceProtectionTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        app(WalletService::class)->credit($this->walletFor($this->customer), '200000.00', WalletLedgerEntry::REF_TOPUP);
        Sanctum::actingAs($this->customer, ['*']);
        RiseAirAdapter::$cancelled = [];
    }

    protected function connect(string $code, array $modules, string $adapter, bool $active = true, ?int $tenantId = null): Supplier
    {
        $supplier = Supplier::query()->firstOrCreate(['code' => $code], ['name' => $code, 'supported_modules' => $modules, 'adapter_class' => $adapter]);
        TenantSupplierConfig::create([
            'tenant_id' => $tenantId ?? $this->master->id, 'supplier_id' => $supplier->id,
            'credentials_encrypted' => ['api_key' => 'secret-key-123'], 'is_active' => $active, 'priority_order' => 1,
        ]);

        return $supplier;
    }

    protected function flightOffer(string $date): array
    {
        $offers = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $date])
            ->assertOk()->json('data.legs.0.offers');
        $this->assertNotEmpty($offers);

        return $offers[0];
    }

    protected function flightHold(array $offer, string $date, ?array $segments = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $segments ?? $offer['segments']]],
            'travel_date' => $date,
            'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao', 'gender' => 'female']],
        ]);
    }

    public function test_an_offer_that_no_search_returned_is_refused(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();

        $this->flightHold(['supplier_code' => 'MOCKAIR', 'external_id' => 'MADE-UP-123', 'segments' => [['origin' => 'DEL', 'destination' => 'BOM']]], $date)
            ->assertStatus(409);
        $this->assertSame(0, Booking::withoutTenantScope()->count());
    }

    public function test_a_switched_off_supplier_cannot_be_booked_even_with_a_real_offer(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        // Admin switches the supplier off (as on live for the demo suppliers).
        TenantSupplierConfig::query()->update(['is_active' => false]);

        $this->flightHold($offer, $date)->assertStatus(409);
        $this->assertSame(0, Booking::withoutTenantScope()->whereNotNull('supplier_booking_ref')->count());
    }

    public function test_a_supplier_switched_off_in_supplier_routing_cannot_be_booked(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        SupplierRoute::create(['tenant_id' => $this->master->id, 'module' => 'flight', 'supplier_code' => 'MOCKAIR', 'is_enabled' => false, 'priority' => 1]);
        app(\App\Domains\Suppliers\Services\SupplierRoutingService::class)->bumpVersion();

        $this->flightHold($offer, $date)->assertStatus(409);
    }

    public function test_a_flight_offer_cannot_be_booked_through_another_service(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        // Same genuine flight offer sent to the hotel booking endpoint, with
        // a made-up 5-star hotel for the voucher.
        $this->postJson('/api/hotels/bookings', [
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'],
            'check_in_date' => $date, 'check_out_date' => now()->addDays(11)->toDateString(),
            'guests' => [['name' => 'Asha Rao', 'age' => 30]],
            'segment' => ['carrier_or_provider' => 'Taj Palace', 'star_rating' => 5],
        ])->assertStatus(409);
        $this->assertSame(0, Booking::withoutTenantScope()->count());
    }

    public function test_editing_the_airline_in_the_request_does_not_change_the_margin_or_the_ticket(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);
        $airline = $offer['segments'][0]['carrier_or_provider'];

        // 20% margin on this airline only.
        MarkupRule::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'module' => 'flight', 'rule_type' => 'percentage',
            'config' => ['percentage' => 20], 'applies_to_role' => 'b2c', 'product_codes' => $airline]);

        $genuine = $this->flightHold($offer, $date)->assertCreated();

        $forged = $offer['segments'];
        $forged[0]['carrier_or_provider'] = 'Cheap Air';
        $forged[0]['origin'] = 'XXX';
        $forged[0]['flight_number'] = 'ZZ-1';
        $tampered = $this->flightHold($offer, $date, $forged)->assertCreated();

        $this->assertSame($genuine->json('data.gross_amount'), $tampered->json('data.gross_amount'));
        $booking = Booking::withoutTenantScope()->with('segments')->find($tampered->json('data.id'));
        $this->assertSame($airline, $booking->segments->first()->carrier_or_provider);
        $this->assertSame('DEL', $booking->segments->first()->origin);
    }

    public function test_the_travel_date_must_be_the_searched_date(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        $this->flightHold($offer, now()->addDays(40)->toDateString())->assertStatus(422);
    }

    public function test_hotel_voucher_details_and_dates_come_from_the_supplier(): void
    {
        $this->connect('MOCKHOTEL', ['hotel'], \App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter::class);
        $in = now()->addDays(10)->toDateString();
        $out = now()->addDays(11)->toDateString();
        $offer = $this->postJson('/api/hotels/search', ['city' => 'Goa', 'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => 1])
            ->assertOk()->json('data.offers.0');

        $body = fn (array $over) => array_merge([
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'],
            'segment' => array_merge($offer['segments'][0], ['carrier_or_provider' => 'Taj Palace', 'star_rating' => 5]),
            'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => [['name' => 'Asha Rao', 'age' => 30]],
        ], $over);

        // One night searched, seven nights asked for at the one-night price.
        $this->postJson('/api/hotels/bookings', $body(['check_out_date' => now()->addDays(17)->toDateString()]))->assertStatus(422);
        // Priced for one guest, four sent.
        $this->postJson('/api/hotels/bookings', $body(['guests' => array_fill(0, 4, ['name' => 'Guest X', 'age' => 30])]))->assertStatus(422);

        $id = $this->postJson('/api/hotels/bookings', $body([]))->assertCreated()->json('data.id');
        $booking = Booking::withoutTenantScope()->find($id);
        $this->assertSame($offer['carrier_or_provider'], $booking->metadata['hotel_name']);
        $this->assertNotSame('Taj Palace', $booking->metadata['hotel_name']);
    }

    public function test_insurance_cannot_add_travellers_or_days_after_pricing(): void
    {
        $this->connect('MOCKINSURANCE', ['insurance'], \App\Domains\Suppliers\Adapters\MockInsuranceSupplierAdapter::class);
        $start = now()->addDays(10)->toDateString();
        $end = now()->addDays(12)->toDateString();
        $offer = $this->postJson('/api/insurance/search', ['destination' => 'Thailand', 'trip_start_date' => $start, 'trip_end_date' => $end, 'travellers' => 1])
            ->assertOk()->json('data.offers.0');
        $pax = fn (int $n) => array_fill(0, $n, ['name' => 'Asha Rao', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()]);
        $body = fn (array $over) => array_merge([
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
            'destination' => 'Thailand', 'trip_start_date' => $start, 'trip_end_date' => $end, 'passengers' => $pax(1),
        ], $over);

        $this->postJson('/api/insurance/bookings', $body(['passengers' => $pax(6)]))->assertStatus(422);
        $this->postJson('/api/insurance/bookings', $body(['trip_end_date' => now()->addDays(60)->toDateString()]))->assertStatus(422);
        $this->postJson('/api/insurance/bookings', $body([]))->assertCreated();
    }

    public function test_a_hold_the_supplier_prices_higher_is_released_and_refused(): void
    {
        config(['suppliers.adapters.RISEAIR' => RiseAirAdapter::class]);
        $this->connect('RISEAIR', ['flight'], RiseAirAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        $res = $this->flightHold($offer, $date)->assertStatus(409);
        $this->assertStringContainsString('fare changed', $res->json('message'));
        $this->assertSame(['RISE-PNR'], RiseAirAdapter::$cancelled, 'the over-priced supplier hold must be released');
        $this->assertSame(0, Booking::withoutTenantScope()->where('status', Booking::STATUS_HELD)->count());
    }

    public function test_supplier_error_details_never_reach_the_customer(): void
    {
        config(['suppliers.adapters.RISEAIR' => RiseAirAdapter::class]);
        $this->connect('RISEAIR', ['flight'], RiseAirAdapter::class);
        RiseAirAdapter::$failHold = true;
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);

        $res = $this->flightHold($offer, $date)->assertStatus(502);
        $this->assertStringNotContainsString('internal.supplier', $res->getContent());
        $this->assertStringNotContainsString('TokenId', $res->getContent());
        RiseAirAdapter::$failHold = false;
    }

    public function test_the_auto_ticketing_robot_never_tickets_an_unpaid_booking(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $id = $this->flightHold($this->flightOffer($date), $date)->assertCreated()->json('data.id');

        // Reached 'confirmed' without any money (any bug or manual slip).
        Booking::withoutTenantScope()->whereKey($id)->update(['status' => Booking::STATUS_CONFIRMED, 'updated_at' => now()->subHour()]);
        app(SettingsService::class)->put('automation', ['auto_ticketing' => ['enabled' => true, 'retry_minutes' => [0], 'stuck_after_minutes' => 1]]);
        $robot = app(AutoTicketingService::class);
        $robot->run(now()->addMinutes(5));
        $robot->run(now()->addMinutes(10));

        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($id)->status);

        // Paid only in part: still not ticketed.
        $b = Booking::withoutTenantScope()->find($id);
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $id, 'tenant_id' => $b->tenant_id, 'gateway' => 'razorpay',
            'amount' => '100.00', 'currency' => 'INR', 'status' => PaymentTransaction::STATUS_SUCCESS, 'gateway_payment_id' => 'pay_x', 'method' => 'card']);
        $robot->run(now()->addMinutes(15));
        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($id)->status);

        // Paid in full: the robot tickets it.
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $id, 'tenant_id' => $b->tenant_id, 'gateway' => 'razorpay',
            'amount' => (string) $b->recalculateTotal(), 'currency' => 'INR', 'status' => PaymentTransaction::STATUS_SUCCESS, 'gateway_payment_id' => 'pay_y', 'method' => 'card']);
        $robot->run(now()->addMinutes(20));
        $robot->run(now()->addMinutes(25));
        $this->assertSame(Booking::STATUS_TICKETED, Booking::withoutTenantScope()->find($id)->status);
    }

    public function test_test_mode_gateway_keys_cannot_confirm_bookings_on_the_live_server(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $id = $this->flightHold($this->flightOffer($date), $date)->assertCreated()->json('data.id');
        $this->postJson("/api/flights/bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();

        $gw = PaymentGatewayConfig::query()->create(['tenant_id' => $this->master->id, 'gateway' => 'razorpay', 'is_active' => true,
            'credentials_encrypted' => ['key_id' => 'rzp_test_abc', 'key_secret' => 'shh']]);
        config(['security.allow_simulated_payments' => false]);
        $this->app['env'] = 'production';

        $this->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])
            ->assertStatus(402)->assertJsonPath('message', 'Online payment is not available right now. Please try again later or contact support.');
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $id)->first();
        $txn->update(['gateway' => 'razorpay', 'gateway_order_id' => 'order_1', 'gateway_config_id' => $gw->id]);
        $this->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'x'])
            ->assertStatus(402)->assertJsonPath('message', 'Online payment is not available right now. Please try again later or contact support.');
        $this->assertSame(Booking::STATUS_HELD, Booking::withoutTenantScope()->find($id)->status);
        // Refused because the keys are test keys (not for a missing gateway).
        $this->assertTrue(\App\Domains\Audit\Models\AuditLog::query()->where('action', 'test_keys_blocked')->exists());
        $this->app['env'] = 'testing';
    }

    public function test_holds_are_capped_per_login_and_per_guest_address(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $date = now()->addDays(10)->toDateString();
        $offer = $this->flightOffer($date);
        // Pin the shipped defaults: a CI .env may lift the caps for its
        // browser booking tour.
        config(['security.hold_limits' => ['customer' => ['open' => 3, 'per_hour' => 10], 'business' => ['open' => 25, 'per_hour' => 120], 'guest_per_hour' => 6]]);
        $open = (int) config('security.hold_limits.customer.open');

        for ($i = 0; $i < $open; $i++) {
            $this->flightHold($offer, $date)->assertCreated();
        }
        $this->flightHold($offer, $date)->assertStatus(429);
        $this->assertSame($open, Booking::withoutTenantScope()->count());
    }

    public function test_every_hold_route_is_capped(): void
    {
        $holds = collect(Route::getRoutes()->getRoutes())->filter(function ($r) {
            $action = $r->getActionName();

            return in_array('POST', $r->methods(), true)
                && (str_ends_with($action, '@hold') || str_ends_with($action, '@guestHold'));
        });
        $this->assertGreaterThanOrEqual(10, $holds->count());
        foreach ($holds as $r) {
            $this->assertContains('hold.limit', $r->gatherMiddleware(), $r->uri().' must use the hold.limit middleware');
        }
    }

    public function test_supplier_and_gateway_keys_never_serialise(): void
    {
        $this->connect('MOCKAIR', ['flight'], MockFlightSupplierAdapter::class);
        $config = TenantSupplierConfig::query()->first();
        $this->assertArrayNotHasKey('credentials_encrypted', $config->toArray());
        $this->assertStringNotContainsString('secret-key-123', json_encode($config->load('supplier')));
    }
}

/** Test supplier: holds for more than it quoted, or fails with internal detail. */
class RiseAirAdapter extends MockFlightSupplierAdapter
{
    public static array $cancelled = [];

    public static bool $failHold = false;

    public function code(): string
    {
        return 'RISEAIR';
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        return new FareRuleResult(isStillAvailable: true, confirmedNetAmount: '5000.00', isRefundable: true);
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        if (self::$failHold) {
            throw new SupplierException('RISEAIR', 'Request to https://internal.supplier/api failed: TokenId=abc123 invalid');
        }

        return new BookingHoldResult(supplierBookingRef: 'RISE-PNR', holdExpiresAt: new \DateTimeImmutable('+30 minutes'), netAmount: '7400.00');
    }

    public function cancelBooking(string $supplierBookingRef, array $credentials): bool
    {
        self::$cancelled[] = $supplierBookingRef;

        return true;
    }
}
