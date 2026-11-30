<?php

namespace Tests\Support;

class FakeSupplierB extends FakeRoutingSupplier
{
    public function code(): string
    {
        return 'FAKEB';
    }
}
