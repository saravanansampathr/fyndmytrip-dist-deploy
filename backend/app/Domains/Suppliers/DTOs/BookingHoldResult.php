<?php

namespace App\Domains\Suppliers\DTOs;

final class BookingHoldResult
{
    public function __construct(
        public readonly string $supplierBookingRef,
        public readonly \DateTimeImmutable $holdExpiresAt,
        public readonly string $netAmount,
        /**
         * Set by SupplierOrchestrator when the hold was made with another
         * supplier than the one asked for (fallback): the supplier and
         * offer that actually hold the booking. Null = as asked.
         */
        public readonly ?string $supplierCode = null,
        public readonly ?string $externalId = null,
    ) {}
}
