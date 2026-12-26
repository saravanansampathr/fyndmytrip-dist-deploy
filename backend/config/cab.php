<?php

/*
| Cab trips (Dec 25, 2026): one way, round trip, multi-stop, airport transfer
| (App\Support\Search\CabTrip). Suppliers and our own cab inventory quote one
| point-to-point leg; these multipliers turn that into the trip's fare.
| Change them here (or with the env values) when a supplier's own round-trip
| or multi-stop prices are connected.
*/

return [
    'trip_pricing' => [
        // A round trip drives the route twice.
        'round_trip_legs' => (float) env('CAB_ROUND_TRIP_LEGS', 2),
        // Each extra day the car waits for the return (driver allowance, night halt).
        'round_trip_extra_day' => (float) env('CAB_ROUND_TRIP_EXTRA_DAY', 0.25),
        // Each stop on the way adds this share of the one-way fare.
        'per_stop' => (float) env('CAB_PER_STOP', 0.15),
    ],
];
