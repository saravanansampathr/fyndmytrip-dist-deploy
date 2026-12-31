<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Exceptions\SupplierException;
use Illuminate\Support\Str;

/**
 * TripJack Hotel API v3 (reference read Dec 26).
 *
 *   listing  POST {search}/hms/v3/hotel/listing     hids (max 100) + dates + rooms
 *   pricing  POST {search}/hms/v3/hotel/pricing     one hotel's options + reviewHash
 *   review   POST {search}/hms/v3/hotel/review      {optionId, reviewHash, hid} -> bookingId
 *   book     POST {booker}/oms/v3/hotel/book        with paymentInfos = book now; without = hold
 *   confirm  POST {booker}/oms/v3/hotel/confirm-book
 *   details  POST {booker}/oms/v3/hotel/booking-details
 *   cancel   POST {booker}/oms/v3/hotel/cancel-booking/{bookingId}
 *
 * The same correlationId must go on listing, pricing and review.
 * FyndMyTrip prices hotels per room and multiplies by the rooms booked,
 * so search and price check give TripJack's total divided by the rooms.
 * Offer id: "ht~<hid>~<optionId>"; the search details behind it are kept
 * for 30 minutes (TripJack's searchId lives about 15).
 */
class TripJackHotels extends TripJackService
{
    public function search(SearchRequest $request): array
    {
        $directory = new TripJackHotelDirectory($this->client);
        $ids = $directory->hotelIds($request->origin, (int) config('suppliers.tripjack.hotel_max_per_search', 300));
        if ($ids === []) {
            if (! $directory->hasCities()) {
                logger()->warning('TripJack hotels: city list not downloaded yet; run php artisan tripjack:hotel-cities');
            }

            return [];
        }

        $rooms = $this->rooms($request);
        $context = [
            'checkIn' => $request->departureDate,
            'checkOut' => $request->returnDate ?? date('Y-m-d', strtotime($request->departureDate.' +1 day')),
            'rooms' => $rooms,
            'currency' => 'INR',
            'nationality' => (string) config('suppliers.tripjack.hotel_nationality', '106'),
            'correlationId' => Str::random(22),
        ];
        $nights = max(1, (int) round((strtotime($context['checkOut']) - strtotime($context['checkIn'])) / 86400));

        $items = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $res = $this->client->post('hotel_search', '/hms/v3/hotel/listing', $context + ['hids' => array_map('intval', $chunk), 'timeoutMs' => 13000], 30);
            if (! TripJackClient::ok($res)) {
                continue;
            }
            foreach ((array) ($res['hotels'] ?? []) as $hotel) {
                foreach ((array) ($hotel['options'] ?? []) as $option) {
                    if (empty($option['optionId'])) {
                        continue;
                    }
                    $this->remember("hotel:opt:{$option['optionId']}", $context + ['hid' => (string) $hotel['tjHotelId'], 'name' => $hotel['name'] ?? ''], 1800);
                    $items[] = $this->toItem($hotel, $option, $context, $nights, $request->origin);
                }
            }
        }

        return $items;
    }

    public function priceCheck(array $id): FareRuleResult
    {
        [$hid, $optionId] = $id + [null, null];
        $review = $this->review((string) $hid, (string) $optionId);
        $option = (array) ($review['option'] ?? []);
        $context = $this->recall("hotel:opt:{$optionId}") ?? [];
        $roomCount = max(1, count((array) ($context['rooms'] ?? [[]])));

        return new FareRuleResult(
            isStillAvailable: true,
            confirmedNetAmount: self::money((float) ($option['pricing']['totalPrice'] ?? 0) / $roomCount),
            isRefundable: (bool) ($option['cancellation']['isRefundable'] ?? false),
            rules: $this->cancellationRules($option),
            taxBreakup: array_filter([
                'TAX' => (float) ($option['pricing']['taxes'] ?? 0) > 0 ? self::money($option['pricing']['taxes']) : null,
                'MF' => (float) ($option['pricing']['mf'] ?? 0) > 0 ? self::money($option['pricing']['mf']) : null,
                'MFT' => (float) ($option['pricing']['mft'] ?? 0) > 0 ? self::money($option['pricing']['mft']) : null,
            ]),
        );
    }

    public function hold(array $id, array $passengers): BookingHoldResult
    {
        [$hid, $optionId] = $id + [null, null];
        $review = $this->review((string) $hid, (string) $optionId);
        $option = (array) ($review['option'] ?? []);
        $bookingId = (string) $review['bookingId'];
        $amount = (float) ($option['pricing']['totalPrice'] ?? 0);
        $context = $this->recall("hotel:opt:{$optionId}") ?? [];
        $payload = $this->bookPayload($bookingId, $passengers, (array) ($context['rooms'] ?? []), $option);

        if (filter_var($review['onholdAllowed'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $book = $this->client->post('hotel_book', '/oms/v3/hotel/book', $payload, 90);
            TripJackClient::expectOk($book, 'hotel hold');
            $this->remember("hotel:{$bookingId}", ['mode' => 'held', 'amount' => $amount], 86400 * 7);
            $deadline = $option['cancellation']['deadlineDateTime'] ?? null;
            $expires = $deadline ? new \DateTimeImmutable((string) $deadline) : new \DateTimeImmutable('+30 minutes');
        } else {
            // TripJack: "call Book immediately after a successful Review" -
            // the review stays usable only a short while.
            $this->remember("hotel:{$bookingId}", ['mode' => 'instant', 'amount' => $amount, 'payload' => $payload], 900);
            $expires = new \DateTimeImmutable('+10 minutes');
        }

        return new BookingHoldResult(
            supplierBookingRef: TripJackRef::make('hotel', $bookingId),
            holdExpiresAt: $expires,
            netAmount: self::money($amount),
        );
    }

    public function confirm(array $ref): BookingConfirmResult
    {
        $bookingId = $ref[0];
        $state = $this->recall("hotel:{$bookingId}") ?? [];
        $current = $this->detailsOrNull($bookingId);
        $status = strtoupper((string) ($current['order']['status'] ?? ''));

        if (! in_array($status, ['SUCCESS', 'PENDING', 'IN_PROGRESS', 'PAYMENT_SUCCESS'], true) && empty($state['paid'])) {
            $amount = (float) ($state['amount'] ?? $current['order']['amount'] ?? 0);
            if ($status === 'ON_HOLD' || ($state['mode'] ?? null) === 'held') {
                $paid = $this->client->post('hotel_book', '/oms/v3/hotel/confirm-book', ['bookingId' => $bookingId, 'paymentInfos' => [['amount' => $amount]]], 120);
            } elseif (($state['mode'] ?? null) === 'instant' && ! empty($state['payload'])) {
                $paid = $this->client->post('hotel_book', '/oms/v3/hotel/book', $state['payload'] + ['paymentInfos' => [['amount' => $amount]]], 120);
            } else {
                throw new SupplierException(TripJackClient::CODE, "TripJack hotel {$bookingId}: the room review ended before payment, so nothing was booked. Search again.");
            }
            TripJackClient::expectOk($paid, 'hotel booking');
            $this->remember("hotel:{$bookingId}", ['mode' => $state['mode'] ?? 'held', 'amount' => $amount, 'paid' => true], 86400 * 30);
        }

        // TripJack: poll booking details every 5 seconds, up to 180 seconds.
        $details = $this->poll(fn () => $this->details($bookingId),
            fn ($d) => ! in_array(strtoupper((string) ($d['order']['status'] ?? '')), ['IN_PROGRESS', 'PAYMENT_SUCCESS', 'PAYMENT_PENDING', 'PENDING', ''], true));
        $status = strtoupper((string) ($details['order']['status'] ?? ''));
        $confirmation = $details['itemInfos']['HOTEL']['hInfo']['ops'][0]['bookingRef'] ?? $details['itemInfos']['HOTEL']['supplierBookingId'] ?? null;

        return new BookingConfirmResult(
            supplierBookingRef: TripJackRef::make('hotel', $bookingId),
            isTicketed: $status === 'SUCCESS',
            ticketNumbers: array_values(array_filter([$bookingId, $confirmation ? (string) $confirmation : null])),
        );
    }

    public function retrieve(array $ref): array
    {
        $details = $this->details($ref[0]);
        $details['fmt'] = [
            'status' => $details['order']['status'] ?? null,
            'amount' => $details['order']['amount'] ?? null,
            'refund' => in_array(strtoupper((string) ($details['order']['status'] ?? '')), ['CANCELLED', 'CANCELLATION_PENDING'], true)
                ? ['status' => $details['order']['status']] : null,
        ];

        return $details;
    }

    public function cancel(array $ref): bool
    {
        $res = $this->client->post('hotel_book', '/oms/v3/hotel/cancel-booking/'.rawurlencode($ref[0]), [], 60);

        return TripJackClient::ok($res);
    }

    public function refundStatus(array $ref): string
    {
        return match (strtoupper((string) ($this->details($ref[0])['order']['status'] ?? ''))) {
            'CANCELLED' => 'processed',
            'CANCELLATION_PENDING' => 'pending',
            default => 'none',
        };
    }

    // ---- helpers ----------------------------------------------------------

    /** @return list<array{adults:int, children?:int, childAge?:list<int>}> */
    protected function rooms(SearchRequest $request): array
    {
        $rooms = [];
        foreach ((array) ($request->extra['rooms'] ?? []) as $r) {
            $room = ['adults' => max(1, min(6, (int) ($r['adults'] ?? 1)))];
            $ages = array_values(array_map('intval', (array) ($r['child_ages'] ?? [])));
            if ($ages !== []) {
                $room['children'] = count($ages);
                $room['childAge'] = $ages;
            }
            $rooms[] = $room;
        }

        return $rooms ?: [['adults' => max(1, min(6, $request->passengerCount))]];
    }

    protected function toItem(array $hotel, array $option, array $context, int $nights, string $city): SearchResultItem
    {
        $roomCount = max(1, count($context['rooms']));
        $roomName = $option['roomInfo'][0]['name'] ?? 'Room';
        $name = (string) ($hotel['name'] ?? 'Hotel');

        return new SearchResultItem(
            supplierCode: TripJackClient::CODE,
            externalId: TripJackRef::make('hotel', (string) $hotel['tjHotelId'], (string) $option['optionId']),
            netAmount: self::money((float) ($option['pricing']['totalPrice'] ?? 0) / $roomCount),
            currency: (string) ($option['pricing']['currency'] ?? 'INR'),
            carrierOrProvider: $name,
            fareBasis: (string) $roomName,
            segments: [[
                'sequence' => 1,
                'origin' => $city,
                'destination' => $name,
                'departure_at' => $context['checkIn'].'T14:00:00',
                'arrival_at' => $context['checkOut'].'T11:00:00',
                'carrier_or_provider' => $name,
                'fare_basis' => $roomName,
            ]],
            raw: [
                'tj_hotel_id' => (string) $hotel['tjHotelId'],
                'option_type' => $option['optionType'] ?? null,
                'commercial' => $option['commercial'] ?? null,
                'compliance' => $option['compliance'] ?? null,
                'inclusions' => $option['inclusions'] ?? [],
            ],
            isRefundable: (bool) ($option['cancellation']['isRefundable'] ?? false),
            mealPlan: $option['mealBasis'] ?? null,
            nights: $nights,
            hotelContent: ['name' => $name, 'tj_hotel_id' => (string) $hotel['tjHotelId']],
            roomContent: ['name' => $roomName, 'inclusions' => $option['inclusions'] ?? []],
        );
    }

    protected function review(string $hid, string $optionId): array
    {
        $cached = $this->recall("hotel:review:{$optionId}");
        if ($cached) {
            return $cached;
        }
        $context = $this->recall("hotel:opt:{$optionId}");
        if (! $context) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack hotel search expired. Search again.', SupplierException::PRICE_CHANGED);
        }
        $common = ['correlationId' => $context['correlationId']];
        $pricing = TripJackClient::expectOk($this->client->post('hotel_search', '/hms/v3/hotel/pricing', $common + [
            'hid' => $hid,
            'checkIn' => $context['checkIn'],
            'checkOut' => $context['checkOut'],
            'rooms' => $context['rooms'],
            'currency' => $context['currency'],
            'nationality' => $context['nationality'],
            'timeoutMs' => 13000,
        ], 30), 'hotel pricing');

        $found = collect((array) ($pricing['options'] ?? []))->firstWhere('optionId', $optionId);
        if (! $found) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack no longer offers this room.', SupplierException::PRICE_CHANGED);
        }

        $review = TripJackClient::expectOk($this->client->post('hotel_search', '/hms/v3/hotel/review', $common + [
            'optionId' => $optionId,
            'reviewHash' => $pricing['reviewHash'] ?? null,
            'hid' => $hid,
        ], 30), 'hotel review', SupplierException::PRICE_CHANGED);
        if (empty($review['bookingId'])) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack hotel review gave no booking id.');
        }
        $this->remember("hotel:review:{$optionId}", $review, 300);

        return $review;
    }

    protected function bookPayload(string $bookingId, array $guests, array $rooms, array $option): array
    {
        $rooms = $rooms ?: [['adults' => max(1, count($guests))]];
        $adults = array_values(array_filter($guests, fn ($g) => (int) ($g['age'] ?? 30) >= 18));
        $children = array_values(array_filter($guests, fn ($g) => (int) ($g['age'] ?? 30) < 18));
        $panNeeded = (bool) ($option['compliance']['panRequired'] ?? false);
        $passportNeeded = (bool) ($option['compliance']['passportRequired'] ?? false);

        $roomTravellers = [];
        foreach ($rooms as $r => $room) {
            $list = [];
            for ($i = 0; $i < (int) $room['adults']; $i++) {
                $g = array_shift($adults) ?? array_shift($children) ?? ($guests[0] ?? ['name' => 'Guest']);
                $list[] = $this->traveller($g, 'ADULT', $panNeeded && $r === 0 && $i === 0, $passportNeeded);
            }
            for ($i = 0; $i < (int) ($room['children'] ?? 0); $i++) {
                $g = array_shift($children) ?? ['name' => 'Child Guest'];
                $list[] = $this->traveller($g, 'CHILD', false, $passportNeeded);
            }
            $roomTravellers[] = ['travellerInfo' => $list];
        }
        $contact = $this->contact($guests);

        return [
            'bookingId' => $bookingId,
            'roomTravellerInfo' => $roomTravellers,
            'deliveryInfo' => ['emails' => [$contact['email']], 'contacts' => [$contact['phone']], 'code' => [$contact['code'] ?: '+91']],
            'type' => 'HOTEL',
        ];
    }

    protected function traveller(array $guest, string $type, bool $panNeeded, bool $passportNeeded): array
    {
        [$first, $last] = $this->names($guest);
        $female = in_array(strtolower((string) ($guest['gender'] ?? '')), ['female', 'f'], true);
        $t = ['ti' => $type === 'ADULT' ? ($female ? 'Ms' : 'Mr') : ($female ? 'Miss' : 'Master'), 'pt' => $type, 'fN' => $first, 'lN' => $last];
        if (! empty($guest['pan'])) {
            $t['pan'] = strtoupper((string) $guest['pan']);
        } elseif ($panNeeded) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack needs the lead guest\'s PAN for this room.');
        }
        if (! empty($guest['passport_number'])) {
            $t['pNum'] = (string) $guest['passport_number'];
        } elseif ($passportNeeded) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack needs passport details for every guest at this hotel.');
        }

        return $t;
    }

    protected function cancellationRules(array $option): array
    {
        return array_map(fn ($p) => [
            'type' => 'cancellation',
            'from' => $p['from'] ?? null,
            'to' => $p['to'] ?? null,
            'charge' => isset($p['amount']) ? self::money($p['amount']) : null,
        ], (array) ($option['cancellation']['penalties'] ?? []));
    }

    protected function details(string $bookingId): array
    {
        return TripJackClient::expectOk($this->client->post('hotel_book', '/oms/v3/hotel/booking-details', ['bookingId' => $bookingId]), 'hotel booking details');
    }

    protected function detailsOrNull(string $bookingId): ?array
    {
        try {
            $d = $this->client->post('hotel_book', '/oms/v3/hotel/booking-details', ['bookingId' => $bookingId]);
        } catch (SupplierException) {
            return null;
        }

        return TripJackClient::ok($d) ? $d : null;
    }
}
