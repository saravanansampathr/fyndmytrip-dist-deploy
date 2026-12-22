<?php

namespace App\Domains\Suppliers\Adapters;

use App\Domains\Suppliers\Contracts\ListsCruiseCatalogue;
use App\Domains\Suppliers\Contracts\SupplierAdapterInterface;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SearchResultItem;
use App\Domains\Suppliers\DTOs\SupplierBalance;
use App\Domains\Suppliers\Exceptions\SupplierException;
use Illuminate\Support\Str;

/**
 * A deterministic fake cruise supplier — Phase 3's fifth and final
 * real-booking-flow vertical, after Bus, Hotel, Cab and Insurance. Same
 * pattern as MockBusSupplierAdapter/MockCabSupplierAdapter: every other
 * layer (orchestrator, booking flow, wallet debit) talks to this through
 * the exact same SupplierAdapterInterface a real cruise-line API would
 * implement, so wiring one in later needs no changes outside
 * app/Domains/Suppliers/Adapters.
 *
 * Every cruise line name, ship name, cabin type, price etc. below is
 * entirely fictional and derived deterministically from the ports + sail
 * date + cruise line, so the same search always returns the same sailings
 * and fares — useful for demos and tests without a database of fake
 * inventory.
 *
 * A cruise sailing on this platform is a single point-to-point voyage — no
 * multi-port itinerary breakdown or round-trip concept in this first cut
 * (a return leg is just a separate search the other way, same reasoning
 * Bus already established). SearchRequest's generic origin/destination/
 * departureDate/passengerCount travel here in their literal transit sense
 * (origin = departure port, destination = arrival port, departureDate =
 * sail date, passengerCount = travellers), same as Bus/Cab.
 */
class MockCruiseSupplierAdapter implements ListsCruiseCatalogue, SupplierAdapterInterface
{
    /**
     * Fictional cruise lines. Each entry: [cruise line, 2-letter code, ship
     * name, base per-night fare multiplier].
     */
    private const CRUISE_LINES = [
        ['Sundram Seas Cruises', 'SS', 'Sundram Horizon', 0.90],
        ['Highway Ocean Line', 'HO', 'Highway Mariner', 0.65],
        ['Coastal Voyager Cruises', 'CV', 'Coastal Serenity', 1.20],
        ['Volante Cruise Co.', 'VC', 'Volante Odyssey', 1.45],
        ['MockCruise International', 'MC', 'MockCruise Majesty', 1.00],
        ['Speedline Cruise Lines', 'SL', 'Speedline Wanderer', 0.75],
    ];

    /**
     * Cabin types available on every sailing, each with its own multiplier
     * over the cruise line's base per-night fare — not every cruise line
     * offers every cabin type, same "not every X offers every Y" skip logic
     * MockHotelSupplierAdapter uses for room types.
     */
    private const CABIN_TYPES = [
        ['Interior', 1.00],
        ['Ocean View', 1.40],
        ['Balcony', 1.90],
        ['Suite', 2.75],
    ];

    public function code(): string
    {
        return 'MOCKCRUISE';
    }

    public function cruiseLines(array $credentials): array
    {
        return array_column(self::CRUISE_LINES, 0);
    }

    public function cruisePorts(array $credentials): array
    {
        return config('cruise.ports', []);
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        // Search card (Dec 22): destination city + sail month instead of a
        // port pair and one date. See searchMonth().
        if (! empty($request->extra['sail_month'])) {
            return $this->searchMonth($request, (string) $request->extra['sail_month']);
        }

        $results = [];
        $departurePort = $request->origin;
        $arrivalPort = $request->destination ?? $request->origin;
        $sailDate = $request->departureDate;
        $routeSeed = $departurePort.'|'.$arrivalPort.'|'.$sailDate;

        // A sailing on this platform runs roughly 3-14 nights, derived from
        // the route itself so the same ports always feel the same length
        // across repeat searches.
        $nights = 3 + $this->seededInt($routeSeed.'|nights', 0, 11);

        foreach (self::CRUISE_LINES as [$lineName, $code, $shipName, $baseMultiplier]) {
            $lineSeed = $routeSeed.'|'.$code;

            // Not every cruise line sails every route.
            if ($this->seededInt($lineSeed.'|offers', 0, 99) < 12) {
                continue;
            }

            $baseNightlyRate = 3500 + $this->seededInt($lineSeed.'|rate', 0, 8500);

            foreach (self::CABIN_TYPES as [$cabinType, $cabinMultiplier]) {
                $cabinSeed = $lineSeed.'|'.$cabinType;

                // Not every cruise line offers every cabin type.
                if ($this->seededInt($cabinSeed.'|offer', 0, 99) < 15) {
                    continue;
                }

                $netAmount = number_format($baseNightlyRate * $baseMultiplier * $cabinMultiplier * $nights, 2, '.', '');
                $cabinsAvailable = $this->seededInt($cabinSeed.'|cabins', 1, 20);
                $isRefundable = $this->seededInt($cabinSeed.'|refund', 0, 1) === 1;

                $departureAt = $sailDate.'T16:00:00';
                $arrivalAt = date('Y-m-d\TH:i:s', strtotime($departureAt) + $nights * 86400);
                $externalId = strtoupper(Str::random(10));

                $segments = [[
                    'sequence' => 1,
                    'origin' => $departurePort,
                    'destination' => $arrivalPort,
                    'departure_at' => $departureAt,
                    'arrival_at' => $arrivalAt,
                    'carrier_or_provider' => $lineName,
                    'fare_basis' => $cabinType,
                    'ship_name' => $shipName,
                    'nights' => $nights,
                ]];

                $results[] = new SearchResultItem(
                    supplierCode: $this->code(),
                    externalId: $externalId,
                    netAmount: $netAmount,
                    currency: 'INR',
                    carrierOrProvider: $lineName,
                    fareBasis: $cabinType,
                    segments: $segments,
                    raw: ['mock' => true, 'external_id' => $externalId],
                    isRefundable: $isRefundable,
                    seatsAvailable: $cabinsAvailable,
                    nights: $nights,
                    shipName: $shipName,
                );
            }
        }

        // Guarantee at least a couple of options even on an unlucky seed.
        if (count($results) < 2) {
            return $this->guaranteedFallback($request, $departurePort, $arrivalPort, $sailDate, $nights);
        }

        return $results;
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        $seed = crc32($externalId);
        $netAmount = number_format(10000 + ($seed % 90000), 2, '.', '');

        return new FareRuleResult(
            isStillAvailable: true,
            confirmedNetAmount: $netAmount,
            isRefundable: $seed % 3 !== 0,
            rules: ['cancellation_fee' => 'Free cancellation up to 15 days before departure on refundable fares, thereafter a per-night charge applies.'],
        );
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        if ($passengers === []) {
            throw new SupplierException($this->code(), 'At least one traveller is required to hold a booking.');
        }

        $seed = crc32($externalId);
        $netAmount = number_format(10000 + ($seed % 90000), 2, '.', '');

        return new BookingHoldResult(
            supplierBookingRef: 'MOCKCRUISE-'.strtoupper(Str::random(8)),
            holdExpiresAt: new \DateTimeImmutable('+30 minutes'),
            netAmount: $netAmount,
        );
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        if (! str_starts_with($supplierBookingRef, 'MOCKCRUISE-')) {
            throw new SupplierException($this->code(), "Unknown supplier booking reference: {$supplierBookingRef}");
        }

        return new BookingConfirmResult(
            supplierBookingRef: $supplierBookingRef,
            isTicketed: true,
            ticketNumbers: ['VOY-'.strtoupper(Str::random(10))],
        );
    }

    public function retrieveBooking(string $supplierBookingRef, array $credentials): array
    {
        return [
            'supplier_booking_ref' => $supplierBookingRef,
            'status' => 'confirmed',
        ];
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
        return new SupplierBalance(amount: '800000.00', currency: 'INR');
    }

    /**
     * Every sailing in a month that calls at the city searched
     * ($request->origin): each cruise line sails it one to three times in
     * the month, from the city itself or a nearby home port in the same region,
     * for 2-16 nights. Deterministic for the same city and month, like
     * searchAvailability(). Sailings already past (or today) are skipped.
     *
     * @return array<int, SearchResultItem>
     */
    private function searchMonth(SearchRequest $request, string $month): array
    {
        $city = $request->origin;
        $first = strtotime($month.'-01');
        if ($first === false) {
            return [];
        }
        $daysInMonth = (int) date('t', $first);
        $tomorrow = strtotime('tomorrow');
        $ports = config('cruise.ports', []);
        $region = null;
        foreach ($ports as [$name, , $portRegion]) {
            if (strcasecmp($name, $city) === 0) {
                $region = $portRegion;
            }
        }
        $neighbours = array_values(array_filter(
            array_map(fn ($p) => $p[0], array_filter($ports, fn ($p) => $region !== null && $p[2] === $region && strcasecmp($p[0], $city) !== 0)),
        ));

        $results = [];
        foreach (self::CRUISE_LINES as [$lineName, $code, $shipName, $baseMultiplier]) {
            $lineSeed = strtolower($city).'|'.$month.'|'.$code;
            $sailings = $this->seededInt($lineSeed.'|count', 1, 3);

            for ($n = 0; $n < $sailings; $n++) {
                $seed = $lineSeed.'|'.$n;
                $day = $this->seededInt($seed.'|day', 1, $daysInMonth);
                $sailTs = strtotime(sprintf('%s-%02d', $month, $day));
                if ($sailTs < $tomorrow) {
                    continue;
                }
                $sailDate = date('Y-m-d', $sailTs);
                $nights = $this->seededInt($seed.'|nights', 2, 16);

                // From the city itself, or from a nearby port calling at the city.
                $fromNeighbour = $neighbours !== [] && $this->seededInt($seed.'|home', 0, 1) === 1;
                $home = $fromNeighbour ? $neighbours[$this->seededInt($seed.'|hp', 0, count($neighbours) - 1)] : $city;
                $calls = [$home];
                if ($home !== $city) {
                    $calls[] = $city;
                } elseif ($neighbours !== []) {
                    $calls[] = $neighbours[$this->seededInt($seed.'|call', 0, count($neighbours) - 1)];
                }
                $roundTrip = $this->seededInt($seed.'|rt', 0, 1) === 1;
                $arrival = $roundTrip ? $home : end($calls);
                if ($roundTrip && end($calls) !== $home) {
                    $calls[] = $home;
                }

                $baseNightlyRate = 3500 + $this->seededInt($seed.'|rate', 0, 8500);
                foreach (self::CABIN_TYPES as [$cabinType, $cabinMultiplier]) {
                    if ($this->seededInt($seed.'|'.$cabinType.'|offer', 0, 99) < 15) {
                        continue;
                    }
                    $results[] = $this->sailing(
                        $lineName, $shipName, $cabinType,
                        number_format($baseNightlyRate * $baseMultiplier * $cabinMultiplier * $nights, 2, '.', ''),
                        $home, $arrival, $sailDate, $nights, $calls,
                        $this->seededInt($seed.'|'.$cabinType.'|refund', 0, 1) === 1,
                        $this->seededInt($seed.'|'.$cabinType.'|cabins', 1, 20),
                    );
                }
            }
        }

        // A month with no sailing left gets none; a month with sailing days
        // left always gets at least one, so the card never feels empty.
        $lastDay = strtotime(sprintf('%s-%02d', $month, $daysInMonth));
        if ($results === [] && $lastDay >= $tomorrow) {
            $sailTs = max($tomorrow, strtotime($month.'-15'));
            $sailTs = min($sailTs, $lastDay);
            [$lineName, , $shipName] = self::CRUISE_LINES[0];
            $results[] = $this->sailing($lineName, $shipName, 'Interior', '24500.00', $city, $city, date('Y-m-d', $sailTs), 5, [$city], true, 12);
        }

        return $results;
    }

    /** @param list<string> $calls ports in order, home port first */
    private function sailing(string $lineName, string $shipName, string $cabinType, string $netAmount, string $from, string $to, string $sailDate, int $nights, array $calls, bool $refundable, int $cabins): SearchResultItem
    {
        $departureAt = $sailDate.'T16:00:00';
        $externalId = strtoupper(Str::random(10));

        return new SearchResultItem(
            supplierCode: $this->code(),
            externalId: $externalId,
            netAmount: $netAmount,
            currency: 'INR',
            carrierOrProvider: $lineName,
            fareBasis: $cabinType,
            segments: [[
                'sequence' => 1,
                'origin' => $from,
                'destination' => $to,
                'departure_at' => $departureAt,
                'arrival_at' => date('Y-m-d\TH:i:s', strtotime($departureAt) + $nights * 86400),
                'carrier_or_provider' => $lineName,
                'fare_basis' => $cabinType,
                'ship_name' => $shipName,
                'nights' => $nights,
                'ports' => array_values($calls),
            ]],
            raw: ['mock' => true, 'external_id' => $externalId],
            isRefundable: $refundable,
            seatsAvailable: $cabins,
            nights: $nights,
            shipName: $shipName,
        );
    }

    /**
     * Deterministic pseudo-random integer in [$min, $max] derived from an
     * arbitrary string key — same technique as MockBusSupplierAdapter.
     */
    private function seededInt(string $key, int $min, int $max): int
    {
        $range = $max - $min + 1;

        if ($range <= 0) {
            return $min;
        }

        return $min + (crc32($key) % $range);
    }

    /**
     * @return array<int, SearchResultItem>
     */
    private function guaranteedFallback(SearchRequest $request, string $departurePort, string $arrivalPort, string $sailDate, int $nights): array
    {
        $results = [];

        foreach ([0, 1] as $index) {
            [$lineName, , $shipName] = self::CRUISE_LINES[$index];
            [$cabinType] = self::CABIN_TYPES[$index];
            $departureAt = $sailDate.'T16:00:00';
            $arrivalAt = date('Y-m-d\TH:i:s', strtotime($departureAt) + $nights * 86400);
            $externalId = strtoupper(Str::random(10));

            $results[] = new SearchResultItem(
                supplierCode: $this->code(),
                externalId: $externalId,
                netAmount: number_format((28000 + $index * 12000) * $nights / 7, 2, '.', ''),
                currency: 'INR',
                carrierOrProvider: $lineName,
                fareBasis: $cabinType,
                segments: [[
                    'sequence' => 1,
                    'origin' => $departurePort,
                    'destination' => $arrivalPort,
                    'departure_at' => $departureAt,
                    'arrival_at' => $arrivalAt,
                    'carrier_or_provider' => $lineName,
                    'fare_basis' => $cabinType,
                    'ship_name' => $shipName,
                    'nights' => $nights,
                ]],
                raw: ['mock' => true, 'external_id' => $externalId],
                isRefundable: true,
                seatsAvailable: 10,
                nights: $nights,
                shipName: $shipName,
            );
        }

        return $results;
    }
}
