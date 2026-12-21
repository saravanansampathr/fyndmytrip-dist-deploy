<?php

namespace Tests\Unit;

use App\Domains\Suppliers\Support\FlightItinerary;
use Tests\TestCase;

class FlightItineraryTest extends TestCase
{
    public function test_chennai_to_dubai_keeps_local_times_and_exact_travel_time(): void
    {
        // Departs 22:15 IST, lands 00:45 Dubai time next day: 4h flight, not 2h30.
        $it = FlightItinerary::build([[
            'origin' => 'MAA', 'destination' => 'DXB', 'departure_at' => '2026-12-31T22:15:00', 'arrival_at' => '2027-01-01T00:45:00',
            'flight_number' => 'EK 547', 'origin_terminal' => '4', 'destination_terminal' => 'T3',
        ]], ['carrier_or_provider' => 'Emirates']);

        $leg = $it['legs'][0];
        $this->assertSame('IST', $leg['departure_tz_abbr']);
        $this->assertSame('+05:30', $leg['departure_utc_offset']);
        $this->assertSame('GST', $leg['arrival_tz_abbr']);
        $this->assertSame('+04:00', $leg['arrival_utc_offset']);
        $this->assertSame('T4', $leg['origin_terminal']);
        $this->assertSame(240, $it['total_minutes']);
        $this->assertSame(0, $it['stops']);
    }

    public function test_tbo_segments_give_layover_airport_terminals_and_wait(): void
    {
        $seg = fn ($o, $ot, $d, $dt, $dep, $arr, $fn) => [
            'Origin' => ['Airport' => ['AirportCode' => $o, 'Terminal' => $ot], 'DepTime' => $dep],
            'Destination' => ['Airport' => ['AirportCode' => $d, 'Terminal' => $dt], 'ArrTime' => $arr],
            'Airline' => ['AirlineCode' => '6E', 'FlightNumber' => $fn, 'AirlineName' => 'IndiGo'], 'Craft' => '320',
        ];
        $it = FlightItinerary::build([
            $seg('MAA', '1', 'BOM', '2', '2026-12-31T06:00:00', '2026-12-31T08:00:00', '5001'),
            $seg('BOM', '1', 'DXB', '1', '2026-12-31T10:30:00', '2026-12-31T12:00:00', '1407'),
        ]);

        $this->assertSame(1, $it['stops']);
        $this->assertSame('BOM', $it['layovers'][0]['airport']);
        $this->assertSame(150, $it['layovers'][0]['minutes']);
        $this->assertTrue($it['layovers'][0]['terminal_change']);
        $this->assertSame('6E 5001', $it['legs'][0]['flight_number']);
        // 06:00 IST to 12:00 Dubai = 07:30 IST: 7h 30m door to door.
        $this->assertSame(450, $it['total_minutes']);
    }

    public function test_tripjack_segments_are_understood(): void
    {
        $it = FlightItinerary::build([[
            'da' => ['code' => 'DEL', 'terminal' => 'Terminal 3'], 'aa' => ['code' => 'BOM', 'terminal' => 'Terminal 2'],
            'dt' => '2026-12-31T21:00', 'at' => '2026-12-31T23:10', 'fD' => ['aI' => ['code' => 'AI', 'name' => 'Air India'], 'fN' => '865', 'eT' => '32N'],
        ]]);

        $this->assertSame('AI 865', $it['legs'][0]['flight_number']);
        $this->assertSame('Terminal 3', $it['legs'][0]['origin_terminal']);
        $this->assertSame(130, $it['total_minutes']);
    }
}
