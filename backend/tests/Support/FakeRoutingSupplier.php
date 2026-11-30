<?php

namespace Tests\Support;

use App\Domains\Suppliers\Contracts\SupplierAdapterInterface;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\DTOs\SupplierBalance;
use App\Domains\Suppliers\Exceptions\SupplierException;

/**
 * Programmable supplier for routing tests. Each test registers suppliers
 * (FAKEA, FAKEB, FAKEC) with the flights they sell and how they fail:
 *
 *   FakeRoutingSupplier::$flights['FAKEA'] = [['6E-201', '06:00', '4000.00'], ...];
 *   FakeRoutingSupplier::$fail['FAKEA'] = ['search' => false, 'price' => true, 'hold' => false];
 */
abstract class FakeRoutingSupplier implements SupplierAdapterInterface
{
    /** @var array<string, array<int, array{0: string, 1: string, 2: string}>> */
    public static array $flights = [];

    /** @var array<string, array<string, bool>> */
    public static array $fail = [];

    /** @var array<string, int> calls per supplier and method, e.g. "FAKEA.search" */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$flights = [];
        self::$fail = [];
        self::$calls = [];
    }

    abstract public function code(): string;

    protected function hit(string $what): void
    {
        $key = $this->code().'.'.$what;
        self::$calls[$key] = (self::$calls[$key] ?? 0) + 1;
        if (self::$fail[$this->code()][$what] ?? false) {
            throw new SupplierException($this->code(), $this->code().' '.$what.' failed (test).');
        }
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        $this->hit('search');
        $out = [];
        foreach (self::$flights[$this->code()] ?? [] as [$number, $time, $net]) {
            $dep = $request->departureDate.'T'.$time.':00';
            $out[] = new SearchResultItem(
                supplierCode: $this->code(),
                externalId: $this->code().'~'.$number.'~'.$time,
                netAmount: $net,
                currency: 'INR',
                carrierOrProvider: 'Airline '.substr($number, 0, 2),
                fareBasis: 'SAVER',
                segments: [[
                    'sequence' => 1, 'origin' => $request->origin, 'destination' => $request->destination,
                    'departure_at' => $dep, 'arrival_at' => $request->departureDate.'T23:00:00',
                    'carrier_or_provider' => 'Airline '.substr($number, 0, 2), 'fare_basis' => 'SAVER', 'flight_number' => $number,
                ]],
                flightNumber: $number,
                stops: 0,
                baggageAllowanceKg: 15,
                isRefundable: false,
                cabinClass: 'economy',
            );
        }

        return $out;
    }

    protected function netOf(string $externalId): string
    {
        [, $number, $time] = explode('~', $externalId);
        foreach (self::$flights[$this->code()] ?? [] as [$n, $t, $net]) {
            if ($n === $number && $t === $time) {
                return $net;
            }
        }
        throw new SupplierException($this->code(), 'Unknown offer');
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        $this->hit('price');

        return new FareRuleResult(isStillAvailable: ! (self::$fail[$this->code()]['soldout'] ?? false), confirmedNetAmount: $this->netOf($externalId), isRefundable: false);
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        $this->hit('hold');

        return new BookingHoldResult($this->code().'-REF-'.substr(md5($externalId), 0, 6), new \DateTimeImmutable('+30 minutes'), $this->netOf($externalId));
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        $this->hit('confirm');

        return new BookingConfirmResult($supplierBookingRef, true, ['TKT-'.$supplierBookingRef]);
    }

    public function retrieveBooking(string $supplierBookingRef, array $credentials): array
    {
        return ['supplier_booking_ref' => $supplierBookingRef, 'status' => 'ticketed'];
    }

    public function cancelBooking(string $supplierBookingRef, array $credentials): bool
    {
        return true;
    }

    public function getRefundStatus(string $supplierBookingRef, array $credentials): string
    {
        return 'processed';
    }

    public function getSupplierAccountBalance(array $credentials): SupplierBalance
    {
        return new SupplierBalance(amount: '100000.00', currency: 'INR');
    }
}
