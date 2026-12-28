<?php

namespace App\Domains\Booking\Services;

use App\Domains\Booking\Models\Booking;
use App\Http\Controllers\Api\ActivityBookingController;
use App\Http\Controllers\Api\BusBookingController;
use App\Http\Controllers\Api\CabBookingController;
use App\Http\Controllers\Api\CruiseBookingController;
use App\Http\Controllers\Api\FlightBookingController;
use App\Http\Controllers\Api\HotelBookingController;
use App\Http\Controllers\Api\InsuranceBookingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The booking's ticket, voucher or policy as a PDF file, for attaching to the
 * "Booking confirmed" email (Dec 23 2026: customers had to open My Trips to get it).
 *
 * It renders exactly the document the customer downloads from My Trips, by asking
 * the module's own download action with no signed-in user, so it is always the
 * customer copy with the fare. Holidays and visas have no ticket and get none.
 */
class BookingTicketPdf
{
    /** module => [controller, action, file name word] */
    public const DOCUMENTS = [
        Booking::MODULE_FLIGHT => [FlightBookingController::class, 'ticketPdf', 'eticket'],
        Booking::MODULE_HOTEL => [HotelBookingController::class, 'voucherPdf', 'voucher'],
        Booking::MODULE_BUS => [BusBookingController::class, 'ticketPdf', 'ticket'],
        Booking::MODULE_CAB => [CabBookingController::class, 'voucherPdf', 'voucher'],
        Booking::MODULE_CRUISE => [CruiseBookingController::class, 'ticketPdf', 'ticket'],
        Booking::MODULE_ACTIVITY => [ActivityBookingController::class, 'voucherPdf', 'voucher'],
        Booking::MODULE_INSURANCE => [InsuranceBookingController::class, 'policyPdf', 'policy'],
    ];

    /**
     * @return array{name:string, mime:string, data:string}|null  null when the module has no
     *                                                           document or it could not be made
     */
    public function forBooking(Booking $booking): ?array
    {
        $doc = self::DOCUMENTS[$booking->module] ?? null;
        if (! $doc || $booking->isAwaitingPayment()) {
            return null;
        }

        [$controller, $action, $word] = $doc;
        try {
            $request = Request::create('/', 'GET', ['download' => 1]);
            $request->setUserResolver(fn () => null);
            // A fresh copy: the download action loads trimmed relations (the tenant without its
            // theme) that must not leak into the email being built from $booking.
            $response = app($controller)->{$action}($request, $booking->fresh() ?? $booking);
            $data = (string) $response->getContent();
            if (! str_starts_with($data, '%PDF')) {
                return null;
            }

            return [
                'name' => ($booking->booking_code ?? $booking->booking_reference ?? $booking->id).'-'.$word.'.pdf',
                'mime' => 'application/pdf',
                'data' => $data,
            ];
        } catch (Throwable $e) {
            // The email still goes out without the file; My Trips keeps the download.
            Log::warning("Ticket PDF for booking {$booking->id} failed: ".$e->getMessage());

            return null;
        }
    }
}
