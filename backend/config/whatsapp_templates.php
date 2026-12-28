<?php

/*
|--------------------------------------------------------------------------
| WhatsApp message templates (Meta / WhatsApp Cloud API)
|--------------------------------------------------------------------------
| WhatsApp only lets a business start a chat, or write after the customer's
| last message is 24 hours old, with a template Meta has approved. This is
| the one list of those templates. It is used three ways:
|
|  1. `php artisan whatsapp:templates export` writes what goes to Meta.
|  2. `php artisan whatsapp:templates submit --gateway=ID` sends them to the
|     business account for approval (only after the owner says yes).
|  3. When a booking event fires, the WhatsApp text in Admin settings →
|     Messages starts as the body below, and the values are sent in the
|     order the {{placeholders}} appear in it.
|
| Rules Meta checks (a template that breaks them is rejected):
|  - name: lower case letters, digits and _ only; unique per language.
|  - body: up to 1024 characters; may not start or end with a placeholder;
|    no two placeholders side by side; not too many placeholders for its
|    length. Each placeholder needs an example.
|  - category: UTILITY (about something the customer did or bought),
|    MARKETING (offers; only to people who agreed), AUTHENTICATION (codes).
|  - buttons: up to 3 quick replies and up to 2 links. A link may end with
|    one placeholder ({{url_suffix}}) filled per message. "Get my ticket here"
|    makes the bot send the ticket PDF into the chat (WhatsAppBot::sendTicket).
|
| {{placeholders}} are the same names as config/notification_templates.php.
| Each tenant's own business account gets the same names; brand_name and
| the site address are filled per tenant, so one list serves every
| white-label website.
*/

return [
    // Version suffix for every name: raise it after changing a body that
    // Meta already approved (an approved template's text can't be edited
    // freely; a new name goes through approval again).
    'version' => 'v1',
    'language' => 'en',

    'examples' => [
        'customer_name' => 'Priya',
        'booking_code' => 'FMTFL27011201',
        'service' => 'flight',
        'trip' => 'Chennai to Dubai',
        'travel_date' => '12 Jan 2027',
        'amount' => 'INR 18,450.00',
        'refund_amount' => 'INR 16,200.00',
        'ticket_numbers' => 'PNR X7K2LM',
        'reason' => 'the airline did not confirm the seat',
        'brand_name' => 'FyndMyTrip',
        'support_phone' => '+91 90000 00000',
        'hold_expires' => '12 Jan 2027, 6:30 PM',
        'old_amount' => 'INR 9,800',
        'offer_title' => 'Flat 10% off on Dubai holidays',
        'offer_code' => 'DUBAI10',
        'otp' => '482913',
        'new_travel_date' => '15 Jan 2027',
        'fee_amount' => 'INR 1,500.00',
        'refund_days' => '5 to 7 working days',
        'visa_country' => 'United Arab Emirates',
        'expected_date' => '20 Jan 2027',
        'policy_number' => 'POL-8841230',
        'cover_dates' => '12 Jan 2027 to 20 Jan 2027',
        'enquiry_ref' => 'ENQ-2041',
        'quote_code' => 'Q-000418',
        'url_suffix' => 'my-trips',
        'offer_details' => 'Valid on bookings made before 31 January for travel until 30 June.',
        'offer_url' => 'https://fyndmytrip.com/holidays',
        'document_name' => 'e-ticket',
        'wallet_amount' => 'INR 500.00',
        'wallet_balance' => 'INR 1,250.00',
        'wallet_reason' => 'refund for booking FMTFL27011201',
        'brochure_title' => 'Dubai holiday packages 2027',
        'driver_name' => 'Ravi Kumar',
        'driver_phone' => '+91 98765 43210',
        'vehicle_number' => 'TN 09 AB 1234',
        'new_timing' => 'departs 07:40, arrives 10:15',
    ],

    'templates' => [
        // ---- Search and enquiry -------------------------------------------
        'enquiry_received' => [
            'event' => 'enquiry_received',
            'category' => 'UTILITY',
            'stage' => 'Search and enquiry',
            'when' => 'A customer asks for a holiday, visa or custom quote on the website or app',
            'body' => "Hi {{customer_name}}, thank you for your {{service}} enquiry about {{trip}}. Your reference is {{enquiry_ref}}. A {{brand_name}} travel expert will message you here shortly.\n\nReply to this message any time to chat with us.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an expert'],
            ],
        ],
        'quote_shared' => [
            'event' => 'quote_shared',
            'category' => 'UTILITY',
            'stage' => 'Search and enquiry',
            'when' => 'An agent sends a quotation to a client',
            'body' => "Hi {{customer_name}}, your {{brand_name}} quotation {{quote_code}} for {{trip}} is ready. Total: {{amount}}.\n\nTap below to view it and accept or ask for changes.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View quotation', 'url_placeholder' => 'quote_url'],
            ],
        ],
        'abandoned_search' => [
            'event' => 'abandoned_search',
            'category' => 'MARKETING',
            'stage' => 'Search and enquiry',
            'when' => 'A signed-in customer who agreed to offers searched but did not book (only if they opted in to WhatsApp offers)',
            'body' => "Hi {{customer_name}}, still planning your trip to {{trip}}? Fares change often, so we kept your search ready on {{brand_name}}.\n\nTap below to see today's prices.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'See prices', 'url_placeholder' => 'search_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Stop offers'],
            ],
        ],
        'fare_drop' => [
            'event' => 'fare_drop',
            'category' => 'MARKETING',
            'stage' => 'Search and enquiry',
            'when' => 'The fare on a route the customer is watching goes down',
            'body' => "Hi {{customer_name}}, good news: the fare for {{trip}} on {{travel_date}} is now {{amount}}, down from {{old_amount}}.\n\nTap below to book before it changes.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Book now', 'url_placeholder' => 'search_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Stop offers'],
            ],
        ],

        // ---- Booking and payment ------------------------------------------
        'payment_pending' => [
            'event' => 'payment_pending',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'A booking is held but not paid yet',
            'body' => "Hi {{customer_name}}, your {{service}} booking {{booking_code}} for {{trip}} on {{travel_date}} is held but not paid yet. The amount due is {{amount}}.\n\nPlease complete the payment before {{hold_expires}} to keep this fare. After that, the seats or rooms may be released.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Pay now', 'url_placeholder' => 'pay_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],
        'payment_received' => [
            'event' => 'payment_received',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'Payment succeeded but the ticket or voucher is not issued in the same minute',
            'body' => "Hi {{customer_name}}, we have received your payment of {{amount}} for booking {{booking_code}} ({{trip}}). We are confirming it with the {{service}} provider now.\n\nYou will get your ticket or voucher here as soon as it is issued.",
        ],
        'payment_failed' => [
            'event' => 'payment_failed',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'A payment attempt fails',
            'body' => "Hi {{customer_name}}, your payment of {{amount}} for booking {{booking_code}} ({{trip}}) did not go through. If any money left your account, your bank returns it automatically.\n\nYou can try again with the button below.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Try again', 'url_placeholder' => 'pay_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],
        'booking_confirmed' => [
            'event' => 'booking_confirmed',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'Ticket, voucher or policy is issued (holidays and visas: booking confirmed)',
            'body' => "Hi {{customer_name}}, great news! Your {{service}} booking {{booking_code}} is confirmed.\n\nTrip: {{trip}}\nDate: {{travel_date}}\nReference: {{ticket_numbers}}\nAmount paid: {{amount}}\n\nThank you for choosing {{brand_name}}. Your ticket, voucher and invoice are ready in My Trips, and you can reply to this message any time if you need help.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Get my ticket here'],
            ],
        ],
        // Sent on its own right after the confirmation (and after a change or
        // a visa approval) with the ticket, voucher, policy or visa PDF as the
        // message's file: the customer downloads it straight from the chat.
        'document_ready' => [
            'event' => 'document_ready',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'Right after the confirmation: the ticket, voucher, policy or visa as a PDF to download',
            'header' => 'DOCUMENT',
            'body' => "Hi {{customer_name}}, your {{document_name}} for booking {{booking_code}} is attached to this message as a PDF.\n\nPlease keep it handy for your trip. It is also saved in My Trips, along with your invoice.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],
        'wallet_credited' => [
            'event' => 'wallet_credited',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'Money is added to the customer\'s or agent\'s wallet (refund, top-up, cashback)',
            'body' => "Hi {{customer_name}}, {{wallet_amount}} has been added to your {{brand_name}} wallet for the {{wallet_reason}}.\n\nYour wallet balance is now {{wallet_balance}}. You can use it on your next booking.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Check my wallet', 'url_placeholder' => 'wallet_url'],
            ],
        ],
        'booking_failed' => [
            'event' => 'booking_failed',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'Paid booking could not be confirmed by the supplier',
            'body' => "Hi {{customer_name}}, we could not complete your {{service}} booking {{booking_code}} ({{trip}}). Our team is already on it and will either confirm it or refund you in full.\n\nReply here if you have any questions.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],
        'insurance_policy_issued' => [
            'event' => 'insurance_policy_issued',
            'category' => 'UTILITY',
            'stage' => 'Booking and payment',
            'when' => 'A travel insurance policy is issued',
            'body' => "Hi {{customer_name}}, your travel insurance for {{trip}} is issued. Policy number: {{policy_number}}. Cover: {{cover_dates}}.\n\nThe policy document is in My Trips. Keep it handy while you travel.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View policy', 'url_placeholder' => 'manage_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Get my ticket here'],
            ],
        ],

        // ---- Before the trip ---------------------------------------------
        'web_checkin_reminder' => [
            'event' => 'web_checkin_reminder',
            'category' => 'UTILITY',
            'stage' => 'Before the trip',
            'when' => 'About 24 to 48 hours before a flight, when the airline opens web check-in',
            'body' => "Hi {{customer_name}}, web check-in for your flight {{trip}} on {{travel_date}} is now open. Your reference is {{ticket_numbers}}.\n\nCheck in early to choose your seat.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
            ],
        ],
        'trip_reminder' => [
            'event' => 'trip_reminder',
            'category' => 'UTILITY',
            'stage' => 'Before the trip',
            'when' => 'The day before travel',
            'body' => "Hi {{customer_name}}, this is a reminder that your {{service}} booking {{booking_code}} for {{trip}} is on {{travel_date}}. Your reference is {{ticket_numbers}}.\n\nPlease carry a government photo ID and keep this message handy. Have a great trip!",
        ],

        'cab_driver_assigned' => [
            'event' => 'cab_driver_assigned',
            'category' => 'UTILITY',
            'stage' => 'Before the trip',
            'when' => 'Staff add the driver and car for a cab booking',
            'body' => "Hi {{customer_name}}, your cab for booking {{booking_code}} on {{travel_date}} is assigned. Driver: {{driver_name}}, phone {{driver_phone}}. Car number: {{vehicle_number}}.\n\nThe driver will call you before pickup.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
            ],
        ],

        // ---- Changes --------------------------------------------------------
        'booking_change_requested' => [
            'event' => 'booking_change_requested',
            'category' => 'UTILITY',
            'stage' => 'Changes',
            'when' => 'The customer or an agent asks to change a booking',
            'body' => "Hi {{customer_name}}, we have your request to change booking {{booking_code}} ({{trip}}). Our team is checking options and any fare difference with the {{service}} provider.\n\nWe will update you here.",
        ],
        'flight_schedule_changed' => [
            'event' => 'flight_schedule_changed',
            'category' => 'UTILITY',
            'stage' => 'Changes',
            'when' => 'The airline changes the time of a booked flight',
            'body' => "Hi {{customer_name}}, the airline has changed the time of your flight {{trip}} on {{travel_date}} (booking {{booking_code}}). New timing: {{new_timing}}.\n\nIf the new time does not suit you, reply here and we will help you change or cancel.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an expert'],
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
            ],
        ],
        'booking_changed' => [
            'event' => 'booking_changed',
            'category' => 'UTILITY',
            'stage' => 'Changes',
            'when' => 'A reschedule or reissue is done',
            'body' => "Hi {{customer_name}}, your booking {{booking_code}} has been changed. New travel date: {{new_travel_date}}. Reference: {{ticket_numbers}}. Change fee: {{fee_amount}}.\n\nThe updated ticket is in My Trips.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View my trip', 'url_placeholder' => 'manage_url'],
                ['type' => 'QUICK_REPLY', 'text' => 'Get my ticket here'],
            ],
        ],

        // ---- Cancellation and refund --------------------------------------
        'booking_cancelled' => [
            'event' => 'booking_cancelled',
            'category' => 'UTILITY',
            'stage' => 'Cancellation and refund',
            'when' => 'A booking is cancelled',
            'body' => "Hi {{customer_name}}, your {{service}} booking {{booking_code}} ({{trip}}) has been cancelled.\n\nAny refund due will follow as per the cancellation policy, and we will update you here.",
        ],
        'refund_initiated' => [
            'event' => 'refund_initiated',
            'category' => 'UTILITY',
            'stage' => 'Cancellation and refund',
            'when' => 'A refund is started',
            'body' => "Hi {{customer_name}}, we have started a refund of {{refund_amount}} for booking {{booking_code}}. It usually reaches you in {{refund_days}}.\n\nWe will message you when it is done.",
        ],
        'refund_completed' => [
            'event' => 'refund_completed',
            'category' => 'UTILITY',
            'stage' => 'Cancellation and refund',
            'when' => 'The refund is sent',
            'body' => "Hi {{customer_name}}, we have refunded {{refund_amount}} for booking {{booking_code}}. Bank and card refunds can take 5 to 7 working days to show.\n\nThank you for your patience.",
        ],

        // ---- Visa -----------------------------------------------------------
        'visa_documents_needed' => [
            'event' => 'visa_documents_needed',
            'category' => 'UTILITY',
            'stage' => 'Visa',
            'when' => 'Visa desk needs documents from the customer',
            'body' => "Hi {{customer_name}}, to file your {{visa_country}} visa (booking {{booking_code}}) we need a few documents from you: {{reason}}.\n\nYou can send them as photos or PDFs in this chat.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],
        'visa_submitted' => [
            'event' => 'visa_submitted',
            'category' => 'UTILITY',
            'stage' => 'Visa',
            'when' => 'Application is filed with the embassy or e-visa portal',
            'body' => "Hi {{customer_name}}, your {{visa_country}} visa application (booking {{booking_code}}) has been submitted. The decision is expected by {{expected_date}}.\n\nWe will message you as soon as we hear back.",
        ],
        'visa_approved' => [
            'event' => 'visa_approved',
            'category' => 'UTILITY',
            'stage' => 'Visa',
            'when' => 'The visa is granted',
            'body' => "Hi {{customer_name}}, good news: your {{visa_country}} visa (booking {{booking_code}}) is approved.\n\nThe visa copy is in My Trips. Please check your name and passport number on it.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'View visa', 'url_placeholder' => 'manage_url'],
            ],
        ],
        'visa_rejected' => [
            'event' => 'visa_rejected',
            'category' => 'UTILITY',
            'stage' => 'Visa',
            'when' => 'The embassy refuses the visa',
            'body' => "Hi {{customer_name}}, we are sorry: the embassy did not grant your {{visa_country}} visa (booking {{booking_code}}).\n\nOur visa expert will call you to explain the next steps.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Talk to an agent'],
            ],
        ],

        // ---- After the trip, offers, sign-in -------------------------------
        'review_request' => [
            'event' => 'review_request',
            'category' => 'MARKETING',
            'stage' => 'After the trip',
            'when' => 'After the trip (only to people who agreed to messages)',
            'body' => "Hi {{customer_name}}, we hope you enjoyed {{trip}}. Could you rate your {{brand_name}} booking? It takes a minute and helps other travellers.\n\nThank you!",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Rate my trip', 'url_placeholder' => 'manage_url'],
            ],
        ],
        'promotion' => [
            'event' => 'promotion',
            'category' => 'MARKETING',
            'stage' => 'After the trip',
            'when' => 'Offers, only to people who opted in to WhatsApp offers',
            'body' => "Hi {{customer_name}}, {{offer_title}}. Use code {{offer_code}} when you book on {{brand_name}}.\n\nReply STOP to stop offers.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Stop offers'],
            ],
        ],
        // Broadcast with a picture: the flyer is chosen per broadcast; buttons open the
        // offer page, call the business (WHATSAPP_CALL_NUMBER) or stop offers.
        'offer_flyer' => [
            'event' => 'offer_flyer',
            'category' => 'MARKETING',
            'stage' => 'After the trip',
            'when' => 'Offers with a picture (flyer), only to people who opted in to WhatsApp offers',
            'header' => 'IMAGE',
            'body' => "Hi {{customer_name}}, here is a new offer for you from {{brand_name}}.\n\n{{offer_title}}. Details: {{offer_details}}\n\nUse the voucher code {{offer_code}} when you book on our website or app. Tap Book now to see the offer, or reply STOP to stop offers.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Book now', 'url_placeholder' => 'offer_url'],
                ['type' => 'PHONE_NUMBER', 'text' => 'Call us'],
                ['type' => 'QUICK_REPLY', 'text' => 'Stop offers'],
            ],
        ],
        // Broadcast with a PDF (brochure, price list, itinerary): the file is
        // chosen per broadcast and the customer downloads it from the chat.
        'offer_brochure' => [
            'event' => 'offer_brochure',
            'category' => 'MARKETING',
            'stage' => 'After the trip',
            'when' => 'Offers with a PDF brochure to download, only to people who opted in to WhatsApp offers',
            'header' => 'DOCUMENT',
            'body' => "Hi {{customer_name}}, here is our {{brochure_title}} brochure from {{brand_name}}, attached as a PDF.\n\n{{offer_details}}\n\nTap Book now to see the offers, or reply STOP to stop offers.",
            'buttons' => [
                ['type' => 'URL', 'text' => 'Book now', 'url_placeholder' => 'offer_url'],
                ['type' => 'PHONE_NUMBER', 'text' => 'Call us'],
                ['type' => 'QUICK_REPLY', 'text' => 'Stop offers'],
            ],
        ],
        'login_otp' => [
            'event' => 'login_otp',
            'category' => 'AUTHENTICATION',
            'stage' => 'Sign-in',
            'when' => 'Sign-in with a one-time code',
            // Meta writes the text of authentication templates itself; only
            // the code is sent, and the button copies it.
            'body' => '{{otp}} is your verification code.',
            'authentication' => ['add_security_recommendation' => true, 'code_expiration_minutes' => 10],
            'buttons' => [
                ['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code'],
            ],
        ],

        // ---- Chat ---------------------------------------------------------
        'agent_followup' => [
            'event' => 'agent_followup',
            'category' => 'UTILITY',
            'stage' => 'Chat',
            'when' => 'An agent needs to reply after the 24-hour chat window has closed',
            'body' => "Hi {{customer_name}}, this is {{brand_name}} about your request {{booking_code}}. We have an update for you.\n\nPlease reply to this message to continue the chat.",
            'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'Continue chat'],
            ],
        ],
    ],
];
