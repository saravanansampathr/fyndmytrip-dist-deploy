<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * TripJack Bus API v1 (reference read Dec 26). All paths sit under the
 * base path in config (docs: "/api/v1, to be confirmed").
 *
 *   cities        GET  /cities?q=           city name -> TripJack city id
 *   search        POST /search              buses with boarding / dropping point ids
 *   seat layout   GET  /seats/{tjBusId}     real seat ids, availability, per-seat fare
 *   lock          POST /seats/lock          10-minute seat hold, passengers in the cart
 *   checkout      POST /booking             cartId -> bookingId (PAYMENT_PENDING)
 *   pay           POST /payment/create      wallet debit; ticket CONFIRMED with a pnr
 *   details       GET  /booking/{id}
 *   cancel        POST /cancellation        refund to the TripJack wallet
 *   balance       GET  /payment/balance
 *
 * hold() locks the seats and checks out (no money moves); confirm() pays.
 *
 * Seats: FyndMyTrip's seat chart is drawn by FyndMyTrip itself, so the seat
 * numbers a customer picks may not exist on the real coach. A picked
 * number that TripJack also has (and is free) is used as is; otherwise the
 * next free real seats are taken, and the real seat numbers come back with
 * the ticket. See docs/suppliers/tripjack.md: the seat chart should show
 * TripJack's real layout before buses are switched on for customers.
 */
class TripJackBuses extends TripJackService
{
    public function search(SearchRequest $request): array
    {
        $from = $this->cityId($request->origin);
        $to = $this->cityId($request->destination);
        if (! $from || ! $to) {
            return [];
        }
        $res = TripJackClient::expectOk($this->client->post('bus', $this->path('/search'), [
            'sourceCityId' => $from, 'destCityId' => $to, 'travelDate' => $request->departureDate,
        ], 40), 'bus search');

        $items = [];
        foreach ((array) ($res['data']['buses'] ?? []) as $bus) {
            if (empty($bus['tjBusId']) || (int) ($bus['seatsAvailable'] ?? 1) < max(1, $request->passengerCount)) {
                continue;
            }
            $boarding = array_values((array) ($bus['boardingPoints'] ?? []));
            $dropping = array_values((array) ($bus['droppingPoints'] ?? []));
            $this->remember('bus:'.$bus['tjBusId'], ['bus' => $bus], 900);

            $date = (string) ($bus['departureDate'] ?? $request->departureDate);
            $arrivalDate = (string) ($bus['arrivalDate'] ?? (($bus['arrivalTime'] ?? '') < ($bus['departureTime'] ?? '') ? date('Y-m-d', strtotime($date.' +1 day')) : $date));
            $departAt = $date.'T'.($bus['departureTime'] ?? '00:00').':00';
            $arriveAt = $arrivalDate.'T'.($bus['arrivalTime'] ?? '00:00').':00';
            // Same shape as the other bus suppliers ('point', 'time'), plus TripJack's id.
            $point = fn ($p) => ['point' => (string) ($p['name'] ?? ''), 'time' => $p['time'] ?? null, 'id' => (string) ($p['id'] ?? ''), 'address' => $p['address'] ?? null];

            $items[] = new SearchResultItem(
                supplierCode: TripJackClient::CODE,
                externalId: TripJackRef::make('bus', (string) $bus['tjBusId']),
                netAmount: self::money($bus['price'] ?? 0),
                currency: 'INR',
                carrierOrProvider: (string) ($bus['name'] ?? $bus['operator'] ?? 'Bus'),
                fareBasis: (string) ($bus['busTypeName'] ?? ''),
                segments: [[
                    'sequence' => 1,
                    'origin' => $request->origin,
                    'destination' => $request->destination,
                    'departure_at' => $departAt,
                    'arrival_at' => $arriveAt,
                    'carrier_or_provider' => $bus['name'] ?? null,
                    'fare_basis' => $bus['busTypeName'] ?? null,
                ]],
                raw: ['cancellation_policy' => $bus['cancellationPolicy'] ?? null, 'partial_cancel' => $bus['isPartialCancellationAllowed'] ?? null],
                durationMinutes: $this->minutes((string) ($bus['duration'] ?? '')) ?? (int) round((strtotime($arriveAt) - strtotime($departAt)) / 60),
                seatsAvailable: isset($bus['seatsAvailable']) ? (int) $bus['seatsAvailable'] : null,
                busType: (string) ($bus['busTypeName'] ?? ''),
                boardingPoint: $boarding[0]['name'] ?? null,
                droppingPoint: $dropping[0]['name'] ?? null,
                isAc: isset($bus['isAC']) ? (bool) $bus['isAC'] : null,
                seatType: ! empty($bus['isSleeper']) ? (! empty($bus['isSeater']) ? 'seat_cum_sleeper' : 'sleeper') : 'seater',
                boardingPoints: array_map($point, $boarding),
                droppingPoints: array_map($point, $dropping),
            );
        }

        return $items;
    }

    public function priceCheck(array $id): FareRuleResult
    {
        $bus = $this->bus($id[0] ?? '');
        $layout = $this->layout($id[0], $bus);
        $free = array_filter($layout, fn ($s) => ! empty($s['isAvailable']));
        $cheapest = $free ? min(array_map(fn ($s) => (float) ($s['price'] ?? 0), $free)) : (float) ($bus['price'] ?? 0);

        return new FareRuleResult(
            isStillAvailable: $free !== [],
            confirmedNetAmount: self::money($cheapest),
            isRefundable: (bool) ($bus['cancellationPolicy'] ?? false),
            rules: array_values(array_filter([is_string($bus['cancellationPolicy'] ?? null) ? $bus['cancellationPolicy'] : null])),
        );
    }

    public function hold(array $id, array $passengers): BookingHoldResult
    {
        $tjBusId = (string) ($id[0] ?? '');
        $bus = $this->bus($tjBusId);
        [$bp, $dp] = $this->points($bus, $passengers);
        $seats = $this->pickSeats($this->layout($tjBusId, $bus, $bp, $dp), $passengers);
        $contact = $this->contact($passengers);
        $mobile = substr(preg_replace('/\D/', '', $contact['phone']), -10);

        $travellers = [];
        foreach (array_values($passengers) as $i => $p) {
            [$first, $last] = $this->names($p);
            $gender = strtoupper((string) ($p['gender'] ?? 'male'));
            $travellers[] = array_filter([
                'seatId' => $seats[$i]['id'],
                'seatNumber' => $seats[$i]['number'],
                'title' => $this->title($p, $gender),
                'firstName' => preg_replace('/[^A-Za-z ]/', '', $first),
                'lastName' => preg_replace('/[^A-Za-z .]/', '', $last),
                'age' => max(4, (int) ($p['age'] ?? 30)),
                'gender' => in_array($gender, ['MALE', 'FEMALE'], true) ? $gender : 'OTHER',
                'mobile' => $mobile,
                'email' => $contact['email'],
                'isPrimaryPassenger' => $i === 0,
            ], fn ($v) => $v !== null && $v !== '');
        }

        $lock = TripJackClient::expectOk($this->client->post('bus', $this->path('/seats/lock'), [
            'tjBusId' => $tjBusId,
            'seatIds' => array_column($seats, 'id'),
            'boardingPointId' => (int) $bp,
            'droppingPointId' => (int) $dp,
            'passengers' => $travellers,
            'agentMarkup' => 0,
        ]), 'bus seat lock', SupplierException::PRICE_CHANGED);
        $cartId = (string) ($lock['data']['cartId'] ?? '');
        $net = $lock['data']['pricing']['total']['agentNetPayable'] ?? null;

        $checkout = TripJackClient::expectOk($this->client->post('bus', $this->path('/booking'), [
            'cartId' => $cartId,
            'paymentMode' => 'WALLET',
            'agentEmailId' => $this->client->credential('booking_email', $contact['email']),
            'agentMobileNo' => substr(preg_replace('/\D/', '', (string) $this->client->credential('booking_phone', $mobile)), -10),
        ]), 'bus checkout');
        $booking = $checkout['data'][0] ?? $checkout['data'] ?? [];
        $bookingId = (string) ($booking['bookingId'] ?? '');
        if ($bookingId === '') {
            throw new SupplierException(TripJackClient::CODE, 'TripJack bus checkout gave no booking id.');
        }
        $amount = $booking['pricing']['agentNetPayable'] ?? $booking['totalAmount'] ?? $net;
        $this->remember("bus:booking:{$bookingId}", [
            'amount' => $amount,
            'seats' => array_column($seats, 'number'),
            'seat_ids' => array_column($seats, 'id'),
            'lock_id' => $lock['data']['lockId'] ?? null,
        ], 86400 * 400);

        return new BookingHoldResult(
            supplierBookingRef: TripJackRef::make('bus', $bookingId),
            holdExpiresAt: new \DateTimeImmutable('+9 minutes'),
            netAmount: self::money($amount),
        );
    }

    public function confirm(array $ref): BookingConfirmResult
    {
        $bookingId = (string) ($ref[0] ?? '');
        $details = $this->details($bookingId);
        $status = strtoupper((string) ($details['data']['status'] ?? ''));
        if ($status === 'PAYMENT_PENDING') {
            $saved = $this->recall("bus:booking:{$bookingId}") ?? [];
            $amount = $saved['amount'] ?? $details['data']['pricing']['agentNetPayable'] ?? $details['data']['totalAmount'] ?? null;
            TripJackClient::expectOk($this->client->post('bus', $this->path('/payment/create'), [
                'bookingId' => $bookingId, 'paymentMedium' => 'WALLET', 'amount' => (float) $amount,
            ], 60), 'bus payment');
            $details = $this->poll(fn () => $this->details($bookingId), fn ($d) => in_array(strtoupper((string) ($d['data']['status'] ?? '')), ['CONFIRMED', 'FAILED', 'CANCELLED', 'EXPIRED'], true));
            $status = strtoupper((string) ($details['data']['status'] ?? ''));
        }
        if (in_array($status, ['FAILED', 'CANCELLED', 'EXPIRED'], true)) {
            throw new SupplierException(TripJackClient::CODE, "TripJack bus booking {$bookingId} is {$status}.");
        }
        $seats = $this->recall("bus:booking:{$bookingId}")['seats'] ?? [];

        return new BookingConfirmResult(
            supplierBookingRef: TripJackRef::make('bus', $bookingId),
            isTicketed: $status === 'CONFIRMED',
            ticketNumbers: array_values(array_filter(array_merge([$details['data']['pnr'] ?? null], array_map(fn ($s) => 'Seat '.$s, $seats)))),
        );
    }

    public function retrieve(array $ref): array
    {
        $bookingId = (string) ($ref[0] ?? '');
        $details = $this->details($bookingId);
        $cancel = $this->recall("bus:cancel:{$bookingId}");
        $details['fmt'] = [
            'status' => $details['data']['status'] ?? null,
            'amount' => $details['data']['pricing']['agentNetPayable'] ?? $details['data']['totalAmount'] ?? null,
            'pnrs' => array_values(array_filter([$details['data']['pnr'] ?? null])),
            'refund' => $cancel,
        ];

        return $details;
    }

    public function cancel(array $ref): bool
    {
        $bookingId = (string) ($ref[0] ?? '');
        $details = $this->details($bookingId);
        $status = strtoupper((string) ($details['data']['status'] ?? ''));
        if (in_array($status, ['CANCELLED', 'FAILED', 'EXPIRED'], true)) {
            return true;
        }
        if ($status === 'PAYMENT_PENDING') {
            // Not paid, so nothing to refund: TripJack's 10-minute seat lock
            // simply lapses and the unpaid booking expires.
            return true;
        }
        $res = $this->client->post('bus', $this->path('/cancellation'), [
            'bookingId' => $bookingId, 'reason' => 'Cancelled by FyndMyTrip on the traveller\'s request',
        ]);
        if (! TripJackClient::ok($res)) {
            return false;
        }
        $this->remember("bus:cancel:{$bookingId}", [
            'status' => $res['data']['cancellationStatus'] ?? null,
            'refund_amount' => $res['data']['refundAmount'] ?? null,
            'reference' => $res['data']['refundRefId'] ?? null,
        ], 86400 * 400);

        return true;
    }

    public function refundStatus(array $ref): string
    {
        $c = $this->recall('bus:cancel:'.($ref[0] ?? ''));

        return match (strtoupper((string) ($c['status'] ?? ''))) {
            'SUCCESS' => 'processed',
            '' => 'none',
            default => 'pending',
        };
    }

    public function balance(): array
    {
        $res = TripJackClient::expectOk($this->client->get('bus', $this->path('/payment/balance')), 'bus wallet balance');

        return ['total' => $res['data']['totalBalance'] ?? $res['data']['walletBalance'] ?? 0];
    }

    // ---- helpers ----------------------------------------------------------

    protected function path(string $path): string
    {
        return rtrim((string) config('suppliers.tripjack.bus_base_path', '/api/v1'), '/').$path;
    }

    protected function cityId(string $name): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $key = 'bus:city:'.strtolower($name);
        if ($hit = $this->recall($key)) {
            return $hit['id'];
        }
        $res = $this->client->get('bus', $this->path('/cities'), ['q' => $name, 'limit' => 10]);
        $cities = (array) ($res['data'] ?? []);
        $match = collect($cities)->first(fn ($c) => strcasecmp((string) ($c['name'] ?? ''), $name) === 0) ?? ($cities[0] ?? null);
        if (! $match || empty($match['id'])) {
            return null;
        }
        $this->remember($key, ['id' => (string) $match['id']], 86400 * 30);

        return (string) $match['id'];
    }

    protected function bus(string $tjBusId): array
    {
        $saved = $this->recall('bus:'.$tjBusId);
        if (! $saved) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack bus search expired. Search again.', SupplierException::PRICE_CHANGED);
        }

        return $saved['bus'];
    }

    /** @return array{0: string, 1: string} boarding and dropping point ids */
    protected function points(array $bus, array $passengers): array
    {
        $pick = function (array $list, ?string $wanted): string {
            foreach ($list as $p) {
                if ($wanted !== null && (strcasecmp((string) ($p['name'] ?? ''), $wanted) === 0 || (string) ($p['id'] ?? '') === $wanted)) {
                    return (string) $p['id'];
                }
            }

            return (string) ($list[0]['id'] ?? '');
        };
        $first = $passengers[0] ?? [];

        return [
            $pick((array) ($bus['boardingPoints'] ?? []), $first['boarding_point'] ?? null),
            $pick((array) ($bus['droppingPoints'] ?? []), $first['dropping_point'] ?? null),
        ];
    }

    /** Flat list of seats from TripJack's lower and upper deck rows. */
    public function layout(string $tjBusId, ?array $bus = null, ?string $bp = null, ?string $dp = null): array
    {
        $bus ??= $this->bus($tjBusId);
        [$bp, $dp] = [$bp ?? (string) ($bus['boardingPoints'][0]['id'] ?? ''), $dp ?? (string) ($bus['droppingPoints'][0]['id'] ?? '')];
        $res = TripJackClient::expectOk($this->client->get('bus', $this->path('/seats/'.rawurlencode($tjBusId)), array_filter(['bpId' => $bp, 'dpId' => $dp])), 'bus seat layout');
        $seats = [];
        foreach (['lowerDeck', 'upperDeck'] as $deck) {
            foreach ((array) ($res['data'][$deck] ?? []) as $row) {
                foreach ((array) ($row['seats'] ?? []) as $seat) {
                    $seats[] = $seat;
                }
            }
        }

        return $seats;
    }

    /** @return array<int, array{id: string, number: string}> one real seat per passenger */
    protected function pickSeats(array $layout, array $passengers): array
    {
        $free = array_values(array_filter($layout, fn ($s) => ! empty($s['isAvailable'])));
        $taken = [];
        $chosen = [];
        $fits = fn ($seat, $p) => in_array(strtolower((string) ($seat['gender'] ?? 'none')), ['none', '', strtolower((string) ($p['gender'] ?? ''))], true);

        foreach (array_values($passengers) as $i => $p) {
            $wanted = strtoupper(trim((string) ($p['seat_number'] ?? '')));
            foreach ($free as $seat) {
                if (! isset($taken[$seat['id']]) && $wanted !== '' && (strtoupper((string) $seat['number']) === $wanted || strtoupper((string) $seat['id']) === $wanted) && $fits($seat, $p)) {
                    $chosen[$i] = ['id' => (string) $seat['id'], 'number' => (string) ($seat['number'] ?? $seat['id'])];
                    $taken[$seat['id']] = true;
                    break;
                }
            }
        }
        foreach (array_values($passengers) as $i => $p) {
            if (isset($chosen[$i])) {
                continue;
            }
            foreach ($free as $seat) {
                if (! isset($taken[$seat['id']]) && $fits($seat, $p)) {
                    $chosen[$i] = ['id' => (string) $seat['id'], 'number' => (string) ($seat['number'] ?? $seat['id'])];
                    $taken[$seat['id']] = true;
                    break;
                }
            }
            if (! isset($chosen[$i])) {
                throw new SupplierException(TripJackClient::CODE, 'Not enough free seats on this bus any more. Search again.', SupplierException::PRICE_CHANGED);
            }
        }
        ksort($chosen);

        return array_values($chosen);
    }

    protected function title(array $p, string $gender): string
    {
        $title = ucfirst(strtolower(rtrim((string) ($p['title'] ?? ''), '.')));
        if (in_array($title, ['Mr', 'Ms', 'Mrs', 'Dr'], true)) {
            return $title;
        }

        return $gender === 'FEMALE' ? 'Ms' : 'Mr';
    }

    protected function minutes(string $duration): ?int
    {
        if (! preg_match('/(?:(\d+)\s*h)?\s*(?:(\d+)\s*m)?/i', $duration, $m) || ($m[0] ?? '') === '') {
            return null;
        }

        return ((int) ($m[1] ?? 0)) * 60 + (int) ($m[2] ?? 0);
    }

    protected function details(string $bookingId): array
    {
        return TripJackClient::expectOk($this->client->get('bus', $this->path('/booking/'.rawurlencode($bookingId))), 'bus booking details');
    }
}
