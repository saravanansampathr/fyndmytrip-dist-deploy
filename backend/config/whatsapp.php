<?php

/*
| WhatsApp CRM and automation (wa.fyndmytrip.com). The business numbers and
| their keys are Notification gateways (provider "Meta WhatsApp Cloud API"),
| one per tenant that wants its own number. Only defaults live here.
| See docs/whatsapp/README.md.
*/

return [
    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),

    // Used only when a business number's own row has none (one Meta app
    // for every tenant). Never commit real values: set them in .env.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // Where Meta sends the webhooks of numbers connected through "Connect
    // WhatsApp". Set per business account when it is connected, so the Meta
    // app's own callback URL (used by other products on the same app) stays
    // as it is. Empty: APP_URL + /api/whatsapp/webhook.
    'webhook_url' => env('WHATSAPP_WEBHOOK_URL', ''),

    // "Connect WhatsApp" in the inbox (Meta Embedded Signup, Tech Provider).
    // app_id: the FyndMyTrip Meta app. config_id: its Facebook Login for
    // Business configuration (WhatsApp Embedded Signup). Both are public ids;
    // the app secret above stays in .env only.
    'embedded_signup' => [
        'app_id' => env('META_APP_ID', ''),
        'config_id' => env('META_ES_CONFIG_ID', ''),
        // v5: a number already on the WhatsApp Business app can stay on it.
        'version' => env('META_ES_VERSION', 'v5'),
        // Shows "Connect your existing WhatsApp Business app" in Meta's window,
        // so a number on the phone app stays there (coexistence). Empty: the
        // window only offers new numbers, which takes a number off the phone app.
        'feature_type' => env('META_ES_FEATURE_TYPE', 'whatsapp_business_app_onboarding'),
    ],

    // The inbox website (wa.fyndmytrip.com). Requests to this host's / get
    // the inbox page from public/wa/.
    'inbox_host' => env('WHATSAPP_INBOX_HOST', 'wa.fyndmytrip.com'),

    // The inbox inside the CRM: besides FRONTEND_URL and the companies' own
    // domains, other CRM sites allowed to show it (comma list, e.g. the demo site).
    'embed_parents' => env('WHATSAPP_EMBED_PARENTS', ''),

    // The "Call us" button on offer flyers (E.164, e.g. +919840594820). Without it the flyer has no call button.
    'call_number' => env('WHATSAPP_CALL_NUMBER', ''),

    // Sample picture sent to Meta when the flyer template is submitted for approval.
    'flyer_example' => env('WHATSAPP_FLYER_EXAMPLE', 'wa/flyer-example.png'),
    // Sample PDF sent to Meta with the templates that carry a PDF (ticket, brochure).
    'document_example' => env('WHATSAPP_DOCUMENT_EXAMPLE', 'wa/sample-ticket.pdf'),

    // Website used in template buttons when submitting to Meta (approved
    // templates keep it). Set to the live site on demo. Empty: FRONTEND_URL.
    'template_site' => env('WHATSAPP_TEMPLATE_SITE', ''),

    // Who a chat is with (ContactLinker): a number that matches no agent or
    // traveller gets a new traveller (pax) account with no password.
    'contacts' => [
        'create_travellers' => env('WHATSAPP_CREATE_TRAVELLERS', true),
    ],

    'broadcasts' => [
        'per_minute' => (int) env('WHATSAPP_BROADCAST_PER_MINUTE', 300),
        'pause_microseconds' => 100000, // between two messages: about 10 a second
        // Nobody gets a second offer within this many days (keeps people from
        // blocking or reporting the number). 0 turns the check off.
        'min_days_between_offers' => (int) env('WHATSAPP_MIN_DAYS_BETWEEN_OFFERS', 3),
    ],

    'bot' => [
        'enabled' => env('WHATSAPP_BOT_ENABLED', true),
        // Most bot replies one conversation gets in a minute (stops loops
        // with another bot or an auto-reply).
        'max_replies_per_minute' => 6,
        // Said when a customer asks for a person.
        'handover_text' => 'Thank you. A travel expert will reply here shortly. Our team is available 9 AM to 9 PM, every day.',
        // A conversation nobody has written in for this long starts again with the menu.
        'menu_again_after_hours' => 12,
    ],

    // Meta's free reply window after the customer's last message.
    'reply_window_hours' => 24,

    // Web check-in reminder: flights leaving between these many hours from now.
    'checkin_reminder_hours' => [24, 48],

    // Media an agent can open from the inbox (visa documents and photos).
    'media_max_bytes' => 16 * 1024 * 1024,
    'media_mimes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'video/mp4'],
];
