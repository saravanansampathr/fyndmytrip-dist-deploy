<?php

namespace App\Domains\Suppliers\Adapters;

/** Riya Travel — waiting for API documentation, see PendingSupplierAdapter. */
class RiyaSupplierAdapter extends PendingSupplierAdapter
{
    public function code(): string
    {
        return 'RIYA';
    }

    protected function supplierName(): string
    {
        return 'Riya Travel';
    }
}
