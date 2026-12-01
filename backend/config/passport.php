<?php

/*
 * Passport upload with auto-check (flights, insurance, visa).
 *
 * The passport is read on the traveller's own device (tesseract.js in the
 * browser / app, files under public/ocr) and the machine-readable strip
 * (MRZ) is checked again here with its ICAO check digits. No paid OCR or
 * AI service is used. Files are kept encrypted on the private disk and
 * deleted automatically (see passports:purge).
 */
return [
    // Largest upload accepted, in kilobytes.
    'max_upload_kb' => (int) env('PASSPORT_MAX_UPLOAD_KB', 8192),

    // Private disk + folder for the encrypted files (never web-served).
    'disk' => env('PASSPORT_DISK', 'local'),
    'folder' => 'passport-scans',

    // An upload never used in a booking is deleted after this many hours.
    'unlinked_hours' => (int) env('PASSPORT_UNLINKED_HOURS', 48),

    // A file linked to a booking is deleted this many days after the trip
    // ends (or after the booking date when the booking has no trip date).
    'days_after_travel' => (int) env('PASSPORT_DAYS_AFTER_TRAVEL', 30),

    // Optional: a tesseract binary on the server, used only when the device
    // could not read the passport itself. Empty = off (cPanel has none).
    'server_ocr_binary' => env('PASSPORT_OCR_BINARY', ''),
];
