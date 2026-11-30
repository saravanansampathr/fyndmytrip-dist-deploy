<?php

namespace Tests\Support;

class FakeSupplierC extends FakeRoutingSupplier
{
    public function code(): string
    {
        return 'FAKEC';
    }
}
