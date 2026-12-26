<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * TripJack Cabs API v2 (reference read Dec 26).
 *
 *   places     POST /cabs/v1/google-places       typed address -> place id
 *   lat/long   POST /cabs/v1/get-lat-long        place id -> coordinates + address
 *   quotes     POST /cabs/v2/quotes              cars and fares (pickup >= 2 hours ahead)
 *   booking    POST /cabs/v2/booking             -> booking id, PAYMENT_PENDING
 *   pay        POST /cabs/v1/payment/payment-modes, then /cabs/v1/payment/create (WALLET)
 *   details    GET  /cabs/v1/booking/details?bookingIds=
 *   cancel     GET / POST /cabs/v1/amendment     charges, then CANCELLATION
 *
 * hold() creates the unpaid booking; confirm() pays from the wallet.
 * This first version offers one-way and airport transfers. Round trips and
 * multi-stop trips are left to the other cab suppliers for now, because
 * FyndMyTrip prices those by multiplying a one-way quote.
 */
class TripJackCabs extends TripJackService
{
    public function search(SearchRequest $request): array
    {
        $trip = (array) ($request->extra['trip'] ?? []);
        $type = (string) ($trip['trip_type'] ?? 'one_way');
        if (! in_array($type, ['one_way', 'airport_transfer'], true)) {
            return [];
        }
        $from = $this->location($request->origin);
        $to = $this->location($request->destination);
        if (! $from || ! $to) {
            return [];
        }
        $pickup = $request->departureDate.' '.($trip['pickup_time'] ?? '10:00');
        if (strtotime($pickup) < time() + 2 * 3600) {
            return []; // TripJack needs at least 2 hours' notice
        }
        $sameCity = strcasecmp((string) ($from['address']['city'] ?? 'a'), (string) ($to['address']['city'] ?? 'b')) === 0;
        $body = [
            'pickupDate' => $pickup,
            'origin' => $from,
            'destination' => $to,
            'journeyType' => $type === 'airport_transfer' ? 'airport_transfer' : ($sameCity ? 'local' : 'outstation'),
            'tripType' => 'oneway',
            'passengers' => max(1, min(10, $request->passengerCount)),
        ];
        $res = TripJackClient::expectOk($this->client->post('cab', '/cabs/v2/quotes', $body, 40), 'cab quotes');
        $journey = (array) ($res['data']['journeyInfo'] ?? []);
        $route = (array) ($res['data']['routeDetails'] ?? []);
        $minutes = (int) ($journey['duration'] ?? 0);
        $km = (int) preg_replace('/\D/', '', (string) ($journey['distance'] ?? '')) ?: null;
        $departAt = str_replace(' ', 'T', $pickup).':00';

        $items = [];
        foreach ((array) ($res['data']['quotesInfo'] ?? []) as $group) {
            foreach ((array) ($group['quotes'] ?? []) as $quote) {
                if (empty($quote['quotationId'])) {
                    continue;
                }
                $key = $quote['quotationId'].'~'.($quote['quoteChildId'] ?? '');
                $this->remember('cab:quote:'.$key, ['quote' => $quote, 'group' => $group, 'journey' => $journey, 'route' => $route + ['origin' => $from, 'destination' => $to]], 1800);
                $label = trim((string) ($group['label'] ?? (($group['vehicleCategory'] ?? '').' '.($group['vehicleType'] ?? ''))));
                $items[] = new SearchResultItem(
                    supplierCode: TripJackClient::CODE,
                    externalId: TripJackRef::make('cab', (string) $quote['quotationId'], (string) ($quote['quoteChildId'] ?? '')),
                    netAmount: self::money($quote['fareBreakup']['totalFare'] ?? 0),
                    currency: 'INR',
                    carrierOrProvider: 'TripJack Cabs',
                    fareBasis: $label,
                    segments: [[
                        'sequence' => 1,
                        'origin' => $request->origin,
                        'destination' => $request->destination,
                        'departure_at' => $departAt,
                        'arrival_at' => date('Y-m-d\TH:i:s', strtotime($departAt) + $minutes * 60),
                        'carrier_or_provider' => 'TripJack Cabs',
                        'fare_basis' => $label,
                        'car_type' => $label,
                        'included_km' => $km,
                    ]],
                    raw: ['similar' => $group['similarType'] ?? null, 'luggage' => $quote['luggageCount'] ?? $group['luggageCapacity'] ?? null],
                    durationMinutes: $minutes ?: null,
                    seatsAvailable: (int) ($quote['paxCount'] ?? $group['paxCapacity'] ?? 0) ?: null,
                    carType: $label.(! empty($group['similarType']) ? ' ('.$group['similarType'].')' : ''),
                    includedKm: $km,
                );
            }
        }

        return $items;
    }

    public function priceCheck(array $id): FareRuleResult
    {
        $saved = $this->quote($id);

        return new FareRuleResult(
            isStillAvailable: true,
            confirmedNetAmount: self::money($saved['quote']['fareBreakup']['totalFare'] ?? 0),
            isRefundable: true,
            rules: array_values(array_filter(array_map(fn ($p) => is_string($p) ? $p : ($p['description'] ?? null), (array) ($saved['quote']['policies'] ?? [])))),
        );
    }

    public function hold(array $id, array $passengers): BookingHoldResult
    {
        $saved = $this->quote($id);
        $quote = $saved['quote'];
        $group = $saved['group'];
        $contact = $this->contact($passengers);
        [$first, $last] = $this->names($passengers[0] ?? []);
        $fare = (float) ($quote['fareBreakup']['totalFare'] ?? 0);
        $phone = ($contact['code'] ?: '').$contact['phone'];

        $res = TripJackClient::expectOk($this->client->post('cab', '/cabs/v2/booking', array_filter([
            'journeyInfo' => $saved['journey'],
            'routeDetail' => [
                'isDomestic' => (bool) ($saved['route']['isDomestic'] ?? true),
                'origin' => $saved['route']['origin'],
                'destination' => $saved['route']['destination'],
            ],
            'addons' => [],
            'quotationInfo' => [
                'vehicleType' => $group['vehicleType'] ?? null,
                'vehicleCategory' => $group['vehicleCategory'] ?? null,
                'quoteId' => (string) $quote['quotationId'],
                'childQuoteId' => (string) ($quote['quoteChildId'] ?? $quote['quotationId']),
                'paxCount' => (int) ($quote['paxCount'] ?? $group['paxCapacity'] ?? 1),
                'luggageCount' => (int) ($quote['luggageCount'] ?? $group['luggageCapacity'] ?? 0),
                'vendorId' => $quote['vendorId'] ?? null,
            ],
            // TripJack's quote gives one total; it is sent as both net and
            // gross with no markup, and TripJack answers with the amount it
            // will actually debit (priceBreakup.agentNetPayable).
            'pricingInfo' => [
                'netAmount' => number_format($fare, 2, '.', ''),
                'addonsPrice' => '0.00',
                'agentMarkup' => 0,
                'agentMarkupSplitup' => ['onwardJourneyMarkup' => 0, 'returnJourneyMarkup' => 0],
                'grossAmount' => number_format($fare, 2, '.', ''),
            ],
            'passengerDetail' => array_filter([
                'firstName' => $first,
                'lastName' => $last,
                'email' => $contact['email'],
                'phone' => $phone,
                'flightDetails' => ! empty($passengers[0]['flight_number']) ? ['number' => $passengers[0]['flight_number']] : null,
            ]),
            'consent' => 'yes',
            'agentEmail' => $this->client->credential('booking_email', $contact['email']),
            'agentPhone' => $this->client->credential('booking_phone', $phone),
            'agentId' => $this->client->credential('pay_user_id') ? (int) $this->client->credential('pay_user_id') : null,
            'vendorId' => $quote['vendorId'] ?? null,
        ], fn ($v) => $v !== null), 60), 'cab booking');

        $bookingId = (string) ($res['data']['id'] ?? $res['data']['priceBreakup']['bookingId'] ?? '');
        if ($bookingId === '') {
            throw new SupplierException(TripJackClient::CODE, 'TripJack cab booking gave no booking id.');
        }
        $amount = $res['data']['priceBreakup']['agentNetPayable'] ?? $res['data']['totalPrice'] ?? $fare;
        $this->remember("cab:booking:{$bookingId}", ['amount' => $amount, 'tracking' => $res['data']['trackingLink'] ?? null], 86400 * 400);

        return new BookingHoldResult(
            supplierBookingRef: TripJackRef::make('cab', $bookingId),
            holdExpiresAt: new \DateTimeImmutable('+20 minutes'),
            netAmount: self::money($amount),
        );
    }

    public function confirm(array $ref): BookingConfirmResult
    {
        $bookingId = (string) ($ref[0] ?? '');
        $order = $this->order($bookingId);
        if (strtoupper((string) ($order['paymentStatus'] ?? '')) !== 'SUCCESS') {
            $amount = (float) ($this->recall("cab:booking:{$bookingId}")['amount'] ?? $order['amount'] ?? 0);
            $modes = TripJackClient::expectOk($this->client->post('cab', '/cabs/v1/payment/payment-modes', [
                'bookingId' => $bookingId, 'amount' => $amount, 'ipncl' => false, 'skipProductCheck' => false,
            ]), 'cab payment modes');
            $payUser = $modes['data']['payUserId'] ?? $modes['data']['userId'] ?? $this->client->credential('pay_user_id');
            if (! $payUser) {
                throw new SupplierException(TripJackClient::CODE, 'TripJack gave no paying user for cab booking '.$bookingId.'; save the TripJack user id with the credentials.');
            }
            TripJackClient::expectOk($this->client->post('cab', '/cabs/v1/payment/create', [
                'amount' => $amount,
                'payUserId' => (string) $payUser,
                'paymentMedium' => 'WALLET',
                'bookingId' => $bookingId,
                'opType' => 'DEBIT',
                'product' => 'CAB',
                'transactionType' => 'PAID_FOR_ORDER',
            ], 60), 'cab payment');
            $order = $this->poll(fn () => $this->order($bookingId), fn ($o) => strtoupper((string) ($o['paymentStatus'] ?? '')) !== 'PENDING');
        }
        $paid = strtoupper((string) ($order['paymentStatus'] ?? '')) === 'SUCCESS';
        if (! $paid && in_array(strtoupper((string) ($order['paymentStatus'] ?? '')), ['FAILED', 'FAILURE'], true)) {
            throw new SupplierException(TripJackClient::CODE, "TripJack cab payment failed for {$bookingId}.");
        }

        return new BookingConfirmResult(
            supplierBookingRef: TripJackRef::make('cab', $bookingId),
            isTicketed: $paid,
            ticketNumbers: [$bookingId],
        );
    }

    public function retrieve(array $ref): array
    {
        $bookingId = (string) ($ref[0] ?? '');
        $order = $this->order($bookingId);

        return ['data' => $order, 'fmt' => [
            'status' => $order['status'] ?? null,
            'amount' => $order['amount'] ?? null,
            'tracking_link' => $order['trackingLink'] ?? null,
            'refund' => $this->recall("cab:cancel:{$bookingId}"),
        ]];
    }

    public function cancel(array $ref): bool
    {
        $bookingId = (string) ($ref[0] ?? '');
        $order = $this->order($bookingId);
        if (strtoupper((string) ($order['paymentStatus'] ?? '')) !== 'SUCCESS') {
            return true; // never paid: the pending booking lapses
        }
        if (str_contains(strtoupper((string) ($order['status'] ?? '')), 'CANCEL')) {
            return true;
        }
        $res = $this->client->post('cab', '/cabs/v1/amendment', ['bookingId' => $bookingId, 'amendmentType' => 'CANCELLATION']);
        if (! TripJackClient::ok($res)) {
            return false;
        }
        $data = (array) ($res['data']['amendment'] ?? $res['data'] ?? []);
        $this->remember("cab:cancel:{$bookingId}", [
            'status' => $data['amendStatus'] ?? 'REQUESTED',
            'refund_amount' => $data['refundAmount'] ?? null,
            'reference' => $data['refundRefId'] ?? null,
        ], 86400 * 400);

        return true;
    }

    public function refundStatus(array $ref): string
    {
        $c = $this->recall('cab:cancel:'.($ref[0] ?? ''));

        return match (strtoupper((string) ($c['status'] ?? ''))) {
            'SUCCESS', 'COMPLETED', 'PROCESSED' => 'processed',
            '' => 'none',
            default => 'pending',
        };
    }

    // ---- helpers ----------------------------------------------------------

    protected function quote(array $id): array
    {
        $saved = $this->recall('cab:quote:'.($id[0] ?? '').'~'.($id[1] ?? ''));
        if (! $saved) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack cab quote expired. Search again.', SupplierException::PRICE_CHANGED);
        }

        return $saved;
    }

    /** Typed address -> TripJack LocationDto, cached for a month. */
    protected function location(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $key = 'cab:place:'.md5(strtolower($text));
        if ($hit = $this->recall($key)) {
            return $hit;
        }
        $places = $this->client->post('cab', '/cabs/v1/google-places', ['origin' => ['input' => $text]]);
        $place = $places['data']['places'][0] ?? null;
        $placeId = $place['id'] ?? $place['value'] ?? null;
        if (! $placeId) {
            return null;
        }
        $geo = $this->client->post('cab', '/cabs/v1/get-lat-long', ['origin' => ['placeId' => $placeId]]);
        $lat = $geo['data']['location']['lat'] ?? null;
        $lng = $geo['data']['location']['lng'] ?? null;
        if ($lat === null || $lng === null) {
            return null;
        }
        $dto = [
            'type' => 'location',
            'displayAddress' => (string) ($place['displayLabel'] ?? $place['name'] ?? $text),
            'lat' => (string) $lat,
            'long' => (string) $lng,
            'address' => (array) ($geo['data']['address'] ?? []),
        ];
        $this->remember($key, $dto, 86400 * 30);

        return $dto;
    }

    protected function order(string $bookingId): array
    {
        $res = TripJackClient::expectOk($this->client->get('cab', '/cabs/v1/booking/details', ['bookingIds' => $bookingId]), 'cab booking details');
        $row = $res['data'][0] ?? [];

        return (array) ($row['order'] ?? []);
    }
}
