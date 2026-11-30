<?php

namespace App\Domains\Suppliers\DTOs;

/**
 * A price check after supplier routing: the supplier and offer that will
 * be booked (the one the customer picked, or the next supplier for the
 * same product when the first could not sell it any more), and its fare.
 */
final class RoutedFare
{
    public function __construct(
        public readonly string $supplierCode,
        public readonly string $externalId,
        public readonly FareRuleResult $fare,
        public readonly ?string $fellBackFrom = null,
        public readonly ?string $reason = null,
    ) {}

    public function switched(): bool
    {
        return $this->fellBackFrom !== null;
    }
}
