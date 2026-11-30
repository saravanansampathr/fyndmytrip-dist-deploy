<?php

namespace Tests\Support;

use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\Exceptions\SupplierException;

/** A supplier whose ticketing fails a set number of times (auto-ticketing tests). */
class FlakyFlightSupplier extends MockFlightSupplierAdapter
{
    public static int $failures = 0;

    public static string $retrieveStatus = 'pending';

    public static int $confirmCalls = 0;

    public static function reset(int $failures = 0, string $retrieveStatus = 'pending'): void
    {
        self::$failures = $failures;
        self::$retrieveStatus = $retrieveStatus;
        self::$confirmCalls = 0;
    }

    public function code(): string
    {
        return 'FLAKY';
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        self::$confirmCalls++;
        if (self::$failures > 0) {
            self::$failures--;
            throw new SupplierException('FLAKY', 'Airline system timeout');
        }

        return new BookingConfirmResult($supplierBookingRef, true, ['TKT-'.$supplierBookingRef]);
    }

    public function retrieveBooking(string $supplierBookingRef, array $credentials): array
    {
        return ['supplier_booking_ref' => $supplierBookingRef, 'status' => self::$retrieveStatus,
            'ticket_numbers' => self::$retrieveStatus === 'ticketed' ? ['OLD-'.$supplierBookingRef] : []];
    }
}
