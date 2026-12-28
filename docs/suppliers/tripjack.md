# TripJack: switching it on

FyndMyTrip connects to TripJack's five APIs through one supplier, **TRIPJACK**:
Flights v2, Hotels v3, TripSafe insurance v2, Bus v1 and Cabs v2. The code
was written from TripJack's published API reference
(https://tripjack.com/page/api-doc, read on 26 Dec 2026). It has not yet
been run against TripJack's own test servers, because no key exists yet.

## Where the code is

| What | File |
| --- | --- |
| Adapter FyndMyTrip calls (routes each call to a product) | `backend/app/Domains/Suppliers/Adapters/TripJackSupplierAdapter.php` |
| Old class name, kept so existing rows keep working | `backend/app/Domains/Suppliers/Adapters/TripJackFlightSupplierAdapter.php` |
| HTTP, keys, test/live addresses | `backend/app/Domains/Suppliers/Adapters/TripJack/TripJackClient.php` |
| Flights | `.../TripJack/TripJackFlights.php` |
| Hotels (+ city list) | `.../TripJack/TripJackHotels.php`, `TripJackHotelDirectory.php` |
| Insurance (TripSafe) | `.../TripJack/TripJackInsurance.php` |
| Bus | `.../TripJack/TripJackBuses.php` |
| Cabs | `.../TripJack/TripJackCabs.php` |
| Settings (addresses, poll timing, hotel countries) | `backend/config/suppliers.php` → `tripjack` |
| Weekly hotel city download | `php artisan tripjack:hotel-cities` (`SyncTripJackHotelCities.php`) |
| Catalog row (all five products) | migration `2024_02_01_000195_tripjack_all_products.php` |
| Tests (all TripJack calls faked) | `backend/tests/Feature/TripJackAdapterTest.php` |

## Money rule

FyndMyTrip holds a booking before the customer pays and confirms it after.

* **Hold never pays TripJack.** Flights and hotels are blocked without
  payment where TripJack allows it (`isBA` / `onholdAllowed`); otherwise the
  details are only kept until confirm. Buses lock the seats and check out
  (status `PAYMENT_PENDING`). Cabs create an unpaid booking. Insurance keeps
  the traveller details only, because TripSafe has no unpaid hold.
* **Confirm is the only step that pays**, from the agency's TripJack wallet,
  and it reads TripJack's booking first, so a retry (auto-ticketing) never
  pays twice.

Every supplier call (hold, confirm, retrieve, cancel) is timed into the
booking activity trail by `SupplierCallRecorder`, like any other supplier.
`retrieveBooking()` returns the refund TripJack reports under
`fmt.refund` (status, charges, refund amount) for the booking accounts page.

## What TripJack must give us

1. **A UAT (test) API key** with the APIs we want ticked: Flights, Hotels,
   TripSafe, Bus, Cabs. TripJack issues it in their portal: User detail →
   API Configuration → enter the server's IPv4 address and an email →
   Update → tick the APIs → Save. One key can cover several APIs; if
   TripJack issues separate keys, each has its own box in Admin → Suppliers.
2. **The server's IP address whitelisted** on that key (the IPv4 address
   FyndMyTrip's server calls out from).
3. **The bus key's user set to entity IN** and an agent role (A, AS or
   CORP): TripJack's bus API refuses other users.
4. **Wallet balance** on the TripJack account: confirm pays from it.
5. Later, after the test bookings pass: TripJack's certification (for
   flights: 12 test cases plus request/response logs, 1 to 4 working days),
   then a **production key** and production IP whitelisting.

## Switching it on (test first)

1. Admin → Suppliers → TripJack: save `api_key`, `environment` = `test`,
   `booking_email`, `booking_phone` (+91…), and optionally `pay_user_id`
   (TripJack user id), GST number and GST name. Switch it on for the master
   account only.
2. Run `php artisan migrate` (catalog row) and
   `php artisan tripjack:hotel-cities` (hotel search needs it; runs weekly
   after that).
3. Book one of each on the demo site with TripJack's test data, then cancel
   it. Check Booking activity shows the TripJack calls and times.
4. For live: change `environment` to `live` and the key to the production
   key. If the server's `.env` still has
   `TRIPJACK_API_BASE_URL=https://apitest.tripjack.com` from the old
   example, empty it, or flights stay on the test host.

## What is confirmed and what still needs a real test

Taken directly from TripJack's reference: every address, request field and
response field used.

Needs checking with real test calls:

* **Bus base path** `/api/v1`: TripJack marks it "to be confirmed"
  (`TRIPJACK_BUS_BASE_PATH` changes it).
* **Bus seats**: FyndMyTrip draws its own bus seat chart, so a picked seat
  number may not exist on the real coach. A matching free seat is used;
  otherwise the next free real seats are taken and their numbers come back
  with the ticket. Before buses go to customers, the seat chart should show
  TripJack's real layout (`TripJackBuses::layout()` already reads it).
* **Cab price**: TripJack's quote gives one total; it is sent as both net
  and gross, and FyndMyTrip records the amount TripJack answers with
  (`agentNetPayable`). TripJack's Cabs API does quote round trips
  (`tripType: roundtrip` with `returnDate`), but FyndMyTrip still multiplies
  every cab offer by its own round-trip factor (`CabTrip::factor`), which
  would charge a TripJack round trip twice. Round trips stay with other
  suppliers until the cab search skips that factor for whole-trip prices.
  Multi-stop trips are not in TripJack's Cabs API.
* **Insurance**: there is no unpaid hold, so the policy is bought at confirm.
  Nominee is sent as "legal heir". The pin code comes from
  `booking_pincode` if saved.
* **Hotels**: search uses TripJack's city → hotel-id mapping, at most 300
  hotels per search (`hotel_max_per_search`), in the countries listed in
  `hotel_countries`.
## Holidays stay on FyndMyTrip's own packages

Holidays use FyndMyTrip's own packages only, with no supplier API (confirmed
by Saravanan on 26 Dec 2026). TripJack has no holiday API either. Switching
TripJack on never sends a holiday search or booking to TripJack: `holiday`
is not in `integrated_modules.TRIPJACK`, the adapter answers a holiday
search with nothing, and a test (`test_holidays_never_go_to_tripjack`)
keeps it that way. Do not add `holiday` to TripJack's list.

## Second check against TripJack's reference (Dec 27, 2026)

Every product tab of tripjack.com/page/api-doc was read again (Flights
v2.0.3, Hotels v3, TripSafe v2, Bus v1, Cabs v2). The "Api Doc 2.0" link on
that page is TripJack's older hotel API (`/hms/v1/...`); this code uses the
current v3 hotel API, as TripJack recommends. Changes made after the check:

* **Flights, instant fares**: when a fare cannot be held, FyndMyTrip takes
  the customer's payment between Review and Book. TripJack asks partners to
  call Fare Validate (`/oms/v1/air/book/fare-validate`, same body as Book,
  no payment) in that case. `confirm()` now does, stops on a `FAREALERT` /
  `CLASS_SOLD_OUT` alert or a higher fare, and pays nothing then. The paid
  Book also sends `cdb: true` so TripJack refuses a duplicate booking.
* **Flights, contact number**: `deliveryInfo.contacts` now carries the
  country code (`+919500112233`) as the flights reference shows. Hotels keep
  the bare number plus `code`, as the hotels reference shows.
* **Flights, GST**: city, pin code and state are sent from the new
  `gst_city`, `gst_pincode`, `gst_state` (and `gst_address`) credentials;
  a fare whose Review asks for them (`igcm`, `igpcm`, `igsnm`) is refused
  with a plain message when they are missing.
* **Bus**: an `EXPIRED` booking now ends the wait after payment.

Optional calls in the reference that FyndMyTrip does not use yet: flight
amendment charges (a cancellation quote before cancelling), seat map and
paid extras (meals, bags), void / full refund / reissue, bus cancellation
quote and voucher PDF, cab amendment charges.

