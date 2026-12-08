<?php

namespace App\Http\Controllers;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Suppliers\Exceptions\SupplierException;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class Controller
{
    /**
     * A supplier call failed: the caller gets a plain message that says
     * nothing about the supplier, its URL or its raw answer; the detail goes
     * to the log and the booking's staff timeline.
     */
    protected function supplierFailed(SupplierException $e, ?Booking $booking = null): \Illuminate\Http\JsonResponse
    {
        Log::warning("Supplier {$e->supplierCode} failed".($booking ? " for booking {$booking->id}" : '').': '.$e->getMessage());
        if ($booking) {
            try {
                BookingEvent::log($booking->id, BookingEvent::TYPE_SUPPLIER_ERROR, mb_substr($e->supplierCode.': '.$e->getMessage(), 0, 1000));
            } catch (Throwable) {
            }
        }

        return response()->json(['message' => $e->publicMessage()], $e->reason === SupplierException::PRICE_CHANGED ? 409 : 502);
    }
}
