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
        'cta_url' => 'Customer journeys: tracked link to the right page (the button)',
        'company_name' => 'Customer journeys: the agent\'s company',
        'coupon_line' => 'Customer journeys: "Use code X for 10% off" (or a line without a code)',
        'coupon_code' => 'Customer journeys: the coupon code, if any',
        'personal_note' => 'Customer journeys: the personal "can we help?" paragraph (AI or rules)',
        'offers_list' => 'Customer journeys: live coupon codes and new holidays (digest)',
        'site_url' => 'Customer journeys: the brand\'s website',
        'refund_to' => 'Refunds: where the money goes (your wallet, the card / UPI you paid with, your bank account)',
        'supplier_name' => 'Supplier emails: the supplier\'s name',
        'supplier_ref' => 'Supplier emails: the supplier\'s booking reference / PNR',
        'expected_amount' => 'Supplier emails: amount expected back from the supplier',
        'due_date' => 'Supplier emails: date the supplier refund was due',
        'step' => 'Staff alerts: what just happened (refund started, refund completed, supplier refund received)',
        'amendment_ref' => 'Amendments: our request number, e.g. AMD-270101-0042',
        'amendment_type' => 'Amendments: what was asked (cancel, date change, name correction...)',
        'travellers' => 'Amendments: the travellers it covers',
        'legs' => 'Amendments: the flights or journeys it covers',
        'request_details' => 'Amendments: what the traveller or agent asked for, line by line',
        'quote_lines' => 'Amendments: charges, refund and what to pay, line by line',
        'decide_url' => 'Amendments: link to accept or decline the quote',
        'quote_valid_until' => 'Amendments: until when the quote is held',
        'alert' => 'Amendment staff alerts: what needs a person',
        'handled_by' => 'Staff alerts: who did it',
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
        'manage_booking_link' => [
            'label' => 'Find my booking: link for a guest booking',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Manage your booking {{booking_code}}',
                'body' => "Hello {{customer_name}},\n\nYou asked to manage your {{service}} booking {{booking_code}} ({{trip}}).\n\nOpen this link to see the booking, download your ticket and invoice, or cancel it:\n{{manage_url}}\n\nThe link works once and expires in {{minutes}} minutes. If you did not ask for it, you can ignore this email.\n\nNeed help? Chat with us on our website or email {{support_email}}.\n\n{{brand_name}}",
            ],
        ],
        'manage_booking_sign_in' => [
            'label' => 'Find my booking: booking made from an account',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Manage your booking {{booking_code}} in My Trips',
                'body' => "Hello {{customer_name}},\n\nYou asked to manage your {{service}} booking {{booking_code}} ({{trip}}). It was booked from a {{brand_name}} account, so you can see, download or cancel it in My Trips after you sign in:\n{{manage_url}}\n\nForgot your password? Use Email OTP on the sign-in page.\n\nIf you did not ask for this, you can ignore this email.\n\n{{brand_name}}",
            ],
        ],
        'booking_confirmed' => [
            'label' => 'Booking confirmed (paid)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Booking confirmed: {{booking_code}} · {{trip}}',
                'body' => "Dear {{customer_name}},\n\nThank you for booking with {{brand_name}}. Your {{service}} booking is confirmed.\n\nBooking ID: {{booking_code}}\nTrip: {{trip}}\nTravel date: {{travel_date}}\nAmount paid: {{amount}}\nTicket / reference: {{ticket_numbers}}\n\nYou can download your ticket and invoice from My Trips: {{manage_url}}\n\nNeed help? Chat with us on our website or email {{support_email}}.\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: {{service}} booking {{booking_code}} confirmed for {{travel_date}}. Ref {{ticket_numbers}}. Amount {{amount}}.'],
            'whatsapp' => ['body' => "Hi {{customer_name}}, your {{service}} booking *{{booking_code}}* ({{trip}}) on {{travel_date}} is confirmed. Reference: {{ticket_numbers}}. Amount paid: {{amount}}. – {{brand_name}}"],
        ],
        'booking_cancelled' => [
            'label' => 'Booking cancelled',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Booking cancelled: {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nYour {{service}} booking {{booking_code}} ({{trip}}) has been cancelled.\n\nAny refund due will be processed as per the cancellation policy, and we will email you when it is done.\n\nNeed help? Chat with us on our website or email {{support_email}}.\n\n{{brand_name}}",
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
        'refund_initiated' => [
            'label' => 'Refund started',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Refund started: {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nWe have started a refund of {{refund_amount}} for booking {{booking_code}} ({{trip}}) to {{refund_to}}. We will email you again when it is done. Wallet refunds are instant; bank and card refunds can take 5 to 7 working days after that.\n\nTrack it any time in My Trips: {{manage_url}}\n\n{{brand_name}}",
            ],
            'sms' => ['body' => '{{brand_name}}: refund of {{refund_amount}} for booking {{booking_code}} has been started to {{refund_to}}.'],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, we have started a refund of *{{refund_amount}}* for booking {{booking_code}} to {{refund_to}}. We will message you when it is done. – {{brand_name}}'],
        ],
        'supplier_cancellation' => [
            'label' => 'Supplier: booking cancelled, please refund',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Cancellation and refund request: {{supplier_ref}} ({{booking_code}})',
                'body' => "Dear {{supplier_name}} team,\n\nPlease note the cancellation of the booking below and refund the amount due to our account.\n\nYour reference / PNR: {{supplier_ref}}\nOur booking ID: {{booking_code}}\nService: {{service}}, {{trip}}\nTravel date: {{travel_date}}\nRefund we expect: {{expected_amount}} (before your cancellation charges)\n\nPlease reply with your refund amount and credit note or reference number.\n\nThank you,\n{{brand_name}} accounts\n{{support_email}}",
            ],
        ],
        'supplier_refund_reminder' => [
            'label' => 'Supplier: refund is late (reminder)',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Reminder: refund pending for {{supplier_ref}} ({{booking_code}})',
                'body' => "Dear {{supplier_name}} team,\n\nWe have not yet received the refund for the cancelled booking below, which was due by {{due_date}}.\n\nYour reference / PNR: {{supplier_ref}}\nOur booking ID: {{booking_code}}\nRefund we expect: {{expected_amount}}\n\nPlease process it or reply with its status and reference number.\n\nThank you,\n{{brand_name}} accounts\n{{support_email}}",
            ],
        ],
        'amendment_received' => [
            'label' => 'Amendment: we have your request',
            'audience' => 'customer',
            'email' => [
                'subject' => 'We have your request {{amendment_ref}} for booking {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nWe have your request to {{amendment_type}} on booking {{booking_code}} ({{trip}}).\n\nRequest number: {{amendment_ref}}\nTravellers: {{travellers}}\n{{request_details}}\n\nWe are checking it with the airline or supplier now. Nothing is changed or charged until you accept the charges we send you.\n\nTrack it in My Trips: {{decide_url}}\n\n{{brand_name}}",
            ],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, we have your request {{amendment_ref}} ({{amendment_type}}) for booking *{{booking_code}}*. We are checking it with the supplier and will send you the charges before changing anything. – {{brand_name}}'],
        ],
        'amendment_quote' => [
            'label' => 'Amendment: charges to accept',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Charges for your request {{amendment_ref}} ({{booking_code}}): please accept or decline',
                'body' => "Dear {{customer_name}},\n\nThe airline or supplier has replied to your request to {{amendment_type}} on booking {{booking_code}} ({{trip}}).\n\nTravellers: {{travellers}}\n\n{{quote_lines}}\n\nAccept or decline here: {{decide_url}}\nThe charges are held until {{quote_valid_until}}; airlines can change them after that.\n\n{{brand_name}}",
            ],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, the charges for your request {{amendment_ref}} on booking *{{booking_code}}* are ready. {{quote_lines}} Accept or decline in My Trips: {{decide_url}} – {{brand_name}}'],
        ],
        'amendment_completed' => [
            'label' => 'Amendment: done',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Done: {{amendment_type}} on booking {{booking_code}} ({{amendment_ref}})',
                'body' => "Dear {{customer_name}},\n\nYour request {{amendment_ref}} to {{amendment_type}} on booking {{booking_code}} ({{trip}}) is done.\n\nTravellers: {{travellers}}\n{{quote_lines}}\n\nYour updated booking is in My Trips: {{decide_url}}\n\n{{brand_name}}",
            ],
            'whatsapp' => ['body' => 'Hi {{customer_name}}, your request {{amendment_ref}} ({{amendment_type}}) on booking *{{booking_code}}* is done. Details are in My Trips. – {{brand_name}}'],
        ],
        'amendment_rejected' => [
            'label' => 'Amendment: not possible',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Your request {{amendment_ref}} on booking {{booking_code}} could not be done',
                'body' => "Dear {{customer_name}},\n\nWe could not {{amendment_type}} on booking {{booking_code}} ({{trip}}).\n\nReason: {{reason}}\n\nYour booking stays as it was and nothing was charged. Reply to this email or chat with us on our website if you need another option.\n\n{{brand_name}}",
            ],
        ],
        'amendment_supplier_request' => [
            'label' => 'Supplier: amendment request',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Amendment request {{amendment_ref}}: {{amendment_type}} for {{supplier_ref}}',
                'body' => "Dear {{supplier_name}} team,\n\nPlease {{amendment_type}} on the booking below and reply with your charges and refund (or the new ticket) before you process it, unless it is free.\n\nYour reference / PNR: {{supplier_ref}}\nOur booking ID: {{booking_code}}\nOur request number: {{amendment_ref}}\nService: {{service}}, {{trip}}\nTravel date: {{travel_date}}\nTravellers: {{travellers}}\nFlights / journeys: {{legs}}\n{{request_details}}\n\nPlease keep {{amendment_ref}} in the subject when you reply.\n\nThank you,\n{{brand_name}} amendments desk\n{{support_email}}",
            ],
        ],
        'amendment_supplier_reminder' => [
            'label' => 'Supplier: amendment reminder',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Reminder: amendment {{amendment_ref}} for {{supplier_ref}} is waiting for your reply',
                'body' => "Dear {{supplier_name}} team,\n\nWe are still waiting for your reply on the amendment below. Our customer is waiting for the charges.\n\nYour reference / PNR: {{supplier_ref}}\nOur request number: {{amendment_ref}}\nWhat we asked: {{amendment_type}}\nTravellers: {{travellers}}\n{{request_details}}\n\nPlease reply with your charges and refund, or the status.\n\nThank you,\n{{brand_name}} amendments desk\n{{support_email}}",
            ],
        ],
        'amendment_staff_alert' => [
            'label' => 'Staff alert: amendment needs a person',
            'audience' => 'staff',
            'email' => [
                'subject' => 'Amendment {{amendment_ref}} ({{booking_code}}): {{alert}}',
                'body' => "{{alert}}\n\nRequest: {{amendment_ref}}, {{amendment_type}}\nBooking: {{booking_code}} ({{service}}, {{trip}}), travels {{travel_date}}\nTravellers: {{travellers}}\n{{request_details}}\n\nOpen the Amendment desk in the portal to act on it.",
            ],
        ],
        'staff_money_step' => [
            'label' => 'Staff alert: money moved on a booking',
            'audience' => 'staff',
            'email' => [
                'subject' => '{{step}}: {{booking_code}}',
                'body' => "{{step}} on booking {{booking_code}} ({{service}}, {{trip}}).\n\nAmount: {{refund_amount}}\nTo / from: {{refund_to}}\nDone by: {{handled_by}}\nSupplier: {{supplier_name}} {{supplier_ref}}\n\nOpen Booking accounts in the portal for the full activity and money record.",
            ],
        ],
        'booking_failed' => [
            'label' => 'Booking could not be completed',
            'audience' => 'customer',
            'email' => [
                'subject' => 'We could not complete booking {{booking_code}}',
                'body' => "Dear {{customer_name}},\n\nWe could not complete your {{service}} booking {{booking_code}} ({{trip}}). If any amount was taken, our team is already looking at it and will confirm the booking or refund you in full.\n\nNeed help? Chat with us on our website or email {{support_email}}.\n\n{{brand_name}}",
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
        // Customer journeys (Admin → Customer journeys). The first line with
        // a link becomes the button; keep "Label: {{cta_url}}" short.
        'engage_welcome_customer' => [
            'label' => 'Journey: welcome (traveller)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Welcome to {{brand_name}}, {{customer_name}}',
                'body' => "Hello {{customer_name}},\n\nWelcome to {{brand_name}}! Your free account is ready.\n\nWith it you can book flights, hotels, buses, holidays and visas in one place, keep all your tickets in My Trips, pay from your wallet and get refunds straight back to it.\n\nStart exploring: {{cta_url}}\n\nTip: save your travellers once and checkout takes seconds next time.\n\nQuestions? Just reply to this email.\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_welcome_agent' => [
            'label' => 'Journey: welcome (travel agent)',
            'audience' => 'agent',
            'email' => [
                'subject' => 'Your {{brand_name}} partner account is ready',
                'body' => "Hello {{customer_name}},\n\nWelcome to {{brand_name}}! The partner account for {{company_name}} is ready and you can sign in now.\n\nTo start booking, finish your business verification: upload your PAN and an ID proof (GST certificate if you have one). We usually check them within one working day.\n\nOpen my account: {{cta_url}}\n\nOnce verified you get live B2B fares, commission on every booking, a wallet for instant ticketing and your own markup.\n\nOur partner desk is here to help: {{support_email}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_services_customer' => [
            'label' => 'Journey: our services and benefits (traveller)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Everything you can book with {{brand_name}}',
                'body' => "Hello {{customer_name}},\n\nHere is what your {{brand_name}} account does for you:\n\nFlights: Domestic and international fares, seat and meal choice\nHotels: Stays worldwide with free-cancellation options\nHolidays: Ready packages and custom trips with one price\nBuses and cabs: Seat maps and doorstep pickups\nVisa and insurance: Apply and cover your trip online\n\nWhy book with us: secure payments, instant e-tickets, easy cancellations with refunds to your wallet, and real people when you need help.\n\nSee holiday ideas: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_services_agent' => [
            'label' => 'Journey: our services and benefits (travel agent)',
            'audience' => 'agent',
            'email' => [
                'subject' => 'How {{company_name}} earns more with {{brand_name}}',
                'body' => "Hello {{customer_name}},\n\nA quick tour of your partner tools:\n\nFares: Live B2B fares on flights, hotels, buses, cabs and holidays\nCommission: Earned on every booking, with a monthly statement\nWallet: Top up once, ticket instantly, refunds come straight back\nYour markup: Add your own margin per service\nQuotes: Send branded quotations your clients can accept online\nWhite-label: Your own website and app under your brand\n\nGo to my dashboard: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_agent_verify' => [
            'label' => 'Journey: finish business verification (agent)',
            'audience' => 'agent',
            'email' => [
                'subject' => 'One step left to start booking, {{customer_name}}',
                'body' => "Hello {{customer_name}},\n\nYour {{brand_name}} partner account for {{company_name}} is waiting for its documents. Upload your PAN and an ID proof and we will verify them, usually within one working day. Then you can book and earn commission right away.\n\nUpload documents: {{cta_url}}\n\nStuck on something? Reply to this email and we will help.\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_first_offer' => [
            'label' => 'Journey: first-booking offer',
            'audience' => 'customer',
            'email' => [
                'subject' => 'A little something for your first trip, {{customer_name}}',
                'body' => "Hello {{customer_name}},\n\nThanks for joining {{brand_name}}. {{coupon_line}}\n\nFind your fare: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_need_help' => [
            'label' => 'Journey: not using it? facing a problem?',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Is anything stopping you, {{customer_name}}?',
                'body' => "Hello {{customer_name}},\n\nWe noticed you have not made a booking with {{brand_name}} yet. Is anything getting in the way? A payment that did not go through, a fare you could not find, a question about cancellations?\n\nJust reply to this email and tell us. A real person from our team will get back to you, usually the same day.\n\nGet help: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_checkin' => [
            'label' => 'Journey: can we help you book? (personal, AI)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'Can we help you plan your next trip, {{customer_name}}?',
                'body' => "Hello {{customer_name}},\n\n{{personal_note}}\n\nPlan my trip: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_win_back' => [
            'label' => 'Journey: we miss you (win-back offer)',
            'audience' => 'customer',
            'email' => [
                'subject' => 'We miss you, {{customer_name}}',
                'body' => "Hello {{customer_name}},\n\nIt has been a while since your last visit to {{brand_name}}. {{coupon_line}}\n\nSee today's fares: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_digest' => [
            'label' => 'Journey: deals digest',
            'audience' => 'customer',
            'email' => [
                'subject' => 'This week at {{brand_name}}: codes and new trips',
                'body' => "Hello {{customer_name}},\n\nHere is what is new for you:\n\n{{offers_list}}\n\nSee all deals: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
        'engage_announcement' => [
            'label' => 'Journey: announcement (new coupon, new service, offer)',
            'audience' => 'customer',
            'email' => [
                'subject' => '{{offer_title}}',
                'body' => "Hello {{customer_name}},\n\n{{offer_text}}\n\n{{coupon_line}}\n\n{{cta_label}}: {{cta_url}}\n\nTo stop these emails: {{unsubscribe_url}}\n\n{{brand_name}}",
            ],
        ],
    ],
];
