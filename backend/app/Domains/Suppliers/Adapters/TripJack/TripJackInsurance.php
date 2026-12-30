<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Exceptions\SupplierException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * TripJack TripSafe insurance API v2 (reference read Dec 26).
 *
 *   search   POST /insurance/v2/search            dates, traveller DOBs, destinations -> searchId + plans
 *   book     POST /insurance/v2/booking           searchId + productId + travellers (+ wallet payment)
 *   details  GET  /insurance/v2/booking/{id}      policy id and certificate link per traveller
 *   cancel   POST /insurance/v2/amendment/raise, then /amendment/confirm
 *
 * TripSafe has no "hold": creating the booking with wallet payment issues
 * the policy at once. So hold() only keeps the traveller details and
 * confirm() creates the paid booking. The reference FyndMyTrip stores is
 * our own ("in~p~<uuid>"); the TripJack booking id it maps to is kept in
 * the cache for good and also returned with the policy numbers.
 */
class TripJackInsurance extends TripJackService
{
    /** Region names people pick -> TripSafe region codes (type REGION). */
    private const REGIONS = ['SCHENGEN' => 'SCH', 'EUROPE' => 'EUR', 'ASIA' => 'ASI', 'USA AND CANADA' => 'USC'];

    public function search(SearchRequest $request): array
    {
        $destination = $this->destination($request->origin);
        if (! $destination) {
            logger()->info('TripJack insurance: no country code for destination '.$request->origin);

            return [];
        }
        $ages = array_values(array_map('intval', (array) ($request->extra['traveller_ages'] ?? [])));
        $ages = $ages ?: array_fill(0, max(1, $request->passengerCount), 30);
        $start = $request->departureDate;
        $end = $request->returnDate ?? $start;
        $body = [
            'startDate' => $start,
            'endDate' => $end,
            // Priced by age: a birthday that gives each traveller's age on the start date.
            'travellerDobs' => array_map(fn ($age) => date('Y-m-d', strtotime($start.' -'.$age.' years -1 day')), array_slice($ages, 0, 10)),
            'destinations' => [$destination],
        ];
        if (($request->extra['plan_type'] ?? null) === 'student') {
            $body['planType'] = 'STUDENT';
            $body['coverageDuration'] = max(30, (int) round((strtotime($end) - strtotime($start)) / 86400) + 1);
            unset($body['endDate']);
        }

        $res = TripJackClient::expectOk($this->client->post('insurance', '/insurance/v2/search', $body, 45), 'insurance search');
        $searchId = (string) ($res['data']['searchId'] ?? '');
        $days = (int) round((strtotime($end) - strtotime($start)) / 86400) + 1;

        $items = [];
        foreach ((array) ($res['data']['productInfo'] ?? []) as $plan) {
            if (empty($plan['productId'])) {
                continue;
            }
            $this->remember("ins:plan:{$searchId}:{$plan['productId']}", ['plan' => $plan, 'search' => $body], 3600);
            $items[] = new SearchResultItem(
                supplierCode: TripJackClient::CODE,
                externalId: TripJackRef::make('insurance', $searchId, (string) $plan['productId']),
                netAmount: self::money($this->net($plan)),
                currency: 'INR',
                carrierOrProvider: (string) ($plan['insuranceProvider'] ?? 'TripSafe'),
                fareBasis: (string) ($plan['planCoverage'] ?? $plan['productId']),
                segments: [[
                    'sequence' => 1,
                    'origin' => $request->origin,
                    'destination' => $plan['regionName'] ?? $request->origin,
                    'departure_at' => $start.'T00:00:00',
                    'arrival_at' => $end.'T23:59:00',
                    'carrier_or_provider' => $plan['insuranceProvider'] ?? 'TripSafe',
                    'fare_basis' => $plan['planCoverage'] ?? null,
                ]],
                raw: [
                    'plan_type' => $plan['planType'] ?? null,
                    'benefits' => array_values(array_map(fn ($b) => $b['name'] ?? '', array_filter((array) ($plan['productBenefits'] ?? []), fn ($b) => ($b['visibility'] ?? '') === 'BANNER'))),
                    'assistance' => $plan['assistanceProviders'] ?? [],
                ],
                coverageAmount: (string) ($plan['planCoverage'] ?? ''),
                policyTermDays: $days,
            );
        }

        return $items;
    }

    public function priceCheck(array $id): FareRuleResult
    {
        [$searchId, $productId] = $id + [null, null];
        $saved = $this->recall("ins:plan:{$searchId}:{$productId}");
        if (! $saved) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack insurance search expired. Search again.', SupplierException::PRICE_CHANGED);
        }

        return new FareRuleResult(
            isStillAvailable: true,
            confirmedNetAmount: self::money($this->net($saved['plan'])),
            isRefundable: true,
            rules: [],
        );
    }

    public function hold(array $id, array $passengers): BookingHoldResult
    {
        [$searchId, $productId] = $id + [null, null];
        $saved = $this->recall("ins:plan:{$searchId}:{$productId}");
        if (! $saved) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack insurance search expired. Search again.', SupplierException::PRICE_CHANGED);
        }
        $contact = $this->contact($passengers);
        $travellers = [];
        foreach (array_values($passengers) as $i => $p) {
            [$first, $last] = $this->names($p);
            if (empty($p['dob'])) {
                throw new SupplierException(TripJackClient::CODE, 'TripSafe needs a date of birth for traveller '.($i + 1).'.');
            }
            $travellers[] = array_filter([
                'id' => $i + 1,
                'dob' => substr((string) $p['dob'], 0, 10),
                'firstName' => $first,
                'lastName' => $last,
                'emailId' => $contact['email'],
                'contactNumber' => $contact['phone'],
                'passportNumber' => $p['passport_number'] ?? $p['document_number'] ?? null,
                'gender' => isset($p['gender']) ? ucfirst(strtolower((string) $p['gender'])) : null,
                'pinCode' => $p['pin_code'] ?? $this->client->credential('booking_pincode'),
                'nomineeInfo' => [['nomineeName' => trim($first.' '.$last).' legal heir', 'nomineeRelationship' => 'LEGAL_HEIR']],
            ], fn ($v) => $v !== null && $v !== '');
        }

        $token = (string) Str::uuid();
        $amount = $this->net($saved['plan']);
        $this->remember("ins:pending:{$token}", [
            'payload' => ['searchId' => $searchId, 'productId' => $productId, 'travellerInfos' => $travellers],
            'amount' => $amount,
        ], 3600);

        return new BookingHoldResult(
            supplierBookingRef: TripJackRef::make('insurance', 'p', $token),
            holdExpiresAt: new \DateTimeImmutable('+50 minutes'),
            netAmount: self::money($amount),
        );
    }

    public function confirm(array $ref): BookingConfirmResult
    {
        $bookingId = $this->bookingIdFor($ref);
        if (! $bookingId) {
            $token = $ref[1] ?? $ref[0];
            $pending = $this->recall("ins:pending:{$token}");
            if (! $pending) {
                throw new SupplierException(TripJackClient::CODE, 'TripJack insurance details expired before payment; nothing was booked. Search again.');
            }
            $payUser = $this->client->credential('pay_user_id') ?? $this->payUserId();
            $payload = $pending['payload'] + ($payUser ? ['paymentOptions' => ['payUserId' => (string) $payUser, 'paymentMedium' => 'WALLET']] : []);
            $res = TripJackClient::expectOk($this->client->post('insurance', '/insurance/v2/booking', $payload, 90), 'insurance booking');
            $bookingId = (string) ($res['data']['bookingId'] ?? '');
            if ($bookingId === '') {
                throw new SupplierException(TripJackClient::CODE, 'TripJack insurance booking gave no booking id.');
            }
            Cache::forever($this->cacheKey("ins:booking:{$token}"), $bookingId);
            if (strtoupper((string) ($res['data']['status'] ?? '')) !== 'SUCCESS') {
                throw new SupplierException(TripJackClient::CODE, "TripJack insurance {$bookingId} was created but not paid: ".json_encode($res['data']['paymentResult'] ?? []));
            }
        }

        $details = $this->poll(fn () => $this->details($bookingId), fn ($d) => strtoupper((string) ($d['data']['status'] ?? '')) !== 'PENDING');
        $policies = array_values(array_filter(array_map(fn ($t) => $t['policyId'] ?? null,
            (array) ($details['data']['productInfo']['insuranceTravellerInfos'] ?? []))));

        return new BookingConfirmResult(
            supplierBookingRef: TripJackRef::make('insurance', ...$ref),
            isTicketed: strtoupper((string) ($details['data']['status'] ?? '')) === 'SUCCESS',
            ticketNumbers: array_merge([$bookingId], $policies),
        );
    }

    public function retrieve(array $ref): array
    {
        $bookingId = $this->bookingIdFor($ref);
        if (! $bookingId) {
            return ['fmt' => ['status' => 'NOT_BOOKED']];
        }
        $details = $this->details($bookingId);
        $details['fmt'] = ['status' => $details['data']['status'] ?? null, 'amount' => $details['data']['totalAmount'] ?? null, 'tripjack_booking_id' => $bookingId];

        return $details;
    }

    public function cancel(array $ref): bool
    {
        $bookingId = $this->bookingIdFor($ref);
        if (! $bookingId) {
            return true; // never booked at TripJack
        }
        $details = $this->details($bookingId);
        $searchId = (string) ($details['data']['searchId'] ?? '');
        $productId = (string) ($details['data']['productId'] ?? '');
        $ids = array_map(fn ($t) => ['id' => $t['id']], (array) ($details['data']['productInfo']['insuranceTravellerInfos'] ?? []));
        $raise = $this->client->post('insurance', '/insurance/v2/amendment/raise', [
            'bookingId' => $bookingId,
            'type' => 'CANCELLATION',
            'remarks' => 'Cancelled by FyndMyTrip on the traveller\'s request',
            'travellerKeys' => [$searchId => [$productId => $ids]],
        ]);
        $amendmentId = $raise['amendmentItems'][0]['amendmentId'] ?? null;
        if (! $amendmentId) {
            return false;
        }
        $confirm = $this->client->post('insurance', '/insurance/v2/amendment/confirm', ['bookingId' => $bookingId, 'amendmentId' => $amendmentId, 'type' => 'CANCELLATION']);
        $item = $confirm['amendmentItems'][0] ?? [];
        $this->remember("ins:amendment:{$bookingId}", ['status' => $item['status'] ?? null, 'refund_amount' => $item['amount'] ?? $raise['insuranceCancellationResponse']['totalAmountToRefund'] ?? null], 86400 * 400);

        return in_array(strtoupper((string) ($item['status'] ?? '')), ['SUCCESS', 'REQUESTED', 'PENDING'], true);
    }

    public function refundStatus(array $ref): string
    {
        $bookingId = $this->bookingIdFor($ref);
        $a = $bookingId ? $this->recall("ins:amendment:{$bookingId}") : null;

        return match (strtoupper((string) ($a['status'] ?? ''))) {
            'SUCCESS' => 'processed',
            '' => 'none',
            default => 'pending',
        };
    }

    // ---- helpers ----------------------------------------------------------

    protected function net(array $plan): float
    {
        $total = (float) ($plan['fareDetails']['totalFare'] ?? 0);
        $commission = (float) ($plan['fareDetails']['agentCommission'] ?? 0);

        return max(0, $total - $commission);
    }

    /** @return array{key: string, type: string}|null */
    protected function destination(string $name): ?array
    {
        $upper = strtoupper(trim($name));
        if (isset(self::REGIONS[$upper])) {
            return ['key' => self::REGIONS[$upper], 'type' => 'REGION'];
        }
        if (strlen($upper) === 2 && isset(config('countries')[$upper])) {
            return ['key' => $upper, 'type' => 'COUNTRY'];
        }
        foreach ((array) config('countries') as $code => $country) {
            if (strtoupper((string) $country) === $upper) {
                return ['key' => (string) $code, 'type' => 'COUNTRY'];
            }
        }
        $aliases = ['USA' => 'US', 'UNITED STATES OF AMERICA' => 'US', 'UK' => 'GB', 'UAE' => 'AE', 'DUBAI' => 'AE', 'BALI' => 'ID'];

        return isset($aliases[$upper]) ? ['key' => $aliases[$upper], 'type' => 'COUNTRY'] : null;
    }

    protected function bookingIdFor(array $ref): ?string
    {
        if (($ref[0] ?? null) !== 'p') {
            return $ref[0] ?? null; // a TripJack booking id
        }
        $id = Cache::get($this->cacheKey('ins:booking:'.($ref[1] ?? '')));

        return $id ? (string) $id : null;
    }

    protected function payUserId(): ?string
    {
        try {
            return (string) ((new TripJackFlights($this->client))->balance()['user_id'] ?? '') ?: null;
        } catch (SupplierException) {
            return null;
        }
    }

    protected function details(string $bookingId): array
    {
        return TripJackClient::expectOk($this->client->get('insurance', '/insurance/v2/booking/'.rawurlencode($bookingId)), 'insurance booking details');
    }
}
