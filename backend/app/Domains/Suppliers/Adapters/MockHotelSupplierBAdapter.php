<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;

/**
 * Demo only: a second fictional hotel supplier selling mostly the same
 * hotels and rooms as MOCKHOTEL at slightly different prices (as OYO and
 * FabHotels may both sell the same property). See MockFlightSupplierBAdapter.
 */
class MockHotelSupplierBAdapter extends MockHotelSupplierAdapter
{
    public function code(): string
    {
        return 'MOCKHOTEL2';
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        return MockSupplierB::reprice($this->code(), parent::searchAvailability($request, $credentials),
            fn (SearchResultItem $i) => $i->carrierOrProvider.'|'.$i->fareBasis.'|'.($i->segments[0]['departure_at'] ?? ''));
    }
}
