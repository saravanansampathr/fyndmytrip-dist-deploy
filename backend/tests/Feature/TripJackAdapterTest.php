<?php

namespace Tests\Feature;

use App\Domains\Suppliers\Adapters\TripJack\TripJackRef;
use App\Domains\Suppliers\Adapters\TripJackFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\TripJackSupplierAdapter;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\Exceptions\SupplierException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TripJack adapter (flights, insurance, bus, cabs) against TripJack's
 * published request and response shapes, with every call faked. The money
 * rule is what matters most: hold never pays TripJack, confirm pays once,
 * and a repeated confirm never pays again.
 */
class TripJackAdapterTest extends TestCase
{
    private array $creds = [
        'api_key' => 'test-key',
        'environment' => 'test',
        'booking_email' => 'bookings@example.com',
        'booking_phone' => '+919000000001',
        'pay_user_id' => '617306',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['suppliers.tripjack.poll_seconds' => 0, 'suppliers.tripjack.poll_attempts' => 1]);
        Http::preventStrayRequests();
    }

    private function adapter(): TripJackSupplierAdapter
    {
        return new TripJackSupplierAdapter;
    }

    /** Calls whose address ends with $path (so /air/book does not count /air/book/fare-validate). */
    private function calls(string $path): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with(strtok($r->url(), '?'), $path))->count();
    }

    public function test_refs_keep_the_product_and_old_flight_refs_still_work(): void
    {
        $this->assertSame('in~p~abc', TripJackRef::make('insurance', 'p', 'abc'));
        $this->assertSame(['insurance', ['p', 'abc']], TripJackRef::parse('in~p~abc'));
        $this->assertSame(['flight', ['TJS100']], TripJackRef::parse('TJS100'));
        $this->assertInstanceOf(TripJackSupplierAdapter::class, new TripJackFlightSupplierAdapter);
        $this->assertSame(TripJackSupplierAdapter::class, config('suppliers.adapters.TRIPJACK'));
    }

    public function test_missing_key_is_reported_plainly(): void
    {
        config(['suppliers.tripjack.api_key' => null]);
        $this->expectException(SupplierException::class);
        $this->expectExceptionMessage('No TripJack API key');
        $this->adapter()->searchAvailability(new SearchRequest('flight', 'MAA', 'DEL', '2027-01-10'), ['environment' => 'test']);
    }

    public function test_flight_search_hold_confirm_pays_once(): void
    {
        $search = ['status' => ['success' => true], 'searchResult' => ['tripInfos' => ['ONWARD' => [[
            'sI' => [['fD' => ['aI' => ['code' => '6E', 'name' => 'IndiGo'], 'fN' => '123', 'eT' => '320'],
                'da' => ['code' => 'MAA'], 'aa' => ['code' => 'DEL'], 'dt' => '2027-01-10T06:00', 'at' => '2027-01-10T08:45', 'duration' => 165]],
            'totalPriceList' => [['id' => 'P1', 'fareIdentifier' => 'PUBLISHED', 'fd' => ['ADULT' => ['fC' => ['TF' => 5000], 'fB' => 'R1', 'sR' => 9, 'cc' => 'ECONOMY', 'rT' => 1]]]],
        ]]]]];
        $review = ['status' => ['success' => true], 'bookingId' => 'TJS100', 'conditions' => ['st' => 900, 'isBA' => false],
            'tripInfos' => [['totalPriceList' => [['fd' => ['ADULT' => ['rT' => 1]]]]]],
            'totalPriceInfo' => ['totalFareDetail' => ['fC' => ['TF' => 10000], 'afC' => ['TAF' => []]]]];

        Http::fake([
            'apitest.tripjack.com/fms/v1/air-search-all' => Http::response($search),
            'apitest.tripjack.com/fms/v1/review' => Http::response($review),
            'apitest.tripjack.com/fms/v2/farerule' => Http::response(['status' => ['success' => true], 'fareRule' => []]),
            'apitest.tripjack.com/oms/v1/air/book/fare-validate' => Http::response($review),
            'apitest.tripjack.com/oms/v1/air/book' => Http::response(['status' => ['success' => true], 'bookingId' => 'TJS100']),
            'apitest.tripjack.com/oms/v1/booking-details' => Http::sequence()
                ->push(['status' => ['success' => false], 'errors' => [['message' => 'not found']]], 400)
                ->push(['status' => ['success' => true], 'order' => ['status' => 'SUCCESS', 'amount' => 10000],
                    'itemInfos' => ['AIR' => ['travellerInfos' => [['ticketNumberDetails' => ['MAA-DEL' => '1234567890']]]]]])
                ->whenEmpty(Http::response(['status' => ['success' => true], 'order' => ['status' => 'SUCCESS', 'amount' => 10000],
                    'itemInfos' => ['AIR' => ['travellerInfos' => [['ticketNumberDetails' => ['MAA-DEL' => '1234567890']]]]]])),
        ]);

        $items = $this->adapter()->searchAvailability(new SearchRequest('flight', 'MAA', 'DEL', '2027-01-10', null, 2), $this->creds);
        $this->assertCount(1, $items);
        $this->assertSame('fl~P1', $items[0]->externalId);
        $this->assertSame('10000.00', $items[0]->netAmount);

        $check = $this->adapter()->priceCheck('fl~P1', $this->creds);
        $this->assertSame('10000.00', $check->confirmedNetAmount);

        $passengers = [['first_name' => 'Asha', 'last_name' => 'Rao', 'title' => 'Ms', 'passenger_type' => 'adult'],
            ['first_name' => 'Ravi', 'last_name' => 'Rao', 'title' => 'Mr', 'passenger_type' => 'adult']];
        $hold = $this->adapter()->holdBooking('fl~P1', $passengers, $this->creds);
        $this->assertSame('fl~TJS100', $hold->supplierBookingRef);
        $this->assertSame(0, $this->calls('/oms/v1/air/book'), 'hold must not book or pay');

        $done = $this->adapter()->confirmBooking($hold->supplierBookingRef, $this->creds);
        $this->assertTrue($done->isTicketed);
        $this->assertSame(['1234567890'], $done->ticketNumbers);
        $this->assertSame(1, $this->calls('/oms/v1/air/book'));
        // TripJack's instant flow: Fare Validate (no payment) runs before the paid Book.
        $this->assertSame(1, $this->calls('/oms/v1/air/book/fare-validate'));
        $validate = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/oms/v1/air/book/fare-validate'))->first()[0];
        $this->assertArrayNotHasKey('paymentInfos', $validate->data());
        $book = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/oms/v1/air/book'))->first()[0];
        $this->assertEquals(10000, $book['paymentInfos'][0]['amount']);
        $this->assertTrue($book['cdb']);
        // Flights take the mobile with its country code.
        $this->assertSame(['+919000000001'], $book['deliveryInfo']['contacts']);
        $this->assertSame('test-key', $book->header('apikey')[0]);

        // A retry (auto-ticketing) reads the booking and pays nothing.
        $this->adapter()->confirmBooking($hold->supplierBookingRef, $this->creds);
        $this->assertSame(1, $this->calls('/oms/v1/air/book'));

        // Auto-ticketing reads a plain status and the ticket numbers.
        $found = $this->adapter()->retrieveBooking($hold->supplierBookingRef, $this->creds);
        $this->assertSame('ticketed', $found['status']);
        $this->assertSame(['1234567890'], $found['ticket_numbers']);
    }

    public function test_flight_fare_change_before_booking_pays_nothing(): void
    {
        $review = ['status' => ['success' => true], 'bookingId' => 'TJS200', 'conditions' => ['st' => 900, 'isBA' => false],
            'totalPriceInfo' => ['totalFareDetail' => ['fC' => ['TF' => 5000]]]];
        $changed = $review + ['alerts' => [['type' => 'FAREALERT', 'oldFare' => 5000, 'newFare' => 5600]]];
        $changed['totalPriceInfo']['totalFareDetail']['fC']['TF'] = 5600;

        Http::fake([
            'apitest.tripjack.com/fms/v1/review' => Http::response($review),
            'apitest.tripjack.com/oms/v1/air/book/fare-validate' => Http::response($changed),
            'apitest.tripjack.com/oms/v1/air/book' => Http::response(['status' => ['success' => true], 'bookingId' => 'TJS200']),
            'apitest.tripjack.com/oms/v1/booking-details' => Http::response(['status' => ['success' => false], 'errors' => [['message' => 'not found']]], 400),
        ]);

        $hold = $this->adapter()->holdBooking('fl~P2', [['first_name' => 'Asha', 'last_name' => 'Rao', 'passenger_type' => 'adult']], $this->creds);

        try {
            $this->adapter()->confirmBooking($hold->supplierBookingRef, $this->creds);
            $this->fail('A fare change must stop the booking.');
        } catch (SupplierException $e) {
            $this->assertSame(SupplierException::PRICE_CHANGED, $e->reason);
        }
        $this->assertSame(1, $this->calls('/oms/v1/air/book/fare-validate'));
        $this->assertSame(0, $this->calls('/oms/v1/air/book'), 'nothing may be paid after a fare alert');
    }

    public function test_balance_reads_the_tripjack_account(): void
    {
        Http::fake(['apitest.tripjack.com/ums/v1/user-detail*' => Http::response(['status' => ['success' => true], 'userId' => '617306', 'totalBalance' => 25000.5])]);
        $balance = $this->adapter()->getSupplierAccountBalance($this->creds);
        $this->assertSame('25000.50', $balance->amount);
        $this->assertSame('INR', $balance->currency);
    }

    public function test_insurance_hold_sends_nothing_and_confirm_buys_once(): void
    {
        Http::fake([
            'apitest.tripjack.com/insurance/v2/search' => Http::response(['success' => true, 'data' => ['searchId' => 'S1', 'productInfo' => [[
                'productId' => 'PR1', 'planCoverage' => 'USD 50,000', 'insuranceProvider' => 'Care', 'regionName' => 'Thailand',
                'fareDetails' => ['totalFare' => 800, 'agentCommission' => 100],
            ]]]]),
            'apitest.tripjack.com/insurance/v2/booking' => Http::response(['success' => true, 'data' => ['bookingId' => 'TJI1', 'status' => 'SUCCESS']]),
            'apitest.tripjack.com/insurance/v2/booking/TJI1' => Http::response(['success' => true, 'data' => ['status' => 'SUCCESS',
                'productInfo' => ['insuranceTravellerInfos' => [['id' => 1, 'policyId' => 'POL-9']]]]]),
        ]);

        $items = $this->adapter()->searchAvailability(new SearchRequest('insurance', 'Thailand', null, '2027-02-01', '2027-02-07', 1, ['traveller_ages' => [34]]), $this->creds);
        $this->assertCount(1, $items);
        $this->assertSame('700.00', $items[0]->netAmount);
        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/insurance/v2/search'))->first()[0];
        $this->assertSame([['key' => 'TH', 'type' => 'COUNTRY']], $sent['destinations']);

        $hold = $this->adapter()->holdBooking($items[0]->externalId, [['name' => 'Asha Rao', 'dob' => '1992-05-01', 'gender' => 'female']], $this->creds);
        $this->assertStringStartsWith('in~p~', $hold->supplierBookingRef);
        $this->assertSame(0, $this->calls('/insurance/v2/booking'));

        $done = $this->adapter()->confirmBooking($hold->supplierBookingRef, $this->creds);
        $this->assertTrue($done->isTicketed);
        $this->assertSame(['TJI1', 'POL-9'], $done->ticketNumbers);
        $this->adapter()->confirmBooking($hold->supplierBookingRef, $this->creds);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/insurance/v2/booking'))->count());
    }

    public function test_bus_hold_locks_seats_and_confirm_pays_once(): void
    {
        $base = 'apitest-bus-backend.tripjack.com/api/v1';
        $details = fn (string $status) => ['success' => true, 'data' => ['bookingId' => 'TJB1', 'status' => $status, 'pnr' => $status === 'CONFIRMED' ? 'PNR77' : null, 'pricing' => ['agentNetPayable' => 899]]];
        Http::fake([
            "$base/cities*" => Http::sequence()->push(['success' => true, 'data' => [['id' => '122', 'name' => 'Bangalore']]])
                ->push(['success' => true, 'data' => [['id' => '130', 'name' => 'Chennai']]]),
            "$base/search" => Http::response(['success' => true, 'data' => ['searchId' => 'X', 'buses' => [[
                'tjBusId' => 'RB_1', 'name' => 'SRS Travels', 'busTypeName' => 'A/C Sleeper (2+1)', 'departureDate' => '2027-01-10',
                'departureTime' => '22:30', 'arrivalTime' => '05:15', 'duration' => '6h 45m', 'price' => 899, 'seatsAvailable' => 18, 'isAC' => true,
                'boardingPoints' => [['id' => 10234, 'name' => 'Madiwala', 'time' => '22:30']], 'droppingPoints' => [['id' => 20871, 'name' => 'Koyambedu', 'time' => '05:15']],
            ]]]]),
            "$base/seats/RB_1*" => Http::response(['success' => true, 'data' => ['lowerDeck' => [['rowNumber' => 1, 'seats' => [
                ['id' => 'L4', 'number' => 'L4', 'isAvailable' => true, 'price' => 899, 'gender' => 'none'],
                ['id' => 'L5', 'number' => 'L5', 'isAvailable' => false, 'price' => 899, 'gender' => 'none'],
            ]]], 'upperDeck' => []]]),
            "$base/seats/lock" => Http::response(['success' => true, 'data' => ['lockId' => 'LK1', 'cartId' => 'C1', 'pricing' => ['total' => ['agentNetPayable' => 899]]]]),
            "$base/booking" => Http::response(['success' => true, 'data' => [['bookingId' => 'TJB1', 'status' => 'PAYMENT_PENDING', 'pricing' => ['agentNetPayable' => 899]]]]),
            "$base/booking/TJB1" => Http::sequence()->push($details('PAYMENT_PENDING'))->whenEmpty(Http::response($details('CONFIRMED'))),
            "$base/payment/create" => Http::response(['success' => true, 'data' => ['status' => 'CONFIRMED']], 201),
        ]);

        $items = $this->adapter()->searchAvailability(new SearchRequest('bus', 'Bangalore', 'Chennai', '2027-01-10'), $this->creds);
        $this->assertSame('bu~RB_1', $items[0]->externalId);
        $this->assertSame('Madiwala', $items[0]->boardingPoints[0]['point']);

        $hold = $this->adapter()->holdBooking('bu~RB_1', [['name' => 'Ravi Kumar', 'seat_number' => 'L4', 'gender' => 'male', 'age' => 32]], $this->creds);
        $this->assertSame('bu~TJB1', $hold->supplierBookingRef);
        $this->assertSame(0, $this->calls('/payment/create'));
        $lock = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/seats/lock'))->first()[0];
        $this->assertSame(['L4'], $lock['seatIds']);
        $this->assertSame('9000000001', $lock['passengers'][0]['mobile']);

        $done = $this->adapter()->confirmBooking('bu~TJB1', $this->creds);
        $this->assertTrue($done->isTicketed);
        $this->assertSame(['PNR77', 'Seat L4'], $done->ticketNumbers);
        $this->adapter()->confirmBooking('bu~TJB1', $this->creds);
        $this->assertSame(1, $this->calls('/payment/create'));
    }

    public function test_cab_hold_books_unpaid_and_confirm_pays_once(): void
    {
        $base = 'apitest-cabs.tripjack.com';
        $order = fn (string $pay) => ['success' => true, 'data' => [['order' => ['bookingId' => 'TJS8', 'status' => $pay === 'SUCCESS' ? 'PAYMENT_SUCCESS' : 'PAYMENT_PENDING', 'paymentStatus' => $pay, 'amount' => 1400]]]];
        $place = fn (string $id, string $name) => ['success' => true, 'data' => ['places' => [['id' => $id, 'displayLabel' => $name]]]];
        Http::fake([
            "$base/cabs/v1/google-places" => Http::sequence()->push($place('A', 'IGI Airport T3'))->push($place('B', 'Connaught Place')),
            "$base/cabs/v1/get-lat-long" => Http::sequence()
                ->push(['success' => true, 'data' => ['location' => ['lat' => 28.55, 'lng' => 77.08], 'address' => ['city' => 'New Delhi']]])
                ->push(['success' => true, 'data' => ['location' => ['lat' => 28.63, 'lng' => 77.21], 'address' => ['city' => 'New Delhi']]]),
            "$base/cabs/v2/quotes" => Http::response(['success' => true, 'data' => [
                'journeyInfo' => ['journeyType' => 'AIRPORT_TRANSFER', 'tripType' => 'ONEWAY', 'pickupDateTime' => '2027-01-23T09:00:00', 'distance' => '19 Km', 'duration' => 38],
                'routeDetails' => ['isDomestic' => true],
                'quotesInfo' => [['vehicleType' => 'Sedan', 'vehicleCategory' => 'Standard', 'label' => 'Standard Sedan', 'paxCapacity' => '3',
                    'quotes' => [['vendorId' => 1, 'quotationId' => 'Q1', 'quoteChildId' => '36', 'fareBreakup' => ['totalFare' => 1463, 'totalTax' => 33], 'paxCount' => 3]]]],
            ]]),
            "$base/cabs/v2/booking" => Http::response(['success' => true, 'data' => ['id' => 'TJS8', 'status' => 'PAYMENT_PENDING', 'priceBreakup' => ['bookingId' => 'TJS8', 'agentNetPayable' => 1400]]]),
            "$base/cabs/v1/booking/details*" => Http::sequence()->push($order('PENDING'))->whenEmpty(Http::response($order('SUCCESS'))),
            "$base/cabs/v1/payment/payment-modes" => Http::response(['success' => true, 'data' => ['payUserId' => '617306']]),
            "$base/cabs/v1/payment/create" => Http::response(['success' => true, 'data' => []]),
        ]);

        $request = new SearchRequest('cab', 'IGI Airport T3', 'Connaught Place', '2027-01-23', null, 1, ['trip' => ['trip_type' => 'airport_transfer', 'pickup_time' => '09:00']]);
        $items = $this->adapter()->searchAvailability($request, $this->creds);
        $this->assertSame('cb~Q1~36', $items[0]->externalId);
        $this->assertSame('1463.00', $items[0]->netAmount);

        $hold = $this->adapter()->holdBooking('cb~Q1~36', [['name' => 'Asha Rao', 'age' => 30]], $this->creds);
        $this->assertSame('cb~TJS8', $hold->supplierBookingRef);
        $this->assertSame('1400.00', $hold->netAmount);
        $this->assertSame(0, $this->calls('/payment/create'));

        $done = $this->adapter()->confirmBooking('cb~TJS8', $this->creds);
        $this->assertTrue($done->isTicketed);
        $pay = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/cabs/v1/payment/create'))->first()[0];
        $this->assertSame('WALLET', $pay['paymentMedium']);
        $this->assertEquals(1400, $pay['amount']);
        $this->adapter()->confirmBooking('cb~TJS8', $this->creds);
        $this->assertSame(1, $this->calls('/payment/create'));
    }

    public function test_holidays_never_go_to_tripjack(): void
    {
        // Holidays are FyndMyTrip's own packages only; no supplier API.
        $this->assertNotContains('holiday', config('suppliers.integrated_modules.TRIPJACK'));
        Http::fake();
        $request = new SearchRequest('holiday', 'Goa', null, '2027-02-01', '2027-02-05', 2);
        $this->assertSame([], $this->adapter()->searchAvailability($request, $this->creds));
        Http::assertNothingSent();
    }

    public function test_round_trip_cabs_are_left_to_other_suppliers(): void
    {
        Http::fake();
        $request = new SearchRequest('cab', 'Chennai', 'Pondicherry', '2027-01-23', '2027-01-25', 1, ['trip' => ['trip_type' => 'round_trip']]);
        $this->assertSame([], $this->adapter()->searchAvailability($request, $this->creds));
        Http::assertNothingSent();
    }
}
