<?php

namespace App\Domains\Suppliers\Contracts;

/**
 * A supplier whose API takes amendments (TripJack Flights v2.0.4:
 * amendment-charges, submit-amendment, amendment-details).
 *
 * $scope says what the change covers. Empty = the whole booking; else
 *   ['trips' => [['src' => 'MAA', 'dest' => 'DXB', 'departureDate' => '2027-01-20',
 *                 'travellers' => [['fn' => 'ASHA', 'ln' => 'RAO'], ...]], ...]]
 * (a trip without travellers = everyone on that trip).
 */
interface SupportsAmendments
{
    /** Whether this booking reference can take this amendment type through the API. */
    public function supportsAmendment(string $supplierBookingRef, string $type): bool;

    /**
     * What the supplier would charge and refund, without doing it.
     *
     * @return array{charges: ?string, refund: ?string, travellers: array, raw: array}
     */
    public function amendmentCharges(string $supplierBookingRef, array $credentials, string $type, array $scope): array;

    /**
     * Asks the supplier to do it. Returns the supplier's amendment id.
     *
     * @return array{amendment_id: string, raw: array}
     */
    public function submitAmendment(string $supplierBookingRef, array $credentials, string $type, array $scope, string $remarks): array;

    /**
     * Where the supplier is with it: requested | pending | success | rejected.
     *
     * @return array{status: string, charges: ?string, refund: ?string, travellers: array, raw: array}
     */
    public function amendmentDetails(string $supplierBookingRef, array $credentials, string $amendmentId): array;
}
