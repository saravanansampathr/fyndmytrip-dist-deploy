<?php

return [
    // Redis-cached search results TTL — Master Brief §6: "short TTL (e.g.
    // 3-5 min) to reduce duplicate supplier calls and cost".
    'search_cache_ttl_seconds' => (int) env('SUPPLIER_SEARCH_CACHE_TTL', 240),

    // Circuit breaker: after this many consecutive failures within the
    // window, a supplier is skipped by the orchestrator for cooldown_seconds.
    'circuit_breaker' => [
        'failure_threshold' => (int) env('SUPPLIER_CB_FAILURE_THRESHOLD', 3),
        'cooldown_seconds' => (int) env('SUPPLIER_CB_COOLDOWN_SECONDS', 60),
    ],

    // Registered adapters keyed by supplier code — mirrors the `suppliers`
    // table's adapter_class column (Database Design Document §8.1). Real
    // TBO/TripJack/Akbar adapters register here once credentials exist.
    'adapters' => [
        'MOCKAIR' => \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::class,
        'TBO' => \App\Domains\Suppliers\Adapters\TBOFlightSupplierAdapter::class,
        'TRIPJACK' => \App\Domains\Suppliers\Adapters\TripJackSupplierAdapter::class,
        'AKBAR' => \App\Domains\Suppliers\Adapters\AkbarTravelsFlightSupplierAdapter::class,
        // Phase 3 (New Verticals & Real Booking Flows) — Bus, started first
        // since it already had the most groundwork. A deterministic fake
        // supplier until a real bus-operator API is wired in, same
        // stand-in role MOCKAIR plays for flights.
        'MOCKBUS' => \App\Domains\Suppliers\Adapters\MockBusSupplierAdapter::class,
        // Phase 3's second vertical — Hotel, same stand-in role MOCKBUS
        // plays for bus and MOCKAIR plays for flights.
        'MOCKHOTEL' => \App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter::class,
        // Phase 3's third vertical — Cab.
        'MOCKCAB' => \App\Domains\Suppliers\Adapters\MockCabSupplierAdapter::class,
        // Phase 3's fourth vertical — Insurance.
        'MOCKINSURANCE' => \App\Domains\Suppliers\Adapters\MockInsuranceSupplierAdapter::class,
        // Phase 3's fifth vertical — Cruise.
        'MOCKCRUISE' => \App\Domains\Suppliers\Adapters\MockCruiseSupplierAdapter::class,
        // Phase 3's sixth and final item — Activities.
        'MOCKACTIVITY' => \App\Domains\Suppliers\Adapters\MockActivitySupplierAdapter::class,
        // Contracted suppliers waiting for their API documentation (see
        // PendingSupplierAdapter): credentials can be saved and they can be
        // switched on per service in Supplier routing already.
        'OYO' => \App\Domains\Suppliers\Adapters\OyoHotelSupplierAdapter::class,
        'FAB' => \App\Domains\Suppliers\Adapters\FabHotelsSupplierAdapter::class,
        'RIYA' => \App\Domains\Suppliers\Adapters\RiyaSupplierAdapter::class,
        // Demo only: a second supplier selling the same flights / hotels
        // at different prices, to show supplier routing on the demo site.
        'MOCKAIR2' => \App\Domains\Suppliers\Adapters\MockFlightSupplierBAdapter::class,
        'MOCKHOTEL2' => \App\Domains\Suppliers\Adapters\MockHotelSupplierBAdapter::class,
    ],

    // Which services each supplier's adapter can actually search and book
    // today. A supplier may SELL more (suppliers.supported_modules, shown
    // in Supplier routing); a service not listed here is never asked for
    // prices, and the admin page shows it as "waiting for API docs". A
    // supplier not listed at all (a partner's custom supplier) is assumed
    // integrated for everything it sells.
    'integrated_modules' => [
        'AKBAR' => [],
        'TBO' => ['flight'],
        // Built from TripJack's published API reference (Dec 26): Flights v2,
        // Hotels v3, TripSafe insurance v2, Bus v1 and Cabs v2. Each service
        // still needs TripJack to enable it on the API key. Never add
        // 'holiday': holidays are FyndMyTrip's own packages only.
        'TRIPJACK' => ['flight', 'hotel', 'insurance', 'bus', 'cab'],
        'OYO' => [],
        'FAB' => [],
        'RIYA' => [],
    ],

    // Per-supplier credential field templates for the CRM's Supplier
    // Connections screen (SupplierConnectionController@index) — which text
    // fields to render, and which are secrets that should be masked once
    // saved and never re-sent to the frontend in plaintext.
    'credential_fields' => [
        'MOCKAIR' => [],
        'TBO' => [
            ['key' => 'client_id', 'label' => 'Client ID', 'secret' => false, 'placeholder' => 'ApiIntegrationNew'],
            ['key' => 'username', 'label' => 'Username', 'secret' => false],
            ['key' => 'password', 'label' => 'Password', 'secret' => true],
            ['key' => 'base_url', 'label' => 'API base URL (optional override)', 'secret' => false],
        ],
        'TRIPJACK' => [
            ['key' => 'api_key', 'label' => 'API key', 'secret' => true],
            ['key' => 'environment', 'label' => 'Environment: test (UAT) or live', 'secret' => false, 'placeholder' => 'test'],
            ['key' => 'booking_email', 'label' => 'Booking email sent to TripJack', 'secret' => false],
            ['key' => 'booking_phone', 'label' => 'Booking mobile sent to TripJack (+91...)', 'secret' => false],
            ['key' => 'pay_user_id', 'label' => 'TripJack user id (for wallet payments; optional)', 'secret' => false],
            ['key' => 'booking_pincode', 'label' => 'Office pin code (sent with TripSafe insurance)', 'secret' => false],
            ['key' => 'hotel_api_key', 'label' => 'Hotel API key (only if TripJack gave a separate one)', 'secret' => true],
            ['key' => 'insurance_api_key', 'label' => 'TripSafe API key (only if separate)', 'secret' => true],
            ['key' => 'bus_api_key', 'label' => 'Bus API key (only if separate)', 'secret' => true],
            ['key' => 'cab_api_key', 'label' => 'Cabs API key (only if separate)', 'secret' => true],
            ['key' => 'gst_number', 'label' => 'GST number for airline GST invoices (optional)', 'secret' => false],
            ['key' => 'gst_name', 'label' => 'GST registered name (optional)', 'secret' => false],
            ['key' => 'gst_address', 'label' => 'GST registered address (optional, up to 70 letters)', 'secret' => false],
            ['key' => 'gst_city', 'label' => 'GST city (some airlines ask for it)', 'secret' => false],
            ['key' => 'gst_pincode', 'label' => 'GST pin code (some airlines ask for it)', 'secret' => false],
            ['key' => 'gst_state', 'label' => 'GST state (some airlines ask for it)', 'secret' => false],
            ['key' => 'base_url', 'label' => 'Flights API address (optional override)', 'secret' => false],
        ],
        'AKBAR' => [
            ['key' => 'api_key', 'label' => 'API key', 'secret' => true],
            ['key' => 'api_secret', 'label' => 'API secret', 'secret' => true],
            ['key' => 'base_url', 'label' => 'API base URL', 'secret' => false],
        ],
        'MOCKBUS' => [],
        'MOCKHOTEL' => [],
        'MOCKCAB' => [],
        'MOCKINSURANCE' => [],
        'MOCKCRUISE' => [],
        'MOCKACTIVITY' => [],
        'OYO' => [
            ['key' => 'api_key', 'label' => 'API key / access token', 'secret' => true],
            ['key' => 'partner_id', 'label' => 'Partner / account ID', 'secret' => false],
            ['key' => 'base_url', 'label' => 'API base URL', 'secret' => false],
        ],
        'FAB' => [
            ['key' => 'api_key', 'label' => 'API key', 'secret' => true],
            ['key' => 'partner_id', 'label' => 'Partner / account ID', 'secret' => false],
            ['key' => 'base_url', 'label' => 'API base URL', 'secret' => false],
        ],
        'RIYA' => [
            ['key' => 'username', 'label' => 'Username / agency code', 'secret' => false],
            ['key' => 'password', 'label' => 'Password', 'secret' => true],
            ['key' => 'api_key', 'label' => 'API key (if given)', 'secret' => true],
            ['key' => 'base_url', 'label' => 'API base URL', 'secret' => false],
        ],
        'MOCKAIR2' => [],
        'MOCKHOTEL2' => [],
    ],

    // Web addresses a supplier's "API base URL" may point at (that domain or a
    // sub-domain of it). A partner admin can type a base URL, so without this
    // list a URL could point our server at its own network (SSRF). Add hosts a
    // supplier gives you with SUPPLIER_HOSTS_<CODE>=host1,host2 in .env.
    'allowed_hosts' => [
        'TBO' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_TBO', 'tektravels.com,travelboutiqueonline.com,tboholidays.com')))),
        'TRIPJACK' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_TRIPJACK', 'tripjack.com')))),
        'AKBAR' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_AKBAR', 'akbartravels.com,akbartravelsonline.com')))),
        'OYO' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_OYO', 'oyorooms.com,oyo.com')))),
        'FAB' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_FAB', 'fabhotels.com')))),
        'RIYA' => array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_HOSTS_RIYA', 'riya.travel,riyaconnect.com')))),
    ],

    // TBO / Tek Travels Flight API — see backend/docs/supplier-integration-notes.md
    // for the full research writeup. No self-service sandbox exists: TBO issues
    // a UserName/Password pair (their "test environment credentials") only after
    // agency registration and onboarding by apiintegrationteam@tbo.com. Until
    // then this adapter is wired and ready but unexercised against a live TBO
    // endpoint.
    'tbo' => [
        'base_url' => env('TBO_API_BASE_URL', 'http://api.tektravels.com/BookingEngineService_Air/AirService.svc/rest'),
        'client_id' => env('TBO_CLIENT_ID', 'ApiIntegrationNew'),
        'username' => env('TBO_USERNAME'),
        'password' => env('TBO_PASSWORD'),
    ],

    // TripJack — built from TripJack's published API reference
    // (https://tripjack.com/page/api-doc, read Dec 26). One partner `apikey`
    // header per call; UAT ("test") and production ("live") keys and hosts
    // are separate, and TripJack only answers from IP addresses whitelisted
    // on the key. See docs/suppliers/tripjack.md for switching it on.
    'tripjack' => [
        'environment' => env('TRIPJACK_ENV', 'test'),
        'api_key' => env('TRIPJACK_API_KEY'),
        // Kept for older .env files: overrides the flights host only.
        'base_url' => env('TRIPJACK_API_BASE_URL'),
        'hosts' => [
            'test' => [
                'flight' => 'https://apitest.tripjack.com',
                'hotel_search' => 'https://apitest-hms.tripjack.com',
                'hotel_book' => 'https://apitest-hotel-booker.tripjack.com',
                'hotel_static' => 'https://apitest.tripjack.com',
                'insurance' => 'https://apitest.tripjack.com',
                'bus' => 'https://apitest-bus-backend.tripjack.com',
                'cab' => 'https://apitest-cabs.tripjack.com',
            ],
            'live' => [
                'flight' => 'https://tripjack.com',
                'hotel_search' => 'https://hms-search.tripjack.com',
                'hotel_book' => 'https://hms-booker.tripjack.com',
                'hotel_static' => 'https://hms-search.tripjack.com',
                'insurance' => 'https://tripjack.com',
                'bus' => 'https://bus-backend.tripjack.com',
                'cab' => 'https://cabs-backend.tripjack.com',
            ],
        ],
        // TripJack's bus reference marks /api/v1 as "to be confirmed".
        'bus_base_path' => env('TRIPJACK_BUS_BASE_PATH', '/api/v1'),
        // Seconds between booking-detail checks after a booking call
        // (TripJack asks for a 5 second wait), and how many checks.
        'poll_seconds' => (int) env('TRIPJACK_POLL_SECONDS', 5),
        'poll_attempts' => (int) env('TRIPJACK_POLL_ATTEMPTS', 3),
        // Guest nationality id for hotel search (TripJack country id; 106 = India).
        'hotel_nationality' => env('TRIPJACK_HOTEL_NATIONALITY', '106'),
        // At most this many hotels of a city are priced per search (100 per call).
        'hotel_max_per_search' => (int) env('TRIPJACK_HOTELS_PER_SEARCH', 300),
        // Countries whose hotel cities are downloaded by
        // `php artisan tripjack:hotel-cities` (TripJack country names).
        'hotel_countries' => array_filter(array_map('trim', explode(',', (string) env('TRIPJACK_HOTEL_COUNTRIES', 'INDIA,UNITED ARAB EMIRATES,THAILAND,SINGAPORE,MALAYSIA,INDONESIA,SRI LANKA,MALDIVES,NEPAL,VIETNAM,UNITED KINGDOM,FRANCE,SWITZERLAND,ITALY,TURKEY,SAUDI ARABIA,QATAR,OMAN,UNITED STATES')))),
    ],
];
