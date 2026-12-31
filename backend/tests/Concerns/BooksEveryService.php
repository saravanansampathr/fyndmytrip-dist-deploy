<?php

namespace Tests\Concerns;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Adapters\MockActivitySupplierAdapter;
use App\Domains\Suppliers\Adapters\MockBusSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockCabSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockCruiseSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockInsuranceSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Database\Seeders\VisaSampleProductSeeder;
use Laravel\Sanctum\Sanctum;

/**
 * Drives a real search -> hold -> pay flow for every service through the
 * public API, so pricing tests see exactly what a traveller or partner sees:
 * the price on the results page, the booking that gets saved and what the
 * wallet is charged.
 */
trait BooksEveryService
{
    public const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'cruise', 'activity', 'insurance', 'holiday', 'visa'];

    /** Two travellers everywhere, so per-passenger rules are visible. */
    public const PAX = 2;

    /** Book this airline / operator / hotel instead of the cheapest offer. */
    protected ?string $pickCarrier = null;

    /** Moves every trip a day later per booking so mock buses never fill up. */
    protected int $dayShift = 0;

    protected function choose(array $offers): array
    {
        $this->assertNotEmpty($offers, 'search returned no offers');
        if ($this->pickCarrier !== null) {
            foreach ($offers as $o) {
                if (($o['carrier_or_provider'] ?? $o['segments'][0]['carrier_or_provider'] ?? null) === $this->pickCarrier) {
                    return $o;
                }
            }
            $this->fail("No offer from {$this->pickCarrier}");
        }
        return $offers[0];
    }

    /** The mock airline marks some fares non-refundable by date, and these tests cancel for a refund:
     *  take the first refundable fare so the result doesn't depend on the day the suite runs. */
    protected function chooseRefundableFlight(array $offers): array
    {
        if ($this->pickCarrier === null) {
            foreach ($offers as $o) {
                if (($o['is_refundable'] ?? null) === true) {
                    return $o;
                }
            }
        }

        return $this->choose($offers);
    }

    protected function seedEveryService(Tenant $master): void
    {
        // A matrix books hundreds of times as one user; the per-user search
        // limit is not what these tests are about.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $adapters = [
            'flight' => MockFlightSupplierAdapter::class, 'hotel' => MockHotelSupplierAdapter::class,
            'bus' => MockBusSupplierAdapter::class, 'cab' => MockCabSupplierAdapter::class,
            'cruise' => MockCruiseSupplierAdapter::class, 'activity' => MockActivitySupplierAdapter::class,
            'insurance' => MockInsuranceSupplierAdapter::class,
        ];
        foreach ($adapters as $module => $adapter) {
            $supplier = Supplier::create(['code' => $module === 'flight' ? 'MOCKAIR' : 'MOCK'.strtoupper($module), 'name' => "Mock {$module}", 'supported_modules' => [$module], 'adapter_class' => $adapter]);
            TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['api_key' => 'test'], 'is_active' => true, 'priority_order' => 1]);
        }
        $this->seed(HolidaySamplePackageSeeder::class);
        $this->seed(VisaSampleProductSeeder::class);
    }

    protected function fund(User $user, string $amount = '5000000.00'): void
    {
        $svc = app(WalletService::class);
        $svc->credit(Wallet::query()->firstOrCreate(['tenant_id' => $user->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]), $amount, WalletLedgerEntry::REF_TOPUP);
        $svc->credit(Wallet::query()->firstOrCreate(['tenant_id' => $user->tenant_id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $user->tenant_id]), $amount, WalletLedgerEntry::REF_TOPUP);
    }

    /**
     * Search, then hold the first offer for PAX travellers.
     *
     * @return array{shown: string, offer: array, booking: Booking}
     */
    protected function searchAndHold(string $service, User $user): array
    {
        Sanctum::actingAs($user, ['*']);
        $shift = $this->dayShift++;
        $d = fn (int $days) => now()->addDays($days + $shift)->toDateString();

        switch ($service) {
            case 'flight':
                $offer = $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $d(12), 'adults' => self::PAX])->assertOk()->json('data.legs.0.offers');
                $offer = $this->chooseRefundableFlight($offer);
                // The results page shows the fare per adult.
                $shown = (float) $offer['gross_amount'] * self::PAX;
                $hold = $this->postJson('/api/flights/bookings', [
                    'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
                    'travel_date' => $d(12),
                    'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao', 'passenger_type' => 'adult'], ['first_name' => 'Ravi', 'last_name' => 'Rao', 'passenger_type' => 'adult']],
                    'contact_email' => 'asha@example.test', 'contact_phone' => '9876543210',
                ]);
                break;
            case 'hotel':
                $offer = $this->choose($this->postJson('/api/hotels/search', ['city' => 'Goa', 'check_in_date' => $d(10), 'check_out_date' => $d(12), 'rooms' => 1, 'guests' => self::PAX])->assertOk()->json('data.offers'));
                $shown = (float) $offer['gross_amount'];
                $hold = $this->postJson('/api/hotels/bookings', [
                    'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
                    'check_in_date' => $d(10), 'check_out_date' => $d(12), 'rooms' => 1, 'guests' => [['name' => 'Asha Rao', 'age' => 30], ['name' => 'Ravi Rao', 'age' => 31]],
                ]);
                break;
            case 'bus':
                $offers = $this->postJson('/api/bus/search', ['origin' => 'Chennai', 'destination' => 'Bengaluru', 'departure_date' => $d(5)])->assertOk()->json('data.offers');
                usort($offers, fn ($a, $b) => ($b['seats_available'] ?? 0) <=> ($a['seats_available'] ?? 0));
                $offer = $this->choose($offers);
                $map = $this->postJson('/api/bus/seatmap', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'travel_date' => $d(5), 'bus_type' => $offer['bus_type'], 'seats_available' => $offer['seats_available']])->assertOk()->json('data');
                $seats = [];
                foreach ($map['rows'] as $row) {
                    foreach ($row['seats'] as $seat) {
                        if ($seat['state'] === 'available' && count($seats) < self::PAX) {
                            $seats[] = $seat;
                        }
                    }
                }
                // The seat map shows each seat's price; the traveller pays the sum.
                $shown = array_sum(array_map(fn ($s) => (float) ($s['price'] ?? $s['gross_amount'] ?? $offer['gross_amount']), $seats));
                $hold = $this->postJson('/api/bus/bookings', [
                    'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
                    'travel_date' => $d(5), 'bus_type' => $offer['bus_type'], 'seats_available' => $offer['seats_available'],
                    'boarding_point' => $offer['boarding_points'][0]['point'] ?? $offer['boarding_point'],
                    'dropping_point' => $offer['dropping_points'][0]['point'] ?? $offer['dropping_point'],
                    'passengers' => array_map(fn ($s, $i) => ['name' => "Traveller {$i}", 'seat_number' => $s['seat_number'], 'gender' => 'female', 'title' => 'Ms', 'age' => 30], $seats, array_keys($seats)),
                ]);
                break;
            case 'cab':
                $offer = $this->choose($this->postJson('/api/cabs/search', ['origin' => 'Chennai', 'destination' => 'Pondicherry', 'travel_date' => $d(6), 'passengers' => self::PAX])->assertOk()->json('data.offers'));
                $shown = (float) $offer['gross_amount'];
                $hold = $this->postJson('/api/cabs/bookings', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0], 'travel_date' => $d(6), 'passengers' => [['name' => 'A', 'age' => 30], ['name' => 'B', 'age' => 31]]]);
                break;
            case 'cruise':
                $offer = $this->choose($this->postJson('/api/cruises/search', ['departure_port' => 'Chennai', 'arrival_port' => 'Colombo', 'sail_date' => $d(20), 'travellers' => self::PAX])->assertOk()->json('data.offers'));
                $shown = (float) $offer['gross_amount'];
                $hold = $this->postJson('/api/cruises/bookings', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0], 'sail_date' => $d(20), 'passengers' => [['name' => 'Jane Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()], ['name' => 'John Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()]]]);
                break;
            case 'activity':
                $offer = $this->choose($this->postJson('/api/activities/search', ['city' => 'Goa', 'activity_date' => $d(8), 'travellers' => self::PAX])->assertOk()->json('data.offers'));
                $shown = (float) $offer['gross_amount'];
                $hold = $this->postJson('/api/activities/bookings', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0], 'activity_date' => $d(8), 'passengers' => [['name' => 'A'], ['name' => 'B']]]);
                break;
            case 'insurance':
                $offer = $this->choose($this->postJson('/api/insurance/search', ['destination' => 'Thailand', 'trip_start_date' => $d(10), 'trip_end_date' => $d(17), 'travellers' => self::PAX])->assertOk()->json('data.offers'));
                $shown = (float) $offer['gross_amount'];
                $hold = $this->postJson('/api/insurance/bookings', ['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0], 'destination' => 'Thailand', 'trip_start_date' => $d(10), 'trip_end_date' => $d(17), 'passengers' => [['name' => 'Jane Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()], ['name' => 'John Traveller', 'dob' => '1990-04-12', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()]]]);
                break;
            case 'holiday':
                $slug = 'goa-beach-escape-north-south-goa';
                $travelers = [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing'], ['name' => 'Ravi Rao', 'occupancy_type' => 'adult_sharing']];
                $offer = $this->getJson("/api/packages/{$slug}")->assertOk()->json('data');
                $quote = $this->postJson("/api/packages/{$slug}/quote", ['travel_date' => $d(40), 'travelers' => $travelers])->assertOk()->json('data');
                $shown = (float) $quote['total_amount'];
                $offer['quote'] = $quote;
                $hold = $this->postJson("/api/packages/{$slug}/bookings", ['travel_date' => $d(40), 'travelers' => $travelers]);
                break;
            case 'visa':
                $offer = $this->getJson('/api/visa?q=Thailand')->assertOk()->json('data.0');
                $shown = (float) $offer['sell_price'] * self::PAX;
                $hold = $this->postJson("/api/visa/{$offer['id']}/applications", ['travel_date' => $d(30), 'applicants' => [['name' => 'Asha Rao', 'passport_number' => 'Z1234567', 'passport_expiry_date' => now()->addYears(5)->toDateString()], ['name' => 'Ravi Rao', 'passport_number' => 'Y7654321', 'passport_expiry_date' => now()->addYears(5)->toDateString()]]]);
                break;
            default:
                throw new \InvalidArgumentException($service);
        }

        $this->assertContains($hold->status(), [200, 201], "{$service} hold failed: ".$hold->getContent());

        return ['shown' => number_format($shown, 2, '.', ''), 'offer' => $offer, 'booking' => Booking::withoutTenantScope()->findOrFail($hold->json('data.id'))];
    }

    /** Pays a held booking in full from the wallet and returns it fresh. */
    protected function payInFull(Booking $booking): Booking
    {
        $url = match ($booking->module) {
            'flight' => "/api/flights/bookings/{$booking->id}/confirm",
            'hotel' => "/api/hotels/bookings/{$booking->id}/confirm",
            'bus' => "/api/bus/bookings/{$booking->id}/confirm",
            'cab' => "/api/cabs/bookings/{$booking->id}/confirm",
            'cruise' => "/api/cruises/bookings/{$booking->id}/confirm",
            'activity' => "/api/activities/bookings/{$booking->id}/confirm",
            'insurance' => "/api/insurance/bookings/{$booking->id}/confirm",
            'holiday' => "/api/holiday-bookings/{$booking->id}/confirm",
            'visa' => "/api/visa-bookings/{$booking->id}/confirm",
        };
        $r = $this->postJson($url, ['wallet_amount' => $booking->fresh()->recalculateTotal()]);
        $this->assertSame(200, $r->status(), "{$booking->module} payment failed: ".$r->getContent());

        return $booking->fresh();
    }
}
