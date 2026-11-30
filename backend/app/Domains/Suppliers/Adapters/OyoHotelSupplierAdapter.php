<?php

namespace App\Domains\Suppliers\Adapters;

/** OYO — waiting for API documentation, see PendingSupplierAdapter. */
class OyoHotelSupplierAdapter extends PendingSupplierAdapter
{
    public function code(): string
    {
        return 'OYO';
    }

    protected function supplierName(): string
    {
        return 'OYO';
    }
}
