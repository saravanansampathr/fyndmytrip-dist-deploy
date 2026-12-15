<?php

namespace App\Domains\Suppliers\Adapters;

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
 * A deterministic fake hotel supplier — Phase 3's second real-booking-flow
 * vertical, after Bus. Same pattern as MockBusSupplierAdapter/
 * MockFlightSupplierAdapter: every other layer (orchestrator, booking flow,
 * wallet debit) talks to this through the exact same
 * SupplierAdapterInterface a real hotel-supplier API (Akbar/TripJack/a GDS)
 * would implement, so wiring one in later needs no changes outside
 * app/Domains/Suppliers/Adapters.
 *
 * Every property name, room type, price etc. below is entirely fictional
 * and derived deterministically from the city + dates + property, so the
 * same search always returns the same properties and rates — useful for
 * demos and tests without a database of fake inventory.
 *
 * SearchRequest's generic origin/destination/departureDate/returnDate travel
 * here as: origin = city (a hotel search has no "destination" the way a
 * transit search does), departureDate = check-in date, returnDate =
 * check-out date, passengerCount = guests.
 */
class MockHotelSupplierAdapter implements SupplierAdapterInterface
{
    /**
     * Fictional hotel properties. Each entry: [name, 2-letter code, star
     * rating, base nightly-rate multiplier].
     */
    private const PROPERTIES = [
        ['Sundram Grand', 'SG', 5, 1.60],
        ['Highway Inn', 'HI', 2, 0.55],
        ['Coastal Retreat Resort', 'CR', 4, 1.25],
        ['Volante Business Suites', 'VB', 4, 1.10],
        ['Rajmahal Heritage Palace', 'MH', 5, 1.80],
        ['Speedline Budget Stay', 'SB', 3, 0.75],
    ];

    /**
     * Room types available at every property, each with its own meal-plan
     * and a multiplier over the property's base nightly rate. Not every
     * property offers every room type — see the "not every property runs
     * every room type" skip logic in searchAvailability(), same convention
     * as MockBusSupplierAdapter's "not every operator runs every route".
     */
    private const ROOM_TYPES = [
        ['Standard Room', 'Room Only', 1.00],
        ['Deluxe Room', 'Breakfast Included', 1.35],
        ['Executive Suite', 'Breakfast & Dinner', 1.90],
    ];


    /**
     * Demo property content (fictional), sent with every rate the way real
     * hotel APIs send theirs. Photos live in storage/app/public/hotel-media/
     * demo/<code>/ (filled by `php artisan hotels:demo-photos`); until then
     * the website draws artwork. See HotelContentService for the keys.
     */
    public const CONTENT = [
        'SG' => ['property_type' => 'Luxury hotel', 'couple_friendly' => true,
            'amenities' => ['wifi', 'ac', 'pool', 'parking', 'restaurant', 'bar', 'room_service', 'breakfast', 'cafe', 'spa', 'gym', 'front_desk', 'housekeeping', 'laundry', 'concierge', 'luggage', 'elevator', 'power_backup', 'doctor', 'airport_transfer', 'valet', 'business_centre', 'meeting_rooms', 'banquet', 'kids_club', 'kids_pool', 'cctv', 'fire_safety', 'security', 'wheelchair'],
            'highlights' => ['Infinity pool with a poolside bar', 'Three restaurants incl. all-day dining', 'Full-service spa', 'Airport transfers on request'],
            'description' => 'Sundram Grand is a five-star hotel in the heart of {city}, with an infinity pool, three restaurants, a full-service spa and large rooms with city or sea views. Ideal for families, couples and business travellers who want everything under one roof.',
            'slots' => ['exterior', 'lobby', 'pool', 'room-deluxe', 'room-suite', 'restaurant', 'spa', 'bathroom', 'gym']],
        'HI' => ['property_type' => 'Budget hotel', 'couple_friendly' => false,
            'amenities' => ['wifi', 'ac', 'parking', 'front_desk', 'housekeeping', 'luggage', 'power_backup', 'cctv', 'fire_safety'],
            'highlights' => ['Free parking', 'Easy highway access', 'Clean, simple rooms'],
            'description' => 'Highway Inn is a simple, clean budget hotel on the main road into {city}, with free parking, air-conditioned rooms and a 24-hour front desk. A good-value stop for road trips and short stays.',
            'slots' => ['exterior', 'lobby', 'room-standard', 'room-deluxe', 'restaurant', 'bathroom']],
        'CR' => ['property_type' => 'Resort', 'couple_friendly' => true,
            'amenities' => ['wifi', 'ac', 'pool', 'parking', 'restaurant', 'bar', 'room_service', 'breakfast', 'spa', 'yoga', 'front_desk', 'housekeeping', 'laundry', 'luggage', 'power_backup', 'doctor', 'airport_transfer', 'kids_pool', 'garden', 'beach_access', 'cctv', 'fire_safety', 'security'],
            'highlights' => ['Beach access', 'Lagoon pool with kids pool', 'Sunset yoga deck', 'Garden cottages'],
            'description' => 'Coastal Retreat Resort is a laid-back four-star resort near the coast at {city}, with a lagoon pool, landscaped gardens, a beach-shack restaurant and a sunset yoga deck. Rooms open onto the garden or the pool.',
            'slots' => ['exterior', 'pool', 'room-deluxe', 'room-suite', 'restaurant', 'garden', 'bathroom']],
        'VB' => ['property_type' => 'Business hotel', 'couple_friendly' => true,
            'amenities' => ['wifi', 'ac', 'pool', 'parking', 'restaurant', 'bar', 'room_service', 'breakfast', 'cafe', 'gym', 'front_desk', 'housekeeping', 'laundry', 'luggage', 'elevator', 'power_backup', 'doctor', 'airport_transfer', 'business_centre', 'meeting_rooms', 'ev_charging', 'cctv', 'fire_safety', 'security', 'wheelchair'],
            'highlights' => ['Business centre and meeting rooms', 'Rooftop pool', 'Fast Wi-Fi throughout', 'EV charging'],
            'description' => 'Volante Business Suites is a modern four-star business hotel in {city}, with meeting rooms, a business centre, a rooftop pool, a 24-hour coffee shop and quiet rooms with a proper work desk.',
            'slots' => ['exterior', 'lobby', 'room-deluxe', 'room-suite', 'pool', 'restaurant', 'gym', 'bathroom']],
        'MH' => ['property_type' => 'Heritage hotel', 'couple_friendly' => true,
            'amenities' => ['wifi', 'ac', 'pool', 'parking', 'restaurant', 'bar', 'room_service', 'breakfast', 'spa', 'gym', 'front_desk', 'housekeeping', 'laundry', 'concierge', 'luggage', 'elevator', 'power_backup', 'doctor', 'airport_transfer', 'valet', 'banquet', 'garden', 'cctv', 'fire_safety', 'security'],
            'highlights' => ['Restored heritage building', 'Courtyard dining', 'Spa and heated pool', 'Banquets and weddings'],
            'description' => 'Rajmahal Heritage Palace is a five-star heritage hotel in {city}, set around courtyards and gardens, with a heated pool, spa, fine-dining restaurant and grand suites. Popular for weddings and special occasions.',
            'slots' => ['exterior', 'lobby', 'room-suite', 'room-deluxe', 'pool', 'restaurant', 'garden', 'spa', 'bathroom']],
        'SB' => ['property_type' => 'Hotel', 'couple_friendly' => true,
            'amenities' => ['wifi', 'ac', 'parking', 'restaurant', 'room_service', 'breakfast', 'front_desk', 'housekeeping', 'laundry', 'luggage', 'elevator', 'power_backup', 'doctor', 'cctv', 'fire_safety'],
            'highlights' => ['Near the railway station', 'In-house restaurant', 'Value rooms with breakfast'],
            'description' => 'Speedline Budget Stay is a three-star hotel close to the station in {city}, with an in-house restaurant, room service and neat air-conditioned rooms. Great value for short city stays.',
            'slots' => ['exterior', 'room-standard', 'room-deluxe', 'restaurant', 'bathroom']],
    ];

    /** Neighbourhoods for well-known cities (demo localities). */
    private const LOCALITIES = [
        'goa' => ['Calangute', 'Candolim', 'Baga', 'Panaji', 'Colva', 'Anjuna'],
        'mumbai' => ['Andheri East', 'Juhu', 'Colaba', 'Bandra Kurla Complex', 'Powai', 'Lower Parel'],
        'delhi' => ['Connaught Place', 'Aerocity', 'Karol Bagh', 'Paharganj', 'Saket', 'Nehru Place'],
        'new delhi' => ['Connaught Place', 'Aerocity', 'Karol Bagh', 'Paharganj', 'Saket', 'Nehru Place'],
        'bengaluru' => ['MG Road', 'Whitefield', 'Indiranagar', 'Koramangala', 'Hebbal', 'Electronic City'],
        'bangalore' => ['MG Road', 'Whitefield', 'Indiranagar', 'Koramangala', 'Hebbal', 'Electronic City'],
        'chennai' => ['T Nagar', 'Egmore', 'OMR', 'Guindy', 'Nungambakkam', 'Mylapore'],
        'jaipur' => ['MI Road', 'C-Scheme', 'Amer Road', 'Bani Park', 'Malviya Nagar', 'Vaishali Nagar'],
        'hyderabad' => ['Banjara Hills', 'HITEC City', 'Gachibowli', 'Begumpet', 'Jubilee Hills', 'Secunderabad'],
        'kochi' => ['Fort Kochi', 'Marine Drive', 'Edappally', 'Kakkanad', 'MG Road', 'Vyttila'],
        'manali' => ['Mall Road', 'Old Manali', 'Aleo', 'Log Huts Area', 'Hadimba Road', 'Prini'],
        'udaipur' => ['Lake Pichola', 'Fateh Sagar', 'City Palace Road', 'Ambamata', 'Hiran Magri', 'Sukhadia Circle'],
        'shimla' => ['Mall Road', 'The Ridge', 'Chotta Shimla', 'Kufri Road', 'Lakkar Bazaar', 'Sanjauli'],
        'dubai' => ['Deira', 'Bur Dubai', 'Downtown Dubai', 'Dubai Marina', 'Jumeirah', 'Al Barsha'],
        'singapore' => ['Marina Bay', 'Orchard Road', 'Little India', 'Chinatown', 'Sentosa', 'Bugis'],
        'bangkok' => ['Sukhumvit', 'Silom', 'Siam', 'Khao San Road', 'Riverside', 'Pratunam'],
    ];

    public function code(): string
    {
        return 'MOCKHOTEL';
    }

    /** Property content for one demo property in one city. */
    public static function contentFor(string $code, string $city, int $index = 0): ?array
    {
        $c = self::CONTENT[$code] ?? null;
        if (! $c) {
            return null;
        }
        $list = self::LOCALITIES[mb_strtolower(trim($city))] ?? ['City centre', 'Near the railway station', 'Airport road', 'Old town', 'Business district', 'Lakeside'];
        $locality = $list[abs(crc32($code.'|'.$city)) % count($list)];
        $seed = abs(crc32($code.$city));
        $c['locality'] = $locality;
        $c['address'] = (10 + $seed % 180).', '.$locality.', '.$city;
        $c['description'] = str_replace('{city}', $city, $c['description']);
        $c['nearby'] = [
            ['City centre', (1 + $seed % 6).'.'.($seed % 10).' km'],
            ['Railway station', (2 + ($seed >> 3) % 9).' km'],
            ['Airport', (8 + ($seed >> 5) % 30).' km'],
        ];
        $c['images'] = array_map(fn ($slot) => ['path' => 'hotel-media/demo/'.strtolower($code).'/'.$slot.'.jpg', 'category' => $slot], $c['slots']);
        unset($c['slots']);

        return $c;
    }

    /** Room photos for a room type at a demo property (only if synced). */
    public static function roomContentFor(string $code, string $roomType): array
    {
        $grade = str_contains(strtolower($roomType), 'suite') ? 'suite' : (str_contains(strtolower($roomType), 'deluxe') ? 'deluxe' : 'standard');
        $dir = 'hotel-media/demo/'.strtolower($code).'/';

        return ['images' => [
            ['path' => $dir.'room-'.$grade.'.jpg', 'category' => 'room-'.$grade],
            ['path' => $dir.'bathroom.jpg', 'category' => 'bathroom'],
        ]];
    }

    public function searchAvailability(SearchRequest $request, array $credentials): array
    {
        $results = [];
        $city = $request->origin;
        $checkIn = $request->departureDate;
        $checkOut = $request->returnDate ?? $checkIn;
        $nights = max(1, (int) ((strtotime($checkOut) - strtotime($checkIn)) / 86400));
        $stackSeed = $city.'|'.$checkIn.'|'.$checkOut;

        foreach (self::PROPERTIES as [$name, $code, $starRating, $baseMultiplier]) {
            $propertySeed = $stackSeed.'|'.$code;

            // Not every property has availability for every stay.
            if ($this->seededInt($propertySeed.'|offers', 0, 99) < 10) {
                continue;
            }

            $baseNightlyRate = 1200 + $this->seededInt($propertySeed.'|rate', 0, 4800);

            foreach (self::ROOM_TYPES as [$roomType, $mealPlan, $roomMultiplier]) {
                $roomSeed = $propertySeed.'|'.$roomType;

                // Not every property offers every room type.
                if ($this->seededInt($roomSeed.'|offer', 0, 99) < 20) {
                    continue;
                }

                $nightlyRate = $baseNightlyRate * $baseMultiplier * $roomMultiplier;
                $netAmount = number_format($nightlyRate * $nights, 2, '.', '');
                $roomsAvailable = $this->seededInt($roomSeed.'|rooms', 1, 15);
                $isRefundable = $this->seededInt($roomSeed.'|refund', 0, 1) === 1;

                $externalId = strtoupper(Str::random(10));

                $segments = [[
                    'sequence' => 1,
                    'origin' => $city,
                    'destination' => $name,
                    'departure_at' => $checkIn.'T14:00:00',
                    'arrival_at' => $checkOut.'T11:00:00',
                    'carrier_or_provider' => $name,
                    'fare_basis' => $roomType,
                    'star_rating' => $starRating,
                    'meal_plan' => $mealPlan,
                    'nights' => $nights,
                ]];

                $results[] = new SearchResultItem(
                    supplierCode: $this->code(),
                    externalId: $externalId,
                    netAmount: $netAmount,
                    currency: 'INR',
                    carrierOrProvider: $name,
                    fareBasis: $roomType,
                    segments: $segments,
                    raw: ['mock' => true, 'external_id' => $externalId],
                    isRefundable: $isRefundable,
                    seatsAvailable: $roomsAvailable,
                    starRating: $starRating,
                    mealPlan: $mealPlan,
                    nights: $nights,
                    hotelContent: self::contentFor($code, $city),
                    roomContent: self::roomContentFor($code, $roomType),
                );
            }
        }

        // Guarantee at least a couple of options even on an unlucky seed.
        if (count($results) < 2) {
            return $this->guaranteedFallback($request, $city, $checkIn, $checkOut, $nights);
        }

        return $results;
    }

    public function priceCheck(string $externalId, array $credentials): FareRuleResult
    {
        $seed = crc32($externalId);
        $netAmount = number_format(1200 + ($seed % 4800), 2, '.', '');

        return new FareRuleResult(
            isStillAvailable: true,
            confirmedNetAmount: $netAmount,
            isRefundable: $seed % 3 !== 0,
            rules: ['cancellation_fee' => 'Free cancellation up to 24 hours before check-in on refundable rates, thereafter one night\'s charge.'],
        );
    }

    public function holdBooking(string $externalId, array $passengers, array $credentials): BookingHoldResult
    {
        if ($passengers === []) {
            throw new SupplierException($this->code(), 'At least one guest is required to hold a booking.');
        }

        $seed = crc32($externalId);
        $netAmount = number_format(1200 + ($seed % 4800), 2, '.', '');

        return new BookingHoldResult(
            supplierBookingRef: 'MOCKHOTEL-'.strtoupper(Str::random(8)),
            holdExpiresAt: new \DateTimeImmutable('+30 minutes'),
            netAmount: $netAmount,
        );
    }

    public function confirmBooking(string $supplierBookingRef, array $credentials): BookingConfirmResult
    {
        if (! str_starts_with($supplierBookingRef, 'MOCKHOTEL-')) {
            throw new SupplierException($this->code(), "Unknown supplier booking reference: {$supplierBookingRef}");
        }

        return new BookingConfirmResult(
            supplierBookingRef: $supplierBookingRef,
            isTicketed: true,
            ticketNumbers: ['CONF-'.strtoupper(Str::random(10))],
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
        return new SupplierBalance(amount: '500000.00', currency: 'INR');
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
    private function guaranteedFallback(SearchRequest $request, string $city, string $checkIn, string $checkOut, int $nights): array
    {
        $property = self::PROPERTIES[0];
        [$name, , $starRating] = $property;
        $results = [];

        foreach ([0, 1] as $index) {
            [$roomType, $mealPlan] = self::ROOM_TYPES[$index];
            $externalId = strtoupper(Str::random(10));
            $netAmount = number_format((1800 + $index * 900) * $nights, 2, '.', '');

            $results[] = new SearchResultItem(
                supplierCode: $this->code(),
                externalId: $externalId,
                netAmount: $netAmount,
                currency: 'INR',
                carrierOrProvider: $name,
                fareBasis: $roomType,
                segments: [[
                    'sequence' => 1,
                    'origin' => $city,
                    'destination' => $name,
                    'departure_at' => $checkIn.'T14:00:00',
                    'arrival_at' => $checkOut.'T11:00:00',
                    'carrier_or_provider' => $name,
                    'fare_basis' => $roomType,
                    'star_rating' => $starRating,
                    'meal_plan' => $mealPlan,
                    'nights' => $nights,
                ]],
                raw: ['mock' => true, 'external_id' => $externalId],
                isRefundable: true,
                seatsAvailable: 10,
                starRating: $starRating,
                mealPlan: $mealPlan,
                nights: $nights,
                hotelContent: self::contentFor($property[1], $city),
                roomContent: self::roomContentFor($property[1], $roomType),
            );
        }

        return $results;
    }
}
