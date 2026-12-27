<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * TripJack Flights API v2 (reference read Dec 26, version 2.0.3).
 *
 *   search   POST /fms/v1/air-search-all      priceIds, valid 15 minutes
 *   rules    POST /fms/v2/farerule            {flowType: SEARCH|REVIEW|BOOKING_DETAIL, id}
 *   review   POST /fms/v1/review              {priceIds} -> bookingId + conditions
 *   check    POST /oms/v1/air/book/fare-validate  instant fares: still there before paying?
 *   book     POST /oms/v1/air/book            with paymentInfos = ticket now; without = hold
 *   validate POST /oms/v1/air/fare-validate   held fare still there?
 *   confirm  POST /oms/v1/air/confirm-book    ticket a held booking
 *   details  POST /oms/v1/booking-details     order.status, PNRs, ticket numbers
 *   release  POST /oms/v1/air/unhold          drop a held PNR
 *   cancel   POST /oms/v1/air/amendment/submit-amendment, then amendment-details
 *   balance  GET  /ums/v1/user-detail
 *
 * hold(): review, then block the seats without payment when the fare
 * allows it (conditions.isBA). When it does not, nothing is booked yet:
 * the traveller details wait (for the review session time, conditions.st)
 * and confirm() books and tickets in one paid call.
 */
class TripJackFlights extends TripJackService
{
    private const CABIN = ['economy' => 'ECONOMY', 'premium_economy' => 'PREMIUM_ECONOMY', 'business' => 'BUSINESS', 'first' => 'FIRST'];

    private const FARE_TYPE = ['regular' => 'REGULAR', 'student' => 'STUDENT', 'senior' => 'SENIOR_CITIZEN', 'senior_citizen' => 'SENIOR_CITIZEN', 'armed_forces' => 'REGULAR', 'doctor' => 'REGULAR'];

    public function search(SearchRequest $request): array
    {
        $pax = $this->paxFromSearch($request);
        $query = $this->searchQuery($request->origin, (string) $request->destination, $request->departureDate, $request->returnDate, $pax,
            (string) ($request->extra['cabin_class'] ?? 'economy'), (string) ($request->extra['fare_type'] ?? 'regular'));

        $response = $this->client->post('flight', '/fms/v1/air-search-all', ['searchQuery' => $query], 60);
        TripJackClient::expectOk($response, 'flight search');

        $items = [];
        foreach ((array) ($response['searchResult']['tripInfos'] ?? []) as $legKey => $trips) {
            foreach ((array) $trips as $trip) {
                foreach ((array) ($trip['totalPriceList'] ?? []) as $price) {
                    $item = $this->toItem($trip, $price, (string) $legKey, $query);
                    if ($item) {
                        $items[] = $item;
                    }
                }
            }
        }

        return $items;
    }

    public function priceCheck(array $id): FareRuleResult
    {
        $review = $this->review($id[0]);
        $trip = $review['tripInfos'][0] ?? [];

        return new FareRuleResult(
            isStillAvailable: ! ($review['isSoldOut'] ?? false),
            confirmedNetAmount: self::money($this->reviewTotal($review)),
            isRefundable: $this->refundable($trip['totalPriceList'][0]['fd'] ?? []),
            rules: $this->rules('REVIEW', (string) $review['bookingId']),
            taxBreakup: $this->taxBreakup($review['totalPriceInfo']['totalFareDetail']['afC']['TAF'] ?? [], $review['totalPriceInfo']['totalFareDetail']['fC'] ?? []),
        );
    }

    public function hold(array $id, array $passengers): BookingHoldResult
    {
        $priceId = $this->priceIdForTravellers($id[0], $passengers);
        $review = $this->review($priceId);
        $bookingId = (string) $review['bookingId'];
        $conditions = (array) ($review['conditions'] ?? []);
        $amount = $this->reviewTotal($review);
        $payload = $this->bookPayload($bookingId, $passengers, $conditions);
        $sessionSeconds = (int) ($conditions['st'] ?? 900);

        if (! empty($conditions['isBA'])) {
            // Hold allowed: block the PNR now, pay at confirm.
            $book = $this->client->post('flight', '/oms/v1/air/book', $payload, 90);
            TripJackClient::expectOk($book, 'flight hold');
            $this->remember("flight:{$bookingId}", ['mode' => 'held', 'amount' => $amount], 86400 * 3);
            $details = $this->details($bookingId);
            $limit = $details['itemInfos']['AIR']['timeLimit'] ?? null;
            $expires = $limit ? new \DateTimeImmutable((string) $limit) : new \DateTimeImmutable('+'.$sessionSeconds.' seconds');
        } else {
            // No hold on this fare: keep the details for confirm(), book nothing yet.
            $this->remember("flight:{$bookingId}", ['mode' => 'instant', 'amount' => $amount, 'payload' => $payload], $sessionSeconds);
            $expires = new \DateTimeImmutable('+'.max(60, $sessionSeconds - 30).' seconds');
        }

        return new BookingHoldResult(
            supplierBookingRef: TripJackRef::make('flight', $bookingId),
            holdExpiresAt: $expires,
            netAmount: self::money($amount),
        );
    }

    public function confirm(array $ref): BookingConfirmResult
    {
        $bookingId = $ref[0];
        $state = $this->recall("flight:{$bookingId}") ?? [];
        $current = $this->detailsOrNull($bookingId);
        $status = strtoupper((string) ($current['order']['status'] ?? ''));

        // Paid before (a retry): never pay twice, only read the result.
        if (! in_array($status, ['SUCCESS', 'PENDING'], true) && empty($state['paid'])) {
            $amount = (float) ($state['amount'] ?? $current['order']['amount'] ?? 0);
            if ($status === 'ON_HOLD' || ($state['mode'] ?? null) === 'held') {
                $check = $this->client->post('flight', '/oms/v1/air/fare-validate', ['bookingId' => $bookingId, 'paymentInfos' => [['amount' => $amount]]], 60);
                TripJackClient::expectOk($check, 'flight fare check before ticketing');
                $this->failOnFareAlert($check);
                $paid = $this->client->post('flight', '/oms/v1/air/confirm-book', ['bookingId' => $bookingId, 'paymentInfos' => [['amount' => $amount]]], 120);
            } elseif (($state['mode'] ?? null) === 'instant' && ! empty($state['payload'])) {
                // TripJack's Fare Validate (instant flow): when payment comes
                // between Review and Book, check the fare and booking class
                // are still there before paying. It takes the Book request
                // without paymentInfos and answers like Review.
                $check = $this->client->post('flight', '/oms/v1/air/book/fare-validate', $state['payload'], 60);
                TripJackClient::expectOk($check, 'flight fare check before booking', SupplierException::PRICE_CHANGED);
                $this->failOnFareAlert($check);
                $validated = $this->reviewTotal($check);
                if ($validated > 0 && round($validated, 2) > round($amount, 2)) {
                    throw new SupplierException(TripJackClient::CODE, "TripJack fare went up from {$amount} to {$validated} before booking; nothing was paid.", SupplierException::PRICE_CHANGED);
                }
                // cdb: TripJack refuses a second booking of the same travellers
                // and flights, a guard against paying twice on a retry.
                $paid = $this->client->post('flight', '/oms/v1/air/book', $state['payload'] + ['cdb' => true, 'paymentInfos' => [['amount' => $amount]]], 120);
            } else {
                throw new SupplierException(TripJackClient::CODE, "TripJack flight {$bookingId}: the review session ended before payment, so nothing was booked. Search again.");
            }
            TripJackClient::expectOk($paid, 'flight ticketing');
            $this->failOnFareAlert($paid);
            $this->remember("flight:{$bookingId}", ['mode' => $state['mode'] ?? 'held', 'amount' => $amount, 'paid' => true], 86400 * 30);
        }

        $details = $this->poll(fn () => $this->details($bookingId),
            fn ($d) => ! in_array(strtoupper((string) ($d['order']['status'] ?? '')), ['PENDING', 'IN_PROGRESS', ''], true));
        $tickets = $this->ticketNumbers($details);

        return new BookingConfirmResult(
            supplierBookingRef: TripJackRef::make('flight', $bookingId),
            isTicketed: strtoupper((string) ($details['order']['status'] ?? '')) === 'SUCCESS',
            ticketNumbers: $tickets,
        );
    }

    public function retrieve(array $ref): array
    {
        $details = $this->details($ref[0]);
        $details['fmt'] = [
            'status' => $details['order']['status'] ?? null,
            'amount' => $details['order']['amount'] ?? null,
            'pnrs' => $this->pnrs($details),
            'ticket_numbers' => $this->ticketNumbers($details),
            'refund' => $this->latestAmendment($ref[0], $details),
        ];

        return $details;
    }

    public function cancel(array $ref): bool
    {
        $bookingId = $ref[0];
        $details = $this->details($bookingId);
        $status = strtoupper((string) ($details['order']['status'] ?? ''));

        if (in_array($status, ['CANCELLED', 'UNCONFIRMED', 'ABORTED', 'FAILED'], true)) {
            return true;
        }
        if ($status === 'ON_HOLD') {
            $released = $this->client->post('flight', '/oms/v1/air/unhold', ['bookingId' => $bookingId, 'pnrs' => array_values(array_unique($this->pnrs($details)))]);

            return TripJackClient::ok($released);
        }
        if ($status !== 'SUCCESS') {
            return false;
        }

        $amend = $this->client->post('flight', '/oms/v1/air/amendment/submit-amendment', [
            'bookingId' => $bookingId,
            'type' => 'CANCELLATION',
            'remarks' => 'Cancelled by FyndMyTrip on the traveller\'s request',
        ], 90);
        if (! TripJackClient::ok($amend) || empty($amend['amendmentId'])) {
            return false;
        }
        $this->remember("flight:amendment:{$bookingId}", ['amendment_id' => (string) $amend['amendmentId']], 86400 * 400);

        return true;
    }

    public function refundStatus(array $ref): string
    {
        $refund = $this->latestAmendment($ref[0]);
        if ($refund === null) {
            return strtolower((string) ($this->details($ref[0])['order']['status'] ?? 'unknown'));
        }

        return match (strtoupper((string) $refund['status'])) {
            'SUCCESS' => 'processed',
            'REJECTED' => 'rejected',
            default => 'pending',
        };
    }

    /** Wallet + credit left on the TripJack account. */
    public function balance(): array
    {
        $user = $this->client->get('flight', '/ums/v1/user-detail');

        return [
            'total' => $user['totalBalance'] ?? ((float) ($user['walletBalance'] ?? 0) + (float) ($user['creditBalance'] ?? 0)),
            'user_id' => $user['userId'] ?? null,
        ];
    }

    // ---- helpers ----------------------------------------------------------

    /** @return array{ADULT:int, CHILD:int, INFANT:int} */
    protected function paxFromSearch(SearchRequest $request): array
    {
        $children = (int) ($request->extra['children'] ?? 0);
        $infants = (int) ($request->extra['infants'] ?? 0);
        $adults = (int) ($request->extra['adults'] ?? max(1, $request->passengerCount - $children - $infants));

        return ['ADULT' => max(1, $adults), 'CHILD' => max(0, $children), 'INFANT' => max(0, $infants)];
    }

    /** @return array{ADULT:int, CHILD:int, INFANT:int} */
    protected function paxFromTravellers(array $passengers): array
    {
        $pax = ['ADULT' => 0, 'CHILD' => 0, 'INFANT' => 0];
        foreach ($passengers as $p) {
            $pax[$this->paxType($p)]++;
        }
        $pax['ADULT'] = max(1, $pax['ADULT']);

        return $pax;
    }

    protected function paxType(array $p): string
    {
        $type = strtolower((string) ($p['passenger_type'] ?? ''));
        if (in_array($type, ['adult', 'child', 'infant'], true)) {
            return strtoupper($type);
        }
        if (! empty($p['dob'])) {
            $age = (new \DateTimeImmutable((string) $p['dob']))->diff(new \DateTimeImmutable('today'))->y;

            return $age < 2 ? 'INFANT' : ($age < 12 ? 'CHILD' : 'ADULT');
        }

        return 'ADULT';
    }

    protected function searchQuery(string $from, string $to, string $date, ?string $returnDate, array $pax, string $cabin, string $fareType): array
    {
        $routes = [['fromCityOrAirport' => ['code' => strtoupper($from)], 'toCityOrAirport' => ['code' => strtoupper($to)], 'travelDate' => $date]];
        if ($returnDate) {
            $routes[] = ['fromCityOrAirport' => ['code' => strtoupper($to)], 'toCityOrAirport' => ['code' => strtoupper($from)], 'travelDate' => $returnDate];
        }

        return [
            'cabinClass' => self::CABIN[strtolower($cabin)] ?? 'ECONOMY',
            'paxInfo' => $pax,
            'routeInfos' => $routes,
            'searchModifiers' => ['pfts' => [self::FARE_TYPE[strtolower($fareType)] ?? 'REGULAR']],
        ];
    }

    protected function toItem(array $trip, array $price, string $legKey, array $query): ?SearchResultItem
    {
        $priceId = (string) ($price['id'] ?? '');
        if ($priceId === '') {
            return null;
        }
        $segments = array_values((array) ($trip['sI'] ?? []));
        $first = $segments[0] ?? [];
        $last = $segments[count($segments) - 1] ?? $first;
        $adult = $price['fd']['ADULT'] ?? [];
        // Total for every searched traveller, as FyndMyTrip shows the whole fare.
        $total = 0.0;
        foreach ((array) ($price['fd'] ?? []) as $type => $fare) {
            $total += (float) ($fare['fC']['TF'] ?? 0) * (int) ($query['paxInfo'][$type] ?? 0);
        }
        $duration = 0;
        foreach ($segments as $s) {
            $duration += (int) ($s['duration'] ?? 0) + (int) ($s['cT'] ?? 0);
        }

        return new SearchResultItem(
            supplierCode: TripJackClient::CODE,
            externalId: TripJackRef::make('flight', $priceId),
            netAmount: self::money($total),
            currency: 'INR',
            carrierOrProvider: (string) ($first['fD']['aI']['name'] ?? $first['fD']['aI']['code'] ?? 'Airline'),
            fareBasis: (string) ($adult['fB'] ?? $price['fareIdentifier'] ?? 'N/A'),
            segments: $segments,
            raw: [
                'leg' => $legKey,
                'fare_identifier' => $price['fareIdentifier'] ?? null,
                'hold_allowed' => (bool) ($price['isBA'] ?? false),
            ],
            flightNumber: trim(($first['fD']['aI']['code'] ?? '').' '.($first['fD']['fN'] ?? '')) ?: null,
            durationMinutes: $duration ?: null,
            stops: max(count($segments) - 1, (int) ($first['stops'] ?? 0)),
            layoverCity: count($segments) > 1 ? ($first['aa']['code'] ?? null) : null,
            baggageAllowanceKg: isset($adult['bI']['iB']) ? (int) filter_var($adult['bI']['iB'], FILTER_SANITIZE_NUMBER_INT) : null,
            isRefundable: $this->refundable($price['fd'] ?? []),
            seatsAvailable: isset($adult['sR']) ? (int) $adult['sR'] : null,
            aircraftType: $first['fD']['eT'] ?? null,
            mealIncluded: isset($adult['mI']) ? (bool) $adult['mI'] : null,
            cabinClass: isset($adult['cc']) ? strtolower((string) $adult['cc']) : null,
        );
    }

    /** Same flights, same times: used to find a fare again for another traveller mix. */
    protected function flightKey(array $segments): string
    {
        return implode('|', array_map(fn ($s) => ($s['fD']['aI']['code'] ?? '').($s['fD']['fN'] ?? '').'@'.($s['dt'] ?? ''), $segments));
    }

    /**
     * FyndMyTrip searches "3 travellers", which is priced as 3 adults; a
     * child or infant booked on that price id is refused by TripJack. When
     * the travellers are not all adults, search the same flight again with
     * the right mix (from the remembered search) and use the price id of
     * the same flights and fare basis.
     */
    protected function priceIdForTravellers(string $priceId, array $passengers): string
    {
        $offer = app(\App\Domains\Suppliers\Services\SupplierOrchestrator::class)->searchedOffer(TripJackClient::CODE, TripJackRef::make('flight', $priceId));
        $row = (array) ($offer['row'] ?? []);
        $wanted = $this->paxFromTravellers($passengers);
        if (! $offer || $wanted == ['ADULT' => (int) ($offer['passenger_count'] ?? 1), 'CHILD' => 0, 'INFANT' => 0]) {
            return $priceId;
        }

        $query = $this->searchQuery((string) $offer['origin'], (string) $offer['destination'], (string) $offer['departure_date'], null, $wanted,
            (string) ($row['cabin_class'] ?? 'economy'), 'regular');
        $flightKey = $this->flightKey((array) ($row['segments'] ?? []));
        $response = $this->client->post('flight', '/fms/v1/air-search-all', ['searchQuery' => $query], 60);
        TripJackClient::expectOk($response, 'flight search for the traveller mix');
        foreach ((array) ($response['searchResult']['tripInfos'] ?? []) as $trips) {
            foreach ((array) $trips as $trip) {
                if ($this->flightKey((array) ($trip['sI'] ?? [])) !== $flightKey) {
                    continue;
                }
                foreach ((array) ($trip['totalPriceList'] ?? []) as $price) {
                    if (($price['fd']['ADULT']['fB'] ?? null) === ($row['fare_basis'] ?? null) && ! empty($price['id'])) {
                        return (string) $price['id'];
                    }
                }
            }
        }

        throw new SupplierException(TripJackClient::CODE, 'TripJack no longer sells this fare for these travellers.', SupplierException::PRICE_CHANGED);
    }

    protected function review(string $priceId): array
    {
        $cached = $this->recall("flight:review:{$priceId}");
        if ($cached) {
            return $cached;
        }
        $review = $this->client->post('flight', '/fms/v1/review', ['priceIds' => [$priceId]], 60);
        TripJackClient::expectOk($review, 'flight review');
        if (! empty($review['isSoldOut']) || empty($review['bookingId'])) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack says this fare is sold out.', SupplierException::PRICE_CHANGED);
        }
        // Reuse the review for the hold that follows the price check.
        $this->remember("flight:review:{$priceId}", $review, min(600, (int) ($review['conditions']['st'] ?? 600) - 60));

        return $review;
    }

    protected function reviewTotal(array $review): float
    {
        return (float) ($review['totalPriceInfo']['totalFareDetail']['fC']['TF'] ?? 0);
    }

    protected function bookPayload(string $bookingId, array $passengers, array $conditions): array
    {
        $contact = $this->contact($passengers);
        $travellers = [];
        foreach ($passengers as $i => $p) {
            [$first, $last] = $this->names($p);
            $type = $this->paxType($p);
            $t = ['ti' => $this->title($p, $type), 'pt' => $type, 'fN' => $first, 'lN' => $last];
            if (! empty($p['dob'])) {
                $t['dob'] = substr((string) $p['dob'], 0, 10);
            }
            $passport = ($p['document_type'] ?? 'passport') === 'passport' ? ($p['document_number'] ?? $p['passport_number'] ?? null) : null;
            if ($passport) {
                $t['pNum'] = $passport;
                if (! empty($p['passport_expiry_date'])) {
                    $t['eD'] = substr((string) $p['passport_expiry_date'], 0, 10);
                }
                if (! empty($p['passport_issue_date'])) {
                    $t['pid'] = substr((string) $p['passport_issue_date'], 0, 10);
                }
                if (! empty($p['passport_country'] ?? $p['nationality'] ?? null)) {
                    $t['pNat'] = strtoupper((string) ($p['passport_country'] ?? $p['nationality']));
                }
            } elseif (! empty($conditions['pcs']['pm'] ?? $conditions['pm'] ?? null)) {
                throw new SupplierException(TripJackClient::CODE, 'TripJack needs a passport number for traveller '.($i + 1).' on this flight.');
            }
            $pan = $p['pan'] ?? (($p['document_type'] ?? null) === 'pan' ? ($p['document_number'] ?? null) : null);
            if ($pan) {
                $t['pan'] = strtoupper((string) $pan);
            } elseif (! empty($conditions['ipa']) && $i === 0) {
                throw new SupplierException(TripJackClient::CODE, 'TripJack needs the lead traveller\'s PAN for this fare.');
            }
            $travellers[] = $t;
        }

        $payload = [
            'bookingId' => $bookingId,
            'travellerInfo' => $travellers,
            // Flights want the number with its country code ("+919500112233");
            // `code` is optional and must match it.
            'deliveryInfo' => array_filter([
                'emails' => [$contact['email']],
                'contacts' => [$contact['code'].$contact['phone']],
                'code' => $contact['code'] !== '' ? [$contact['code']] : null,
            ]),
        ];

        $gst = $this->client->credential('gst_number');
        if ($gst && (! empty($conditions['gst']['igm'] ?? $conditions['igm'] ?? null) || ! empty($conditions['gst']['gstappl'] ?? $conditions['gstappl'] ?? null))) {
            $payload['gstInfo'] = array_filter([
                'gstNumber' => $gst,
                'registeredName' => mb_substr((string) $this->client->credential('gst_name', ''), 0, 35),
                'email' => $contact['email'],
                'mobile' => $contact['phone'],
                // Address parts: compulsory on fares whose Review sets igcm / igpcm / igsnm.
                'address' => mb_substr((string) $this->client->credential('gst_address', ''), 0, 70),
                'cityName' => $this->client->credential('gst_city'),
                'pincode' => $this->client->credential('gst_pincode'),
                'state' => $this->client->credential('gst_state'),
                'country' => $this->client->credential('gst_country', 'India'),
            ]);
            $needs = fn (string $flag) => ! empty($conditions['gst'][$flag] ?? $conditions[$flag] ?? null);
            foreach (['igcm' => 'cityName', 'igpcm' => 'pincode', 'igsnm' => 'state'] as $flag => $field) {
                if ($needs($flag) && empty($payload['gstInfo'][$field])) {
                    throw new SupplierException(TripJackClient::CODE, "TripJack needs the GST {$field} for this fare. Add it with the TripJack credentials.");
                }
            }
        } elseif (! empty($conditions['gst']['igm'] ?? $conditions['igm'] ?? null)) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack needs GST details for this fare. Add the GST number with the TripJack credentials.');
        }
        if (! empty($conditions['iecr'])) {
            $payload['contactInfo'] = ['emails' => [$contact['email']], 'contacts' => [$contact['phone']], 'ecn' => trim(implode(' ', $this->names($passengers[0] ?? [])))];
        }

        return $payload;
    }

    protected function title(array $p, string $type): string
    {
        $title = (string) ($p['title'] ?? '');
        if ($type === 'ADULT' && in_array($title, ['Mr', 'Mrs', 'Ms'], true)) {
            return $title;
        }
        if ($type !== 'ADULT' && in_array($title, ['Ms', 'Master'], true)) {
            return $title;
        }
        $female = in_array(strtolower((string) ($p['gender'] ?? '')), ['female', 'f'], true) || in_array($title, ['Miss', 'Mrs', 'Ms'], true);

        return $type === 'ADULT' ? ($female ? 'Ms' : 'Mr') : ($female ? 'Ms' : 'Master');
    }

    protected function failOnFareAlert(array $response): void
    {
        foreach ((array) ($response['alerts'] ?? []) as $alert) {
            if (in_array(strtoupper((string) ($alert['type'] ?? '')), ['FAREALERT', 'SOLDOUT', 'CLASS_SOLD_OUT'], true)) {
                throw new SupplierException(TripJackClient::CODE, 'TripJack changed the fare or sold out: '.json_encode($alert), SupplierException::PRICE_CHANGED);
            }
        }
    }

    protected function details(string $bookingId): array
    {
        return TripJackClient::expectOk($this->client->post('flight', '/oms/v1/booking-details', ['bookingId' => $bookingId, 'requirePaxPricing' => true]), 'flight booking details');
    }

    protected function detailsOrNull(string $bookingId): ?array
    {
        try {
            $details = $this->client->post('flight', '/oms/v1/booking-details', ['bookingId' => $bookingId]);
        } catch (SupplierException) {
            return null;
        }

        return TripJackClient::ok($details) ? $details : null;
    }

    /** @return list<string> */
    protected function pnrs(array $details): array
    {
        $out = [];
        foreach ((array) ($details['itemInfos']['AIR']['travellerInfos'] ?? []) as $t) {
            foreach ((array) ($t['pnrDetails'] ?? []) as $pnr) {
                $out[] = (string) $pnr;
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /** @return list<string> */
    protected function ticketNumbers(array $details): array
    {
        $out = [];
        foreach ((array) ($details['itemInfos']['AIR']['travellerInfos'] ?? []) as $t) {
            foreach ((array) ($t['ticketNumberDetails'] ?? []) as $ticket) {
                $out[] = (string) $ticket;
            }
        }

        return array_values(array_filter($out));
    }

    /** Latest cancellation at TripJack: status, charges and refund, or null. */
    protected function latestAmendment(string $bookingId, ?array $details = null): ?array
    {
        $saved = $this->recall("flight:amendment:{$bookingId}")['amendment_id'] ?? null;
        $ids = (array) (($details ?? [])['amendmentIds'] ?? []);
        $amendmentId = $saved ?? (end($ids) ?: null);
        if (! $amendmentId) {
            return null;
        }
        $a = $this->client->post('flight', '/oms/v1/air/amendment/amendment-details', ['amendmentId' => $amendmentId]);
        if (! TripJackClient::ok($a)) {
            return null;
        }

        return [
            'amendment_id' => (string) $amendmentId,
            'status' => (string) ($a['amendmentStatus'] ?? 'REQUESTED'),
            'charges' => isset($a['amendmentCharges']) ? self::money($a['amendmentCharges']) : null,
            'refund_amount' => isset($a['refundableAmount']) ? self::money($a['refundableAmount']) : null,
        ];
    }

    protected function refundable(array $fareDetails): bool
    {
        return (int) ($fareDetails['ADULT']['rT'] ?? 0) > 0;
    }

    /** Fare rules as FyndMyTrip shows them, from /fms/v2/farerule. */
    protected function rules(string $flow, string $id): array
    {
        try {
            $r = $this->client->post('flight', '/fms/v2/farerule', ['flowType' => $flow, 'id' => $id], 30);
        } catch (SupplierException) {
            return [];
        }
        $out = [];
        foreach ((array) ($r['fareRule'] ?? []) as $sector => $rule) {
            foreach ((array) ($rule['tfr'] ?? []) as $policy => $bands) {
                foreach ((array) $bands as $band) {
                    $out[] = [
                        'sector' => $sector,
                        'type' => strtolower((string) $policy),
                        'airline_fee' => $band['amount'] ?? null,
                        'supplier_fee' => $band['additionalFee'] ?? null,
                        'from_hours' => $band['st'] ?? null,
                        'to_hours' => $band['et'] ?? null,
                        'period' => $band['pp'] ?? null,
                        'note' => $band['policyInfo'] ?? null,
                    ];
                }
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    protected function taxBreakup(array $taf, array $fare): array
    {
        $out = [];
        foreach ($taf as $code => $amount) {
            if ((float) $amount == 0.0) {
                continue;
            }
            $code = strtoupper((string) $code) === 'AGST' ? 'K3' : strtoupper((string) $code);
            $out[$code] = self::money((float) $amount + (float) ($out[$code] ?? 0));
        }
        if ($out === [] && (float) ($fare['TAF'] ?? 0) > 0) {
            $out['OT'] = self::money($fare['TAF']);
        }

        return $out;
    }
}
