<?php

/*
| Cruise search card (Dec 22): destination by city, sail month, nights,
| cruise line. The destination list below is what people can pick even
| before any supplier answers; ports a supplier or our own inventory sails
| from are added to it at run time (CruiseBookingController::options()).
| Each port: [city, country, region]. The region groups the type-ahead
| list and lets a supplier adapter pick nearby home ports.
*/

return [
    'ports' => [
        ['Chennai', 'India', 'India & Sri Lanka'],
        ['Kochi', 'India', 'India & Sri Lanka'],
        ['Mumbai', 'India', 'India & Sri Lanka'],
        ['Goa', 'India', 'India & Sri Lanka'],
        ['Visakhapatnam', 'India', 'India & Sri Lanka'],
        ['Puducherry', 'India', 'India & Sri Lanka'],
        ['Colombo', 'Sri Lanka', 'India & Sri Lanka'],
        ['Hambantota', 'Sri Lanka', 'India & Sri Lanka'],
        ['Jaffna', 'Sri Lanka', 'India & Sri Lanka'],
        ['Trincomalee', 'Sri Lanka', 'India & Sri Lanka'],
        ['Kavaratti', 'India', 'Lakshadweep'],
        ['Agatti', 'India', 'Lakshadweep'],
        ['Kadmat', 'India', 'Lakshadweep'],
        ['Port Blair', 'India', 'Andaman'],
        ['Singapore', 'Singapore', 'South-East Asia'],
        ['Kuala Lumpur', 'Malaysia', 'South-East Asia'],
        ['Penang', 'Malaysia', 'South-East Asia'],
        ['Langkawi', 'Malaysia', 'South-East Asia'],
        ['Phuket', 'Thailand', 'South-East Asia'],
        ['Bali', 'Indonesia', 'South-East Asia'],
        ['Ha Long Bay', 'Vietnam', 'South-East Asia'],
        ['Dubai', 'UAE', 'Arabian Gulf'],
        ['Abu Dhabi', 'UAE', 'Arabian Gulf'],
        ['Doha', 'Qatar', 'Arabian Gulf'],
        ['Muscat', 'Oman', 'Arabian Gulf'],
        ['Darwin', 'Australia', 'Australia'],
        ['Cairns', 'Australia', 'Australia'],
        ['Brisbane', 'Australia', 'Australia'],
        ['Sydney', 'Australia', 'Australia'],
    ],

    // Nights filter on the search card: key => [min, max] (max null = no limit).
    'night_ranges' => [
        '1-3' => [1, 3],
        '4-6' => [4, 6],
        '7-9' => [7, 9],
        '10-13' => [10, 13],
        '14+' => [14, null],
    ],

    // How many months ahead the sail-month picker offers, current month included.
    'months_ahead' => 18,
];
