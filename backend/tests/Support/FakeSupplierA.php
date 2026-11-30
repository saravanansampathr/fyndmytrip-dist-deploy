<?php

namespace Tests\Support;

class FakeSupplierA extends FakeRoutingSupplier
{
    public function code(): string
    {
        return 'FAKEA';
    }
}
