<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\Services\OfferMatcher;

/**
 * Demo only: a second fictional flight supplier selling mostly the SAME
 * flights as MOCKAIR (same airline, flight number and time) at slightly
 * different prices, the way TBO and TripJack both sell the same IndiGo
 * flight. It lets the demo show supplier routing at work: each flight is
 * listed once, at whichever supplier is cheaper, and the admin sees both
 * prices. About one flight in seven is not sold here at all.
 */
class MockFlightSupplierBAdapter extends MockFlightSupplierAdapter
{
    public function code(): string
    {
        return 'MOCKAIR2';
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        return MockSupplierB::reprice($this->code(), parent::searchAvailability($request, $credentials),
            fn (SearchResultItem $i) => OfferMatcher::flightNumber($i->flightNumber).'|'.($i->segments[0]['departure_at'] ?? ''));
    }
}
