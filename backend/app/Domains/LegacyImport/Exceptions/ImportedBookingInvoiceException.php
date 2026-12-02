<?php

namespace App\Domains\LegacyImport\Exceptions;

use App\Domains\Booking\Models\Booking;

/** A booking brought over from the old portal never gets a new GST invoice number. */
class ImportedBookingInvoiceException extends \RuntimeException
{
    public function __construct(public Booking $booking)
    {
        parent::__construct("Booking {$booking->booking_code} was invoiced on the old portal; no new invoice number is issued for it.");
    }
}
