<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\Adapters\TripJack\TripJackBuses;
use App\Domains\Suppliers\Adapters\TripJack\TripJackCabs;
use App\Domains\Suppliers\Adapters\TripJack\TripJackClient;
use App\Domains\Suppliers\Adapters\TripJack\TripJackFlights;
use App\Domains\Suppliers\Adapters\TripJack\TripJackHotels;
use App\Domains\Suppliers\Adapters\TripJack\TripJackInsurance;
use App\Domains\Suppliers\Adapters\TripJack\TripJackRef;
use App\Domains\Suppliers\Adapters\TripJack\TripJackService;
use App\Domains\Suppliers\Contracts\SupplierAdapterInterface;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SupplierBalance;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * TripJack: one supplier code (TRIPJACK) for five TripJack APIs, built from
 * TripJack's published API reference (https://tripjack.com/page/api-doc,
 * read Dec 26): Flights v2, Hotels v3, TripSafe insurance v2, Bus v1 and
 * Cabs v2. FyndMyTrip registers one adapter per supplier code, so this
 * class only routes each call to the service class for that product.
 *
 * Every id FyndMyTrip stores starts with the product ("fl~", "ht~", "in~",
 * "bu~", "cb~", see TripJack\TripJackRef), so later calls (confirm, cancel,
 * refund status) reach the same product without a lookup. Refs without a
 * prefix are flights, as written by the earlier flight-only adapter.
 *
 * Money: holdBooking() never pays TripJack. confirmBooking(), which
 * FyndMyTrip calls only after the customer has paid, is the one call that
 * pays from the agency's TripJack wallet, and it checks TripJack first so
 * a retry never pays twice.
 *
 * Switching on: docs/suppliers/tripjack.md.
 */
class TripJackSupplierAdapter implements SupplierAdapterInterface, \App\Domains\Suppliers\Contracts\SupportsAmendments
{
    private const BY_MODULE = [
        'flight' => TripJackFlights::class,
        'hotel' => TripJackHotels::class,
        'insurance' => TripJackInsurance::class,
        'bus' => TripJackBuses::class,
        'cab' => TripJackCabs::class,
    ];

    public function code(): string
    {
        return TripJackClient::CODE;
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        if (! isset(self::BY_MODULE[$request->module])) {
            return [];
        }

        return $this->service($request->module, $credentials)->search($request);
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        [$service, $parts] = TripJackRef::parse($externalId);

        return $this->service($service, $credentials)->priceCheck($parts);
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        [$service, $parts] = TripJackRef::parse($externalId);

        return $this->service($service, $credentials)->hold($parts, $passengers);
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        [$service, $parts] = TripJackRef::parse($supplierBookingRef);

        return $this->service($service, $credentials)->confirm($parts);
    }

    /**
     * TripJack's own answer, plus the plain fields FyndMyTrip reads:
     * "status" ("ticketed" once TripJack has issued it, else TripJack's
     * status in lower case) and "ticket_numbers", so auto-ticketing sees a
     * booking that is already issued and does not confirm it again.
     */
    public function retrieveBooking(string $supplierBookingRef, array $credentials): array
    {
        [$service, $parts] = TripJackRef::parse($supplierBookingRef);
        $out = $this->service($service, $credentials)->retrieve($parts);
        $fmt = (array) ($out['fmt'] ?? []);
        $status = strtoupper((string) ($fmt['status'] ?? ''));
        $issued = in_array($status, ['SUCCESS', 'CONFIRMED', 'PAYMENT_SUCCESS'], true);
        $out['supplier_response_status'] = $out['status'] ?? null;
        $out['status'] = $issued ? 'ticketed' : strtolower($status);
        // Ticket numbers when TripJack gives them, else the PNR / booking number.
        $out['ticket_numbers'] = array_values(array_filter((array) ($fmt['ticket_numbers'] ?? []))) ?: array_values(array_filter((array) ($fmt['pnrs'] ?? [])));

        return $out;
    }

    public function cancelBooking(string $supplierBookingRef, array $credentials): bool
    {
        [$service, $parts] = TripJackRef::parse($supplierBookingRef);

        return $this->service($service, $credentials)->cancel($parts);
    }

    public function getRefundStatus(string $supplierBookingRef, array $credentials): string
    {
        [$service, $parts] = TripJackRef::parse($supplierBookingRef);

        return $this->service($service, $credentials)->refundStatus($parts);
    }

    // ---- amendments (flights only; see TripJack\TripJackFlightAmendments) ----

    public function supportsAmendment(string $supplierBookingRef, string $type): bool
    {
        [$service] = TripJackRef::parse($supplierBookingRef);

        return $service === 'flight' && in_array(strtoupper($type), \App\Domains\Suppliers\Adapters\TripJack\TripJackFlightAmendments::TYPES, true);
    }

    public function amendmentCharges(string $supplierBookingRef, array $credentials, string $type, array $scope): array
    {
        return $this->amendments($supplierBookingRef, $credentials)->charges($this->flightBookingId($supplierBookingRef), $type, $scope);
    }

    public function submitAmendment(string $supplierBookingRef, array $credentials, string $type, array $scope, string $remarks): array
    {
        return $this->amendments($supplierBookingRef, $credentials)->submit($this->flightBookingId($supplierBookingRef), $type, $scope, $remarks);
    }

    public function amendmentDetails(string $supplierBookingRef, array $credentials, string $amendmentId): array
    {
        return $this->amendments($supplierBookingRef, $credentials)->details($amendmentId);
    }

    protected function amendments(string $supplierBookingRef, array $credentials): \App\Domains\Suppliers\Adapters\TripJack\TripJackFlightAmendments
    {
        if (! $this->supportsAmendment($supplierBookingRef, 'CANCELLATION')) {
            throw new SupplierException(TripJackClient::CODE, 'TripJack takes amendments through the API for flights only.');
        }

        return new \App\Domains\Suppliers\Adapters\TripJack\TripJackFlightAmendments(new TripJackClient($credentials));
    }

    protected function flightBookingId(string $supplierBookingRef): string
    {
        [, $parts] = TripJackRef::parse($supplierBookingRef);

        return (string) $parts[0];
    }

    /**
     * The agency's TripJack wallet. Flights, hotels, insurance and cabs pay
     * from the same TripJack account, read through the flights user API;
     * when only a bus key is saved, the bus wallet answers instead.
     */
    public function getSupplierAccountBalance(array $credentials): SupplierBalance
    {
        $client = new TripJackClient($credentials);
        try {
            $balance = (new TripJackFlights($client))->balance();
        } catch (SupplierException $e) {
            if (empty($credentials['bus_api_key'])) {
                throw $e;
            }
            $balance = (new TripJackBuses($client))->balance();
        }

        return new SupplierBalance(TripJackClient::money($balance['total'] ?? 0), 'INR');
    }

    protected function service(string $module, array $credentials): TripJackService
    {
        $class = self::BY_MODULE[$module] ?? null;
        if (! $class) {
            throw new SupplierException(TripJackClient::CODE, "TripJack does not handle {$module} bookings.");
        }

        return new $class(new TripJackClient($credentials));
    }
}
