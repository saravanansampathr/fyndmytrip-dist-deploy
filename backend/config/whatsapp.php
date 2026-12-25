<?php

/*
| WhatsApp CRM and automation (wa.fyndmytrip.com). The business numbers and
| their keys are Notification gateways (provider "Meta WhatsApp Cloud API"),
| one per tenant that wants its own number. Only defaults live here.
| See docs/whatsapp/README.md.
*/

return [
    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v21.0'),

    // Used only when a business number's own row has none (one Meta app
    // for every tenant). Never commit real values: set them in .env.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // The inbox website (wa.fyndmytrip.com). Requests to this host's / get
    // the inbox page from public/wa/.
    'inbox_host' => env('WHATSAPP_INBOX_HOST', 'wa.fyndmytrip.com'),

    // Website used in template buttons when submitting to Meta (approved
    // templates keep it). Set to the live site on demo. Empty: FRONTEND_URL.
    'template_site' => env('WHATSAPP_TEMPLATE_SITE', ''),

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
