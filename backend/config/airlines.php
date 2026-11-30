<?php

/*
| Airline self-service links used by My trips → Manage trip: web check-in,
| flight status and when online check-in opens (hours before departure).
| Admins can override or add airlines in Admin settings group "trip_tools"
| (airlines.<IATA code>.checkin_url|status_url|checkin_opens_hours).
| 'names' are matched (case-insensitive) against the booked carrier name.
*/
return [
    '6E' => ['name' => 'IndiGo', 'names' => ['indigo'], 'checkin_url' => 'https://www.goindigo.in/web-check-in.html', 'status_url' => 'https://www.goindigo.in/check-flight-status.html', 'checkin_opens_hours' => 48],
    'AI' => ['name' => 'Air India', 'names' => ['air india', 'vistara'], 'checkin_url' => 'https://www.airindia.com/in/en/manage/web-checkin.html', 'status_url' => 'https://www.airindia.com/in/en/manage/flight-status.html', 'checkin_opens_hours' => 48],
    'IX' => ['name' => 'Air India Express', 'names' => ['air india express', 'airasia india'], 'checkin_url' => 'https://www.airindiaexpress.com/checkin-home', 'status_url' => 'https://www.airindiaexpress.com/flight-status', 'checkin_opens_hours' => 48],
    'SG' => ['name' => 'SpiceJet', 'names' => ['spicejet'], 'checkin_url' => 'https://www.spicejet.com/check-in', 'status_url' => 'https://www.spicejet.com/flight-status', 'checkin_opens_hours' => 48],
    'QP' => ['name' => 'Akasa Air', 'names' => ['akasa'], 'checkin_url' => 'https://www.akasaair.com/check-in', 'status_url' => 'https://www.akasaair.com/flight-status', 'checkin_opens_hours' => 48],
    '9I' => ['name' => 'Alliance Air', 'names' => ['alliance air'], 'checkin_url' => 'https://www.allianceair.in/', 'status_url' => 'https://www.allianceair.in/', 'checkin_opens_hours' => 48],
    'EK' => ['name' => 'Emirates', 'names' => ['emirates'], 'checkin_url' => 'https://www.emirates.com/in/english/manage-booking/online-check-in/', 'status_url' => 'https://www.emirates.com/in/english/manage-booking/flight-status/', 'checkin_opens_hours' => 48],
    'EY' => ['name' => 'Etihad Airways', 'names' => ['etihad'], 'checkin_url' => 'https://www.etihad.com/en-in/manage/check-in', 'status_url' => 'https://www.etihad.com/en-in/manage/flight-status', 'checkin_opens_hours' => 30],
    'QR' => ['name' => 'Qatar Airways', 'names' => ['qatar'], 'checkin_url' => 'https://www.qatarairways.com/en-in/manage-booking/online-check-in.html', 'status_url' => 'https://www.qatarairways.com/en-in/flight-status.html', 'checkin_opens_hours' => 48],
    'FZ' => ['name' => 'flydubai', 'names' => ['flydubai'], 'checkin_url' => 'https://www.flydubai.com/en/plan/check-in', 'status_url' => 'https://www.flydubai.com/en/flight-status', 'checkin_opens_hours' => 48],
    'G9' => ['name' => 'Air Arabia', 'names' => ['air arabia'], 'checkin_url' => 'https://www.airarabia.com/en/online-check-in', 'status_url' => 'https://www.airarabia.com/en/flight-status', 'checkin_opens_hours' => 48],
    'SQ' => ['name' => 'Singapore Airlines', 'names' => ['singapore airlines'], 'checkin_url' => 'https://www.singaporeair.com/en_UK/in/plan-travel/check-in/', 'status_url' => 'https://www.singaporeair.com/en_UK/in/travel-info/flight-status/', 'checkin_opens_hours' => 48],
    'TG' => ['name' => 'Thai Airways', 'names' => ['thai'], 'checkin_url' => 'https://www.thaiairways.com/en/manage/online-check-in.page', 'status_url' => 'https://www.thaiairways.com/en/flight-status', 'checkin_opens_hours' => 24],
    'MH' => ['name' => 'Malaysia Airlines', 'names' => ['malaysia airlines'], 'checkin_url' => 'https://www.malaysiaairlines.com/in/en/plan-your-trip/check-in.html', 'status_url' => 'https://www.malaysiaairlines.com/in/en/flight-status.html', 'checkin_opens_hours' => 48],
    'AK' => ['name' => 'AirAsia', 'names' => ['airasia'], 'checkin_url' => 'https://www.airasia.com/check-in/en/gb', 'status_url' => 'https://www.airasia.com/flightstatus/en/gb', 'checkin_opens_hours' => 48],
    'BA' => ['name' => 'British Airways', 'names' => ['british airways'], 'checkin_url' => 'https://www.britishairways.com/travel/olcilandingpageauthreq/public/en_in', 'status_url' => 'https://www.britishairways.com/travel/flightstatus/public/en_in', 'checkin_opens_hours' => 24],
    'LH' => ['name' => 'Lufthansa', 'names' => ['lufthansa'], 'checkin_url' => 'https://www.lufthansa.com/in/en/online-check-in', 'status_url' => 'https://www.lufthansa.com/in/en/flight-status', 'checkin_opens_hours' => 23],
];
