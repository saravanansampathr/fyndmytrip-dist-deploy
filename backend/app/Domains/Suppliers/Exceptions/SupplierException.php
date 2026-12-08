<?php

namespace App\Domains\Suppliers\Exceptions;

use RuntimeException;

/**
 * A supplier call failed. getMessage() is the technical detail (supplier
 * URL, raw error, references) for logs and staff screens only; travellers,
 * agents and API partners get publicMessage(), which names nothing about
 * the supplier or how we talk to it.
 */
class SupplierException extends RuntimeException
{
    public const PRICE_CHANGED = 'price_changed';

    public function __construct(public readonly string $supplierCode, string $message, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    public function publicMessage(): string
    {
        return $this->reason === self::PRICE_CHANGED
            ? 'The fare changed while we were booking it, so nothing was booked or charged. Please search again for the latest price.'
            : 'We could not complete this with the airline or supplier right now. Nothing was charged for this step. Please try again or search again.';
    }
}
