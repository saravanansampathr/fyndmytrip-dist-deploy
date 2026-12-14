<?php

/*
| Default texts for every message the platform sends. Admins change them in
| Admin settings → Messages (stored in notification_templates); these are
| only the starting point and what a new event shows before anyone edits it.
| {{placeholders}} are filled from the booking.
*/

return [
    'placeholders' => [
        'customer_name' => 'Lead traveller or account name',
        'booking_code' => 'Booking ID, e.g. FMT-FL-000123',
        'service' => 'Flight, Hotel, Bus...',
        'trip' => 'Route, hotel or package name',
        'travel_date' => 'First travel date',
        'amount' => 'Total paid, with currency',
        'refund_amount' => 'Amount refunded, with currency',
        'ticket_numbers' => 'Ticket / PNR / voucher numbers',
        'status' => 'Booking status',
        'reason' => 'Reason (failures, cancellations)',
        'brand_name' => 'Your brand or the partner\'s brand',
        'support_email' => 'Support email',
        'support_phone' => 'Support phone',
        'manage_url' => 'Link to My Trips',
        'old_amount' => 'Fare alerts: the earlier price',
        'unsubscribe_url' => 'Offers, fare alerts, reminders: link to stop these emails',
        'search_url' => 'Abandoned search: link that re-runs the search',
        'offer_title' => 'Promotions: headline of the offer',
        'offer_text' => 'Promotions: offer details',
        'offer_code' => 'Promotions: coupon code',
        'pay_url' => 'Payment pending: link to finish paying',
        'hold_expires' => 'Payment pending: when the held fare is released',
        'otp' => 'Sign-in code: the 6-digit one-time code',
        'minutes' => 'Sign-in code: minutes the code stays valid',
    ],

    'events' => [
        'login_otp' => [
            'label' => 'Sign-in code (Login with OTP)',
            'audience' => 'customer',
            'email' => [
                'subject' => '{{otp}} is your {{brand_name}} sign-in code',
                'body' => "Hello {{customer_name}},\n\nYour one-time sign-in code is: {{otp}}\n\nIt works once and expires in {{minutes}} minutes. Never share it with anyone: {{brand_name}} staff will never ask for it.\n\nIf you did not try to sign in, you can ignore this email. Your account is safe.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{otp}} is your {{brand_name}} sign-in code. Valid {{minutes}} min. Do not share it with anyone.'],
        ],
        'booking_confirmed' => [
            'label' => 'Booking confirmed (paid)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Booking confirmed: {{booking_code}} · {{trip}}',
                'body' => "Dear {{customer_name}},\n\nThank you for booking with {{brand_name}}. Your {{service}} booking is confirmed.\n\nBooking ID: {{booking_code}}\nTrip: {{trip}}\nTravel date: {{travel_date}}\nAmount paid: {{amount}}\nTicket / reference: {{ticket_numbers}}\n\nYou can download your ticket and invoice from My Trips: {{manage_url}}\n\nNeed help? Email {{support_email}} or call {{support_phone}}.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: {{service}} booking {{booking_code}} confirmed for {{travel_date}}. Ref {{ticket_numbers}}. Amount {{amount}}.'],
            'whatsapp' => ['body' => "Hi {{customer_name}}, your {{service}} booking *{{booking_code}}* ({{trip}}) on {{travel_date}} is confirmed. Reference: {{ticket_numbers}}. Amount paid: {{amount}}. – {{brand_name}}"],
        ],
        'booking_cancelled' => [
            'label' => 'Booking cancelled',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Booking cancelled: {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nYour {{service}} booking {{booking_code}} ({{trip}}) has been cancelled.\n\nAny refund due will be processed as per the cancellation policy, and we will email you when it is done.\n\nNeed help? Email {{support_email}} or call {{support_phone}}.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: booking {{booking_code}} has been cancelled. Any refund due will follow as per policy.'],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, your booking *{{booking_code}}* ({{trip}}) has been cancelled. Any refund due will follow as per the cancellation policy. – {{brand_name}}'],
        ],
        'refund_completed' => [
            'label' => 'Refund completed',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Refund processed: {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nWe have refunded {{refund_amount}} for booking {{booking_code}} ({{trip}}). Bank and card refunds can take 5 to 7 working days to show.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: refund of {{refund_amount}} for booking {{booking_code}} has been processed.'],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, we have refunded *{{refund_amount}}* for booking {{booking_code}}. Bank and card refunds can take 5-7 working days. – {{brand_name}}'],
        ],
        'booking_failed' => [
            'label' => 'Booking could not be completed',
            'audience' => 'customer',
            'email' => [
                'subject' => 'We could not complete booking {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nWe could not complete your {{service}} booking {{booking_code}} ({{trip}}). If any amount was taken, our team is already looking at it and will confirm the booking or refund you in full.\n\nNeed help? Email {{support_email}} or call {{support_phone}}.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: booking {{booking_code}} could not be completed. If you were charged, we will confirm or refund in full.'],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, we could not complete booking *{{booking_code}}*. If you were charged, our team will confirm it or refund you in full. – {{brand_name}}'],
        ],
        'staff_booking_attention' => [
            'label' => 'Staff alert: paid booking needs attention',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Action needed: {{booking_code}} paid but not confirmed',
                'body' => "Booking {{booking_code}} ({{service}}, {{trip}}) was paid ({{amount}}) but could not be confirmed with the supplier.\n\nReason: {{reason}}\n\nOpen Admin settings → Failed bookings to issue it by hand or refund the customer.",
            ],
        ],
        'staff_alert' => [
            'label' => 'Staff alert: something needs a look',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Action needed: {{booking_code}}',
                'body' => "{{reason}}\n\nBooking / item: {{booking_code}}\nService: {{service}}\nAmount: {{amount}}",
            ],
        ],
        'trip_reminder' => [
            'label' => 'Trip reminder (day before travel)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Your {{service}} is tomorrow: {{trip}}',
                'body' => "Dear {{customer_name}},\n\nA quick reminder that your trip is coming up. Here are your booking details.\n\nBooking ID: {{booking_code}}\nTrip: {{trip}}\nTravel date: {{travel_date}}\nTicket / reference: {{ticket_numbers}}\n\nView my trip: {{manage_url}}\n\nCarry a government photo ID. For flights, web check-in is usually open now and you should reach the airport 2 hours early (3 hours for international).\n\nHave a great trip!\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: reminder, your {{service}} {{booking_code}} ({{trip}}) is on {{travel_date}}. Ref {{ticket_numbers}}. Have a great trip!'],
            'whatsapp' => ['body' => "Hi {{customer_name}}, a reminder that your {{service}} *{{booking_code}}* ({{trip}}) is on {{travel_date}}. Reference: {{ticket_numbers}}. Have a great trip! – {{brand_name}}"],
        ],
        'payment_pending' => [
            'label' => 'Payment pending on a held booking',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Complete your booking {{booking_code}} before the fare is released',
                'body' => "Dear {{customer_name}},\n\nYour {{service}} booking for {{trip}} is held but not paid yet. Pay before {{hold_expires}} to keep this fare.\n\nBooking ID: {{booking_code}}\nTravel date: {{travel_date}}\nAmount due: {{amount}}\n\nPay now: {{pay_url}}\n\nIf you have changed your plans, you can ignore this email and the hold will be released automatically.\n\n{{brand_name}}",
            ],
        ],
        'abandoned_search' => [
            'label' => 'Abandoned search (signed-in customers who agreed to offers)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Still thinking about {{trip}}?',
                'body' => "Hello {{customer_name}},\n\nYou were looking at {{service}} options for {{trip}} on {{travel_date}}. Fares and seats change quickly, so here is a one-click way back to your search.\n\nSee fares: {{search_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'promotion' => [
            'label' => 'Promotion / offer (subscribers and customers who agreed to offers)',
            'audience' => 'customer',
            'email' => [
                'subject' => '{{offer_title}}',
                'body' => "Hello {{customer_name}},\n\n{{offer_text}}\n\nCoupon code: {{offer_code}}\n\nBook now: {{manage_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'fare_drop' => [
            'label' => 'Fare alert: price dropped',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Price drop: {{trip}} now {{amount}}',
                'body' => "Hello {{customer_name}},\n\nGood news. The lowest fare for {{trip}} on {{travel_date}} is now {{amount}} (it was {{old_amount}}).\n\nBook now: {{manage_url}}\n\nFares change quickly. To stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'quote_shared' => [
            'label' => 'Quotation shared with a client',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Your travel quote {{quote_code}}: {{trip}}',
                'body' => "Hello {{customer_name}},\n\nThank you for planning your trip with us. Here is the quote you asked for.\n\nTrip: {{trip}}\nQuote: {{quote_code}}\nTotal: {{amount}}\nValid until: {{valid_until}}\n\nView and accept: {{quote_url}}\n\nPrices are confirmed at the time of booking. Reply to this email or call us with any questions.\n\n{{brand_name}}",
            ],
            'sms' => [
                'body' => "{{brand_name}}: your quote {{quote_code}} for {{trip}} is {{amount}}. View and accept: {{quote_url}}",
            ],
            'whatsapp' => [
                'body' => "Hello {{customer_name}}, your quote {{quote_code}} for {{trip}} is {{amount}} (valid until {{valid_until}}). View and accept: {{quote_url}}",
            ],
        ],
        'quote_response' => [
            'label' => 'Client accepted or declined a quote',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Quote {{quote_code}} {{decision}} by {{customer_name}}',
                'body' => "Quote {{quote_code}} ({{trip}}) was {{decision}} by {{customer_name}}.\n\nChosen: {{chosen}}\nTotal: {{amount}}\nPhone: {{customer_phone}}\nMessage: {{customer_message}}\n\nOpen the quote: {{manage_url}}\n\n{{brand_name}}",
            ],
        ],
        'review_request' => [
            'label' => 'Ask for a review after the trip',
            'audience' => 'customer',
            'email' => [
                'subject' => 'How was {{item}}?',
                'body' => "Hello {{customer_name}},\n\nWelcome back! We hope you enjoyed {{item}} (booking {{booking_code}}).\n\nTake a minute to rate it. Your review helps other travellers choose well:\n{{review_url}}\n\nThank you,\n{{brand_name}}",
            ],
        ],
        'wishlist_price_drop' => [
            'label' => 'Price drop on a wishlist item',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Price drop: {{item}} is now {{new_price}}',
                'body' => "Hello {{customer_name}},\n\nGood news: {{item}} from your wishlist is now {{new_price}} (was {{old_price}}). You save {{saving}} per person.\n\nPrices change often. See it here: {{item_url}}\n\n{{brand_name}}",
            ],
        ],
    ],
];
