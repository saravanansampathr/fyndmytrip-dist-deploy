<?php

namespace App\Support;

use App\Domains\Booking\Models\Booking;
use Illuminate\Http\Request;

/**
 * The fare block of a ticket, voucher or policy PDF, the same for every
 * service (flight, hotel, bus, cab, insurance, cruise, activity).
 *
 * - ?fare=0 leaves the fare out. Only the business side of a B2B booking
 *   may ask for that (CustomerFare::canHideFare); everyone else always gets
 *   the fare.
 * - With the fare, the lines are the traveller's: for a B2B booking every
 *   markup (the partner's, and FyndMyTrip's convenience fee with its GST,
 *   his choice on Dec 27 2026) is folded into the fare line and the
 *   partner's discount shows on the Discount line
 *   (CustomerFare::travellerRows). The GST breakup for input tax credit is
 *   on the partner invoice (invoice.pdf?copy=partner).
 */
class TicketFare
{
    /** @return array{includeFare: bool, priceRows: array, total: float, suffix: string} */
    public static function for(Request $request, Booking $booking, string $fareLabel): array
    {
        $includeFare = $request->boolean('fare', true) || ! CustomerFare::canHideFare($request->user(), $booking);

        return [
            'includeFare' => $includeFare,
            'priceRows' => $includeFare ? CustomerFare::travellerRows($booking, $fareLabel, true) : [],
            'total' => $includeFare ? CustomerFare::travellerTotal($booking) : 0.0,
            'suffix' => $includeFare ? '' : '-no-fare',
        ];
    }
}
