<?php

namespace Tests\Feature;

use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\TBOFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\TripJackSupplierAdapter;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Travellers\Models\AirlineNameRule;
use App\Domains\Travellers\Services\SingleNameService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Owner's ask of 31 Dec 2026: what Akbar Travels and TripJack get for a passport
 * with only one name must follow the booked airline's rule (FNU, LNU, MR or the name
 * twice), airline by airline.
 *
 *  - Every supplier (TripJack, Akbar Travels once its adapter is built, TBO, test
 *    suppliers) gets its passengers from the flight hold, one hold per flight, with the
 *    names already in that flight's airline format. Checked with a supplier that keeps
 *    what it was sent, on a round trip with a different airline each way.
 *  - TripJack puts those names in fN / lN unchanged.
 *  - TBO puts them in FirstName / LastName unchanged.
 */
class SingleNameSuppliersTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    public function test_each_flight_hold_gets_its_own_airlines_format(): void
    {
        CapturingFlightAdapter::$holds = [];
        config(['suppliers.adapters.MOCKAIR' => CapturingFlightAdapter::class]);
        $master = $this->createMasterTenant();
        $sup = Supplier::create(['code' => 'MOCKAIR', 'name' => 'MOCKAIR', 'supported_modules' => ['flight'], 'adapter_class' => CapturingFlightAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $sup->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $go = now()->addDays(20)->toDateString();
        $back = now()->addDays(25)->toDateString();
        $legs = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $go, 'return_date' => $back, 'trip_type' => 'round_trip', 'adults' => 2])
            ->assertOk()->json('data.legs');
        $names = app(SingleNameService::class);
        $out = $legs[0]['offers'][0];
        $codeOut = $names->airlineOf($out['segments']);
        $ret = collect($legs[1]['offers'])->first(fn ($o) => $names->airlineOf($o['segments']) !== $codeOut);
        $this->assertNotNull($ret, 'a return flight on another airline');
        $codeBack = $names->airlineOf($ret['segments']);

        // Onward airline wants the name twice; return airline wants LNU / FNU; title for no first name onward.
        AirlineNameRule::query()->create(['airline_code' => $codeOut, 'airline_name' => 'Onward Air', 'no_surname_rule' => 'repeat', 'no_first_name_rule' => 'title_first']);
        AirlineNameRule::query()->create(['airline_code' => $codeBack, 'airline_name' => 'Return Air', 'no_surname_rule' => 'lnu_last', 'no_first_name_rule' => 'fnu_first']);
        $names->forget();

        $this->postJson('/api/flights/bookings', [
            'legs' => [
                ['supplier_code' => $out['supplier_code'], 'external_id' => $out['external_id'], 'segments' => $out['segments']],
                ['supplier_code' => $ret['supplier_code'], 'external_id' => $ret['external_id'], 'segments' => $ret['segments']],
            ],
            'travel_date' => $go, 'travel_date_end' => $back,
            'passengers' => [
                ['title' => 'Mr', 'first_name' => 'Ranveer', 'last_name' => 'Ranveer', 'name_case' => 'no_surname', 'passport_name' => 'Ranveer'],
                ['title' => 'Mrs', 'first_name' => 'FNU', 'last_name' => 'Iyer', 'name_case' => 'no_first_name', 'passport_name' => 'Iyer'],
            ],
        ])->assertCreated()->assertJsonPath('data.metadata.single_name_legs.1.names.0', 'Ranveer / LNU');

        $this->assertCount(2, CapturingFlightAdapter::$holds, 'one supplier hold per flight');
        $sent = fn (int $leg, int $pax) => [CapturingFlightAdapter::$holds[$leg][$pax]['first_name'], CapturingFlightAdapter::$holds[$leg][$pax]['last_name']];
        $this->assertSame(['Ranveer', 'Ranveer'], $sent(0, 0), 'onward airline: the name twice');
        $this->assertSame(['MRS', 'Iyer'], $sent(0, 1), 'onward airline: title as first name');
        $this->assertSame(['Ranveer', 'LNU'], $sent(1, 0), 'return airline: LNU as last name');
        $this->assertSame(['FNU', 'Iyer'], $sent(1, 1), 'return airline: FNU as first name');
    }

    public function test_tripjack_books_the_airline_format_unchanged(): void
    {
        config(['suppliers.tripjack.poll_seconds' => 0, 'suppliers.tripjack.poll_attempts' => 1]);
        Http::preventStrayRequests();
        $creds = ['api_key' => 'test-key', 'environment' => 'test', 'booking_email' => 'bookings@example.com', 'booking_phone' => '+919000000001', 'pay_user_id' => '617306'];
        $review = ['status' => ['success' => true], 'bookingId' => 'TJS200', 'conditions' => ['st' => 900, 'isBA' => false],
            'tripInfos' => [['totalPriceList' => [['fd' => ['ADULT' => ['rT' => 1]]]]]],
            'totalPriceInfo' => ['totalFareDetail' => ['fC' => ['TF' => 9000], 'afC' => ['TAF' => []]]]];
        Http::fake([
            'apitest.tripjack.com/fms/v1/review' => Http::response($review),
            'apitest.tripjack.com/oms/v1/air/book/fare-validate' => Http::response($review),
            'apitest.tripjack.com/oms/v1/air/book' => Http::response(['status' => ['success' => true], 'bookingId' => 'TJS200']),
            // Not booked yet when confirm first looks, ticketed after the paid Book.
            'apitest.tripjack.com/oms/v1/booking-details' => Http::sequence()
                ->push(['status' => ['success' => false], 'errors' => [['message' => 'not found']]], 400)
                ->whenEmpty(Http::response(['status' => ['success' => true], 'order' => ['status' => 'SUCCESS', 'amount' => 9000],
                    'itemInfos' => ['AIR' => ['travellerInfos' => [['ticketNumberDetails' => ['MAA-SIN' => '1111111111']]]]]])),
        ]);

        // Thai Airways (seeded rule): no surname -> name / LNU, no first name -> FNU / name.
        $pax = app(SingleNameService::class)->forLeg([
            ['title' => 'Ms', 'first_name' => 'Kavya', 'last_name' => 'Kavya', 'passenger_type' => 'adult', 'name_case' => 'no_surname', 'passport_name' => 'Kavya'],
            ['title' => 'Mr', 'first_name' => 'x', 'last_name' => 'Murugan', 'passenger_type' => 'adult', 'name_case' => 'no_first_name'],
            ['title' => 'Mr', 'first_name' => 'Ravi', 'last_name' => 'Rao', 'passenger_type' => 'adult'],
        ], [['flight_number' => 'TG 316']]);
        $adapter = new TripJackSupplierAdapter;
        $hold = $adapter->holdBooking('fl~PTG', $pax, $creds);
        $adapter->confirmBooking($hold->supplierBookingRef, $creds);

        $book = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/oms/v1/air/book'))->first()[0];
        $travellers = $book['travellerInfo'];
        $this->assertSame(['Kavya', 'LNU'], [$travellers[0]['fN'], $travellers[0]['lN']]);
        $this->assertSame(['FNU', 'Murugan'], [$travellers[1]['fN'], $travellers[1]['lN']]);
        $this->assertSame(['Ravi', 'Rao'], [$travellers[2]['fN'], $travellers[2]['lN']], 'ordinary names untouched');
    }

    public function test_tbo_books_the_airline_format_unchanged(): void
    {
        // British Airways (seeded rule): the title as first name.
        $pax = app(SingleNameService::class)->forLeg([
            ['title' => 'Mr', 'first_name' => 'Arun', 'last_name' => 'Arun', 'name_case' => 'no_surname', 'passport_name' => 'Arun', 'gender' => 'male'],
        ], [['flight_number' => 'BA 138']]);
        $mapped = (fn (array $p) => $this->toTboPassenger($p))->call(new TBOFlightSupplierAdapter, $pax[0]);
        $this->assertSame(['MR', 'Arun'], [$mapped['FirstName'], $mapped['LastName']]);
    }

    public function test_akbar_travels_has_no_live_connection_yet(): void
    {
        // The Akbar Travels adapter waits for their API documents; when it is built it gets
        // the same per-flight passengers as every other supplier (first test above).
        $this->expectException(\App\Domains\Suppliers\Exceptions\SupplierException::class);
        (new \App\Domains\Suppliers\Adapters\AkbarTravelsFlightSupplierAdapter)->holdBooking('x', [['first_name' => 'FNU', 'last_name' => 'Ranveer']], []);
    }
}

/** A test flight supplier that keeps the passengers each hold was sent. */
class CapturingFlightAdapter extends MockFlightSupplierAdapter
{
    /** @var array<int, array<int, array<string, mixed>>> */
    public static array $holds = [];

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        self::$holds[] = $passengers;

        return parent::holdBooking($externalId, $passengers, $credentials);
    }
}
