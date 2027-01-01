<?php

/*
|--------------------------------------------------------------------------
| Security settings
|--------------------------------------------------------------------------
|
| One place for the server-side protections added in the security
| hardening pass (docs/security/SECURITY_REVIEW.md). Every value has a safe
| default; .env can override them per server.
|
*/

// The live API's own host names. Free test payments and free wallet top-ups
// are never allowed on these, whatever APP_ENV or the switches below say:
// one wrong line in the live .env must not hand out real tickets for nothing.
$liveApiHosts = array_filter(array_map('trim', explode(',', (string) env('SECURITY_LIVE_API_HOSTS', 'api.fyndmytrip.com'))));
$isLiveApi = in_array(strtolower((string) parse_url((string) env('APP_URL', ''), PHP_URL_HOST)), array_map('strtolower', $liveApiHosts), true);

return [

    'live_api_hosts' => $liveApiHosts,
    'is_live_api' => $isLiveApi,

    // Simulated ("demo") payments confirm a booking without any money
    // being taken when no Razorpay/Stripe keys are entered. Never allowed in
    // production unless explicitly switched on (e.g. on the demo server).
    'allow_simulated_payments' => ! $isLiveApi && (bool) env('PAYMENTS_ALLOW_SIMULATED', env('APP_ENV', 'production') !== 'production'),

    // The instant "Top up (demo)" wallet button credits money without any
    // payment. Kept separate from simulated payments so the demo server can
    // take test bookings (PAYMENTS_ALLOW_SIMULATED=true) while wallets are
    // still only funded through offline payment requests reviewed by staff.
    'allow_free_wallet_topup' => ! $isLiveApi && (bool) env('WALLET_ALLOW_FREE_TOPUP', env('APP_ENV', 'production') !== 'production'),

    // How long a second payment/confirm request for the same booking waits
    // for the first to finish before getting "already being processed".
    // Supplier holds (PNRs) are limited per login and per address: a flood
    // of fake holds blocks seats and airlines charge agencies for churned
    // PNRs. 'open' = unpaid holds at the same time; 'per_hour' = new holds.
    'hold_limits' => [
        'customer' => ['open' => (int) env('HOLD_LIMIT_CUSTOMER_OPEN', 3), 'per_hour' => (int) env('HOLD_LIMIT_CUSTOMER_HOUR', 10)],
        'business' => ['open' => (int) env('HOLD_LIMIT_BUSINESS_OPEN', 25), 'per_hour' => (int) env('HOLD_LIMIT_BUSINESS_HOUR', 120)],
        'guest_per_hour' => (int) env('HOLD_LIMIT_GUEST_HOUR', 6),
    ],

    // Office / VPN addresses that super admin and staff logins must come from
    // (comma separated, ranges allowed). Empty = no limit. Needs
    // TRUSTED_PROXIES behind Cloudflare. See App\Support\Security\StaffNetwork.
    'staff_ip_allowlist' => array_filter(array_map('trim', explode(',', (string) env('STAFF_IP_ALLOWLIST', '')))),

    'booking_lock_wait_seconds' => (int) env('SECURITY_BOOKING_LOCK_WAIT', 10),

    // Per-minute request limits. Set RATE_LIMITS_ENABLED=false only for
    // local load tests or the e2e suite.
    'rate_limits' => [
        'enabled' => (bool) env('RATE_LIMITS_ENABLED', true),
        // Every API call, per signed-in user (or per IP for visitors).
        'api_per_minute' => (int) env('RATE_LIMIT_API', 300),
        // Sign-in attempts per IP across all email addresses.
        'login_per_minute' => (int) env('RATE_LIMIT_LOGIN', 20),
        // Public searches (each one costs a supplier API call).
        'search_per_minute' => (int) env('RATE_LIMIT_SEARCH', 60),
        // Public forms that create something: guest holds, enquiries,
        // newsletter, quotes. Stops seat-blocking and spam bots.
        'public_write_per_minute' => (int) env('RATE_LIMIT_PUBLIC_WRITE', 15),
        // Payment attempts per booking-holder.
        'payment_per_minute' => (int) env('RATE_LIMIT_PAYMENT', 20),
    ],

    // Wrong passwords for one email from ALL addresses together before that
    // account is locked for login_lockout_minutes x 3 (on top of the
    // per-email+IP lock set in Admin settings → Security).
    'account_lock_multiplier' => (int) env('SECURITY_ACCOUNT_LOCK_MULTIPLIER', 3),

    // Wrong reset codes before the code is thrown away.
    'password_reset_max_attempts' => (int) env('SECURITY_RESET_MAX_ATTEMPTS', 5),
    'password_reset_minutes' => (int) env('SECURITY_RESET_MINUTES', 30),

    // Sign in with a one-time code (email / SMS) instead of the password.
    'otp_login' => [
        'enabled' => (bool) env('OTP_LOGIN_ENABLED', true),
        'minutes' => (int) env('OTP_LOGIN_MINUTES', 10),          // a code works this long
        'max_attempts' => (int) env('OTP_LOGIN_MAX_ATTEMPTS', 5), // wrong tries before it is thrown away
        'resend_seconds' => (int) env('OTP_LOGIN_RESEND_SECONDS', 60),
        'per_hour' => (int) env('OTP_LOGIN_PER_HOUR', 5),         // codes per account / number per hour
    ],

    // Bot check on public forms (sign-up, guest checkout, enquiries,
    // newsletter, agent sign-up, forgot password). Off until a provider
    // and secret are set AND the website sends the token in the
    // "captcha_token" field or the X-Captcha-Token header.
    'captcha' => [
        'provider' => env('CAPTCHA_PROVIDER'), // turnstile | recaptcha | hcaptcha
        'secret' => env('CAPTCHA_SECRET'),
        'site_key' => env('CAPTCHA_SITE_KEY'), // public key shown by the website / app
        // Only for automated tests: a stand-in for the provider's verify URL.
        'verify_url' => env('CAPTCHA_VERIFY_URL'),
        // A solved check gives a "human pass" for this many minutes and requests.
        'pass_minutes' => (int) env('CAPTCHA_PASS_MINUTES', 30),
        'pass_requests' => (int) env('CAPTCHA_PASS_REQUESTS', 120),
        'min_score' => (float) env('CAPTCHA_MIN_SCORE', 0.5), // reCAPTCHA v3 only
    ],

    // Browser origins allowed to call the API in addition to
    // CORS_ALLOWED_ORIGINS: every active account's own custom_domain and
    // every subdomain of tenancy.default_hosting_suffix (white-label sites).
    'cors_allow_tenant_domains' => (bool) env('CORS_ALLOW_TENANT_DOMAINS', true),

    // Response headers. HSTS is only sent over HTTPS.
    'headers' => [
        'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    ],

    // Outbound HTTP to addresses given by users (partner webhooks, logo
    // and package image URLs) may only go to public internet addresses.
    'ssrf' => [
        'allow_private' => (bool) env('SSRF_ALLOW_PRIVATE', false),
    ],

    // Uploaded files (App\Support\Security\UploadGuard). Every upload is
    // checked by its real content, pictures are redrawn (strips hidden code
    // and GPS data), PDFs with scripts, launch actions or attached files are
    // refused. 'virus_scanner' = path of clamdscan/clamscan if the host has
    // one (cPanel: /usr/local/cpanel/3rdparty/bin/clamscan); empty = off.
    // AI training crawlers and scrapers refused by the API (BlockAiCrawlers). AI search
    // agents (ChatGPT search, Claude, Perplexity...) are allowed: the owner's choice, Dec 25.
    // Matched anywhere in the User-Agent, case-insensitive. Empty SECURITY_AI_CRAWLERS="" turns it off.
    'ai_crawlers' => array_values(array_filter(array_map('trim', explode(',', env('SECURITY_AI_CRAWLERS',
        'GPTBot,ClaudeBot,Claude-Web,anthropic-ai,'
        .'CCBot,Bytespider,Amazonbot,meta-externalagent,FacebookBot,Diffbot,cohere-ai,AI2Bot,'
        .'ImagesiftBot,Timpibot,omgili,PanguBot,Webzio-Extended,img2dataset,GoogleOther,Scrapy'))))),

    // Supplier brand words guests, travellers, agents and partner API users must never read
    // (HideSupplierCodes, Jan 2027: the owner's rule that the public never learns which
    // suppliers we use). Each is a regular expression; a match becomes "our supplier".
    'supplier_brand_words' => [
        '/\bTrip\s?Jack\b/i',
        '/\bTripSafe\b/i',
        '/\bAkbar\s+Travels(\s+Online)?\b/i',
        '/\bakbartravels\w*\b/i',
        '/\bTBO\b/',
        '/\bTek\s?Travels\b/i',
        '/\bRiya\s+(Travels?|Connect)\b/i',
    ],

    'uploads' => [
        'virus_scanner' => (string) env('UPLOADS_VIRUS_SCANNER', ''),
        // When the virus scanner is set but cannot run: true = refuse the upload.
        'scan_fail_closed' => (bool) env('UPLOADS_SCAN_FAIL_CLOSED', true),
        'max_pixels' => (int) env('UPLOADS_MAX_PIXELS', 40_000_000),
        // Bytes one visitor address may upload without signing in, per day.
        'guest_bytes_per_day' => (int) env('UPLOADS_GUEST_BYTES_PER_DAY', 60 * 1024 * 1024),
    ],
];
