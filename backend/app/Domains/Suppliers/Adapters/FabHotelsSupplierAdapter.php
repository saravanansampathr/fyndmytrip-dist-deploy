<?php

namespace App\Domains\Suppliers\Adapters;

/** FabHotels — waiting for API documentation, see PendingSupplierAdapter. */
class FabHotelsSupplierAdapter extends PendingSupplierAdapter
{
    public function code(): string
    {
        return 'FAB';
    }

    protected function supplierName(): string
    {
        return 'FabHotels';
    }
}
