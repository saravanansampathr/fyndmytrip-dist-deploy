<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\Contracts\SupplierAdapterInterface;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SupplierBalance;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * A supplier we have a contract with but whose API documentation we have
 * not received yet. It is a full member of the supplier catalog: the admin
 * can save its credentials (Supplier connections) and switch it on per
 * service with a priority (Supplier routing), so the day its real adapter
 * is written nothing else has to change.
 *
 * Until then config('suppliers.integrated_modules') lists no service for
 * it, so the orchestrator never calls it; if something does, every method
 * says plainly that the integration is not built rather than inventing
 * request or response shapes. Same approach as AkbarTravelsFlightSupplierAdapter.
 */
abstract class PendingSupplierAdapter implements SupplierAdapterInterface
{
    abstract public function code(): string;

    abstract protected function supplierName(): string;

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        throw $this->notBuilt();
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        throw $this->notBuilt();
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        throw $this->notBuilt();
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        throw $this->notBuilt();
    }

    public function retrieveBooking(string $supplierBookingRef, array $credentials): array
    {
        throw $this->notBuilt();
    }

    public function cancelBooking(string $supplierBookingRef, array $credentials): bool
    {
        throw $this->notBuilt();
    }

    public function getRefundStatus(string $supplierBookingRef, array $credentials): string
    {
        throw $this->notBuilt();
    }

    public function getSupplierAccountBalance(array $credentials): SupplierBalance
    {
        throw $this->notBuilt();
    }

    protected function notBuilt(): SupplierException
    {
        return new SupplierException($this->code(), $this->supplierName().' is set up as a supplier, but its API integration is not built yet: '
            .'it needs '.$this->supplierName().'\'s API documentation (or sandbox access). Until then it is never asked for prices.');
    }
}
