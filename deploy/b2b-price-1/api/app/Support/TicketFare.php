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
 * - With the fare, the lines are the traveller's: for a B2B booking the
 *   partner's markup is folded into the fare line and their discount shows
 *   on the Discount line (CustomerFare::travellerRows).
 */
class TicketFare
{
    /** @return array{includeFare: bool, priceRows: array, total: float, suffix: string} */
    public static function for(Request $request, Booking $booking, string $fareLabel): array
    {
        $includeFare = $request->boolean('fare', true) || ! CustomerFare::canHideFare($request->user(), $booking);

        return [
            'includeFare' => $includeFare,
            'priceRows' => $includeFare ? CustomerFare::travellerRows($booking, $fareLabel) : [],
            'total' => $includeFare ? CustomerFare::travellerTotal($booking) : 0.0,
            'suffix' => $includeFare ? '' : '-no-fare',
        ];
    }
}
