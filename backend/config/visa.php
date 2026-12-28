<?php

/*
 * Visa pricing rule (owner's instruction, 20 Dec 2026).
 *
 * A visa's price is the embassy's own visa fee (entered per country in the CRM)
 * plus FyndMyTrip's service charge plus GST on that service charge:
 *  - UK, USA, Canada, Australia, New Zealand, Ireland and every European country:
 *    Rs 10,000 + GST
 *  - every other country: Rs 5,000 + GST
 * The CRM can override the service charge for any single visa.
 */
return [
    'service_fee' => [
        'premium' => (float) env('VISA_SERVICE_FEE_PREMIUM', 10000),
        'standard' => (float) env('VISA_SERVICE_FEE_STANDARD', 5000),
    ],

    // GST on our service charge, in percent. The embassy fee carries no GST from us.
    'service_fee_gst_percent' => (float) env('VISA_SERVICE_FEE_GST_PERCENT', 18),

    // ISO 3166-1 alpha-2 codes charged the premium service fee.
    'premium_countries' => [
        // Named by the owner
        'GB', 'US', 'CA', 'AU', 'NZ', 'IE',
        // Europe: Schengen, EU and the rest of the continent
        'AD', 'AL', 'AT', 'BA', 'BE', 'BG', 'BY', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES',
        'FI', 'FR', 'GR', 'HR', 'HU', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MD', 'ME',
        'MK', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'RS', 'RU', 'SE', 'SI', 'SK', 'SM', 'TR',
        'UA', 'VA', 'XK',
    ],
];
