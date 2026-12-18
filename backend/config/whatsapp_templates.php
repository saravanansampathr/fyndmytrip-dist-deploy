<?php

/*
|--------------------------------------------------------------------------
| WhatsApp message templates (Meta-approved) for every automated message
|--------------------------------------------------------------------------
|
| One entry per platform event (the keys match config/notification_templates
| events). `php artisan whatsapp:templates submit` creates them in your
| WhatsApp Business Account through the Cloud API, and the sender fills the
| {{1}}, {{2}}… body values from `params` (booking/user values by name) in
| exactly this order, so the text Meta approved and the values always line
| up whatever an admin edits in Admin settings → Messages.
|
| Category rules (Meta):
|  - UTILITY: about something the person already did or asked for (account,
|    booking, payment, refund, ticket, support request). No offers, no
|    coupons, no "book now" wording, or Meta re-files it as MARKETING.
|  - MARKETING: offers, price drops, reminders to come back, reviews. Sent
|    only to people who agreed to offers (users.marketing_consent) and who
|    have not replied STOP.
|  - AUTHENTICATION: one-time passcodes only, Meta's fixed wording.
|
| Body rules followed here: no variable at the very start or end, no two
| variables side by side, enough fixed words around them, every variable
| has an example, a footer without variables, at most one URL button whose
| fixed part is your own domain.
|
| `brand` is the {{n}} value for the brand: FyndMyTrip on fyndmytrip.com,
| the partner's own name on a white-label site (a partner with its own
| WhatsApp number submits these same templates to its own account).
*/

return [
    // Graph API version used for sends and template management.
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),

    // Template language submitted to Meta and used on every send.
    'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'),

    // Fixed start of every button link (see WhatsAppLink). Defaults to
    // APP_URL/api/wa, e.g. https://api.fyndmytrip.com/api/wa.
    'link_base' => env('WHATSAPP_LINK_BASE'),

    // Every template name starts with this, so ours never collide with
    // templates someone made by hand in WhatsApp Manager.
    'prefix' => 'fmt_',

    'templates' => [

        /* ---------------- Accounts ---------------- */

        'account_welcome' => [
            'label' => 'Account created (traveller sign-up)',
            'category' => 'UTILITY',
            'header' => 'Your account is ready',
            'body' => "Hi {{1}}, your {{2}} account has been created with this mobile number.\n\nSign in any time to see your bookings, e-tickets, invoices and refunds in one place.\n\nIf you did not create this account, please write to us at {{3}} right away.",
            'params' => ['customer_name', 'brand_name', 'support_email'],
            'example' => ['Priya', 'FyndMyTrip', 'care@fyndmytrip.com'],
            'button' => ['text' => 'Open my account', 'path_param' => 'account_path', 'example' => 'my-trips'],
        ],

        'agent_application_received' => [
            'label' => 'Agent / partner application received',
            'category' => 'UTILITY',
            'header' => 'Application received',
            'body' => "Hi {{1}}, we have received the partner application for {{2}} on {{3}}.\n\nOur team checks the business documents within 1 working day. You will get a message here as soon as the account is approved.",
            'params' => ['customer_name', 'company_name', 'brand_name'],
            'example' => ['Ravi', 'Sri Balaji Travels', 'FyndMyTrip'],
        ],

        'agent_application_approved' => [
            'label' => 'Agent / partner account approved',
            'category' => 'UTILITY',
            'header' => 'Partner account approved',
            'body' => "Hi {{1}}, the partner account for {{2}} on {{3}} is approved.\n\nSign in with {{4}} and the password you chose when you applied. You can now search, book and issue tickets for your customers.",
            'params' => ['customer_name', 'company_name', 'brand_name', 'login_email'],
            'example' => ['Ravi', 'Sri Balaji Travels', 'FyndMyTrip', 'ravi@sribalaji.in'],
            'button' => ['text' => 'Sign in', 'path_param' => 'login_path', 'example' => 'login'],
        ],

        'agent_application_rejected' => [
            'label' => 'Agent / partner application not approved',
            'category' => 'UTILITY',
            'header' => 'Application update',
            'body' => "Hi {{1}}, we could not approve the partner application for {{2}} on {{3}}.\n\nReason: {{4}}\n\nPlease sign in and send the corrected details and documents, or apply again.",
            'params' => ['customer_name', 'company_name', 'brand_name', 'reason'],
            'example' => ['Ravi', 'Sri Balaji Travels', 'FyndMyTrip', 'GST certificate is not readable'],
        ],

        'login_otp' => [
            'label' => 'Sign-in / verification code (OTP)',
            'category' => 'AUTHENTICATION',
            // Meta writes the text itself: "<code> is your verification
            // code. For your security, do not share this code."
            'otp_expiry_minutes' => 10,
            'params' => ['otp'],
            'example' => ['482913'],
        ],

        /* ---------------- Bookings ---------------- */

        'payment_pending' => [
            'label' => 'Payment pending on a held booking',
            'category' => 'UTILITY',
            'header' => 'Payment due for your booking',
            'body' => "Hi {{1}}, your {{2}} booking {{3}} for {{4}} is on hold.\n\nAmount due: {{5}}\nPay before: {{6}}\n\nAfter this time the hold is released and the fare may change.",
            'params' => ['customer_name', 'service', 'booking_code', 'trip', 'amount', 'hold_expires'],
            'example' => ['Priya', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi', 'INR 6,240.00', '15 Dec 2026, 6:30 PM'],
            'button' => ['text' => 'Pay now', 'path_param' => 'manage_path', 'example' => 'my-trips'],
        ],

        'booking_received' => [
            'label' => 'Payment received, ticket being issued',
            'category' => 'UTILITY',
            'header' => 'Payment received',
            'body' => "Hi {{1}}, we have received {{2}} for your {{3}} booking {{4}} ({{5}}).\n\nYour ticket is being issued now. You will get the confirmation with the PNR / reference number here shortly.",
            'params' => ['customer_name', 'amount', 'service', 'booking_code', 'trip'],
            'example' => ['Priya', 'INR 6,240.00', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi'],
        ],

        'booking_confirmed' => [
            'label' => 'Booking confirmed / ticket issued',
            'category' => 'UTILITY',
            'header' => 'Booking confirmed',
            'body' => "Hi {{1}}, your {{2}} booking {{3}} is confirmed.\n\nTrip: {{4}}\nTravel date: {{5}}\nPNR / reference: {{6}}\nAmount paid: {{7}}\n\nYour e-ticket and invoice are in My Trips. Have a great trip!",
            'params' => ['customer_name', 'service', 'booking_code', 'trip', 'travel_date', 'ticket_numbers', 'amount'],
            'example' => ['Priya', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi', '20 Dec 2026', 'AB12CD', 'INR 6,240.00'],
            'button' => ['text' => 'View booking', 'path_param' => 'manage_path', 'example' => 'my-trips'],
        ],

        'booking_failed' => [
            'label' => 'Booking could not be completed (money taken)',
            'category' => 'UTILITY',
            'header' => 'Booking not completed',
            'body' => "Hi {{1}}, we could not complete your {{2}} booking {{3}} ({{4}}).\n\nThe amount you paid is safe. Our team will either confirm the booking or refund you in full, and will update you here.\n\nFor help, call {{5}} and quote your booking ID.",
            'params' => ['customer_name', 'service', 'booking_code', 'trip', 'support_phone'],
            'example' => ['Priya', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi', '+91 44 4000 0000'],
        ],

        'booking_cancelled' => [
            'label' => 'Booking cancelled',
            'category' => 'UTILITY',
            'header' => 'Booking cancelled',
            'body' => "Hi {{1}}, your {{2}} booking {{3}} ({{4}}) has been cancelled.\n\nAny refund due is processed as per the cancellation policy. We will message you when it is on its way.",
            'params' => ['customer_name', 'service', 'booking_code', 'trip'],
            'example' => ['Priya', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi'],
        ],

        'trip_reminder' => [
            'label' => 'Trip reminder (day before travel)',
            'category' => 'UTILITY',
            'header' => 'Your trip is tomorrow',
            'body' => "Hi {{1}}, a reminder that your {{2}} booking {{3}} ({{4}}) is on {{5}}.\n\nPNR / reference: {{6}}\n\nPlease carry a government photo ID. For flights, reach the airport 2 hours early (3 hours for international).",
            'params' => ['customer_name', 'service', 'booking_code', 'trip', 'travel_date', 'ticket_numbers'],
            'example' => ['Priya', 'Flight', 'FMT-FL-000123', 'Chennai → Delhi', '20 Dec 2026', 'AB12CD'],
            'button' => ['text' => 'View booking', 'path_param' => 'manage_path', 'example' => 'my-trips'],
        ],

        'quote_shared' => [
            'label' => 'Quotation shared with a client',
            'category' => 'UTILITY',
            'header' => 'Your travel quote',
            'body' => "Hello {{1}}, here is the quote you asked for.\n\nTrip: {{2}}\nQuote: {{3}}\nTotal: {{4}}\nValid until: {{5}}\n\nView and accept it here: {{6}}\n\nPrices are confirmed at the time of booking.",
            'params' => ['customer_name', 'trip', 'quote_code', 'amount', 'valid_until', 'quote_url'],
            'example' => ['Priya', 'Kerala 5N/6D', 'Q-000045', 'INR 54,000.00', '18 Dec 2026', 'https://fyndmytrip.com/q/abc123'],
        ],

        /* ---------------- Payments, refunds, wallet ---------------- */

        'refund_initiated' => [
            'label' => 'Refund started',
            'category' => 'UTILITY',
            'header' => 'Refund started',
            'body' => "Hi {{1}}, we have started the refund of {{2}} for booking {{3}}.\n\nWallet refunds show at once. Bank and card refunds usually take 5 to 7 working days after they are processed.",
            'params' => ['customer_name', 'refund_amount', 'booking_code'],
            'example' => ['Priya', 'INR 5,100.00', 'FMT-FL-000123'],
        ],

        'refund_completed' => [
            'label' => 'Refund completed',
            'category' => 'UTILITY',
            'header' => 'Refund processed',
            'body' => "Hi {{1}}, the refund of {{2}} for booking {{3}} has been processed.\n\nBank and card refunds can take 5 to 7 working days to show in your account.",
            'params' => ['customer_name', 'refund_amount', 'booking_code'],
            'example' => ['Priya', 'INR 5,100.00', 'FMT-FL-000123'],
        ],

        'wallet_credited' => [
            'label' => 'Wallet credited (top-up, refund, cashback)',
            'category' => 'UTILITY',
            'header' => 'Wallet credited',
            'body' => "Hi {{1}}, {{2}} has been added to your {{3}} wallet ({{4}}).\n\nAvailable balance: {{5}}\n\nIf you do not recognise this, please contact support.",
            'params' => ['customer_name', 'wallet_amount', 'brand_name', 'wallet_reason', 'wallet_balance'],
            'example' => ['Ravi', 'INR 25,000.00', 'FyndMyTrip', 'Wallet top-up', 'INR 41,250.00'],
        ],

        'wallet_debited' => [
            'label' => 'Wallet debited (booking payment)',
            'category' => 'UTILITY',
            'header' => 'Wallet debited',
            'body' => "Hi {{1}}, {{2}} has been debited from your {{3}} wallet ({{4}}).\n\nAvailable balance: {{5}}\n\nIf you do not recognise this, please contact support.",
            'params' => ['customer_name', 'wallet_amount', 'brand_name', 'wallet_reason', 'wallet_balance'],
            'example' => ['Ravi', 'INR 6,240.00', 'FyndMyTrip', 'Booking FMT-FL-000123', 'INR 35,010.00'],
        ],

        /* ---------------- Support ---------------- */

        'support_ticket_created' => [
            'label' => 'Support request received',
            'category' => 'UTILITY',
            'header' => 'Request received',
            'body' => "Hi {{1}}, we have received your request {{2}} about {{3}}.\n\nOur support team will reply within 24 hours. You can follow it under Help & support in your account.",
            'params' => ['customer_name', 'ticket_code', 'ticket_subject'],
            'example' => ['Priya', '#1045', 'Name correction'],
        ],

        'support_ticket_reply' => [
            'label' => 'New reply on a support request',
            'category' => 'UTILITY',
            'header' => 'New reply from support',
            'body' => "Hi {{1}}, our team has replied to your request {{2}} about {{3}}.\n\nOpen Help & support in your account to read it and respond.",
            'params' => ['customer_name', 'ticket_code', 'ticket_subject'],
            'example' => ['Priya', '#1045', 'Name correction'],
        ],

        'support_ticket_resolved' => [
            'label' => 'Support request resolved',
            'category' => 'UTILITY',
            'header' => 'Request resolved',
            'body' => "Hi {{1}}, your request {{2}} about {{3}} has been marked as resolved.\n\nIf anything is still not right, reply on the request in Help & support and we will reopen it.",
            'params' => ['customer_name', 'ticket_code', 'ticket_subject'],
            'example' => ['Priya', '#1045', 'Name correction'],
        ],

        /* ---------------- Marketing (opt-in only) ---------------- */

        'promotion' => [
            'label' => 'Promotion / offer',
            'category' => 'MARKETING',
            'header' => 'A special offer for you',
            'body' => "Hi {{1}}, {{2}} has a new offer for you.\n\n{{3}}\n\nUse code {{4}} when you pay.\n\nReply STOP to stop offers on WhatsApp.",
            'params' => ['customer_name', 'brand_name', 'offer_text', 'offer_code'],
            'example' => ['Priya', 'FyndMyTrip', 'Up to 20% off domestic flights this weekend.', 'FLY20'],
            'button' => ['text' => 'See offers', 'path_param' => 'offer_path', 'example' => 'offers'],
        ],

        'fare_drop' => [
            'label' => 'Fare alert: price dropped',
            'category' => 'MARKETING',
            'header' => 'Price drop alert',
            'body' => "Hi {{1}}, good news. The lowest fare for {{2}} on {{3}} is now {{4}} (it was {{5}}).\n\nFares change quickly.\n\nReply STOP to stop these alerts.",
            'params' => ['customer_name', 'trip', 'travel_date', 'amount', 'old_amount'],
            'example' => ['Priya', 'Chennai → Delhi', '20 Dec 2026', 'INR 4,980', 'INR 5,640'],
            'button' => ['text' => 'See fares', 'path_param' => 'search_path', 'example' => 'flights'],
        ],

        'abandoned_search' => [
            'label' => 'Abandoned search reminder',
            'category' => 'MARKETING',
            'header' => 'Still planning your trip?',
            'body' => "Hi {{1}}, you were looking at {{2}} options for {{3}} on {{4}}.\n\nSeats and fares change quickly, so here is a quick way back to your search.\n\nReply STOP to stop these messages.",
            'params' => ['customer_name', 'service', 'trip', 'travel_date'],
            'example' => ['Priya', 'flight', 'Chennai → Delhi', '20 Dec 2026'],
            'button' => ['text' => 'See fares', 'path_param' => 'search_path', 'example' => 'flights'],
        ],

        'wishlist_price_drop' => [
            'label' => 'Price drop on a wishlist item',
            'category' => 'MARKETING',
            'header' => 'Wishlist price drop',
            'body' => "Hi {{1}}, {{2}} from your wishlist is now {{3}} (it was {{4}}).\n\nPrices change often.\n\nReply STOP to stop these messages.",
            'params' => ['customer_name', 'item', 'new_price', 'old_price'],
            'example' => ['Priya', 'Kerala 5N/6D', 'INR 48,000', 'INR 54,000'],
            'button' => ['text' => 'View it', 'path_param' => 'item_path', 'example' => 'holidays'],
        ],

        'review_request' => [
            'label' => 'Review request after the trip',
            'category' => 'MARKETING',
            'header' => 'How was your trip?',
            'body' => "Hi {{1}}, welcome back! We hope you enjoyed {{2}} (booking {{3}}).\n\nPlease take a minute to rate it. Your review helps other travellers choose well.\n\nReply STOP to stop these messages.",
            'params' => ['customer_name', 'item', 'booking_code'],
            'example' => ['Priya', 'Hotel Sea View, Goa', 'FMT-HT-000210'],
            'button' => ['text' => 'Write a review', 'path_param' => 'manage_path', 'example' => 'my-trips'],
        ],
    ],
];
