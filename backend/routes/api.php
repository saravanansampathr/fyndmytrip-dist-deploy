<?php

use App\Http\Controllers\Api\ActivityBookingController;
use App\Http\Controllers\Api\ApiPartnerCredentialController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BusBookingController;
use App\Http\Controllers\Api\CabBookingController;
use App\Http\Controllers\Api\CancellationPolicyController;
use App\Http\Controllers\Api\CashbackRuleController;
use App\Http\Controllers\Api\CouponController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\GroupBookingController;
use App\Http\Controllers\Api\CruiseBookingController;
use App\Http\Controllers\Api\CurrencyRateController;
use App\Http\Controllers\Api\FlightBookingController;
use App\Http\Controllers\Api\HotelBookingController;
use App\Http\Controllers\Api\HotelGroupBookingController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\MyBookingsController;
use App\Http\Controllers\Api\MyPaymentsController;
use App\Http\Controllers\Api\NewsletterController;
use App\Http\Controllers\Api\RecentSearchController;
use App\Http\Controllers\Api\HolidayBookingController;
use App\Http\Controllers\Api\CatalogBookingPaymentController;
use App\Http\Controllers\Api\HolidayPackageController;
use App\Http\Controllers\Api\HolidayPackagePdfController;
use App\Http\Controllers\Api\HolidayPackageSearchController;
use App\Http\Controllers\Api\InsuranceBookingController;
use App\Http\Controllers\Api\Inventory\ActivityInventoryItemController;
use App\Http\Controllers\Api\Inventory\BusInventoryItemController;
use App\Http\Controllers\Api\Inventory\CabInventoryItemController;
use App\Http\Controllers\Api\Inventory\CruiseInventoryItemController;
use App\Http\Controllers\Api\Inventory\FlightInventoryItemController;
use App\Http\Controllers\Api\Inventory\HotelInventoryItemController;
use App\Http\Controllers\Api\Inventory\InsuranceInventoryItemController;
use App\Http\Controllers\Api\MarkupRuleController;
use App\Http\Controllers\Api\CommissionRuleController;
use App\Http\Controllers\Api\NotificationGatewayConfigController;
use App\Http\Controllers\Api\OfflinePaymentController;
use App\Http\Controllers\Api\PaymentGatewayConfigController;
use App\Http\Controllers\Api\PaymentMethodRouteController;
use App\Http\Controllers\Api\PlatformSettingsController;
use App\Http\Controllers\Api\ReportScheduleController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\SupplierConnectionController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\TenantUserController;
use App\Http\Controllers\Api\WhiteLabelController;
use App\Http\Controllers\Api\VisaApplicationController;
use App\Http\Controllers\Api\VisaProductController;
use App\Http\Controllers\Api\VisaProductSearchController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Every route below runs behind the 'tenant' middleware (ResolveTenant),
| which binds the acting tenant into TenantContext before any controller
| or model global scope runs — see Database Design Document §3 and the
| System Architecture Document's tenant-context middleware.
|
*/

// Uptime monitors: database, cache, storage, cron and backup status.
Route::get('/health', function () {
    $report = app(\App\Domains\Settings\Services\SystemStatus::class)->report();

    return response()->json($report, $report['status'] === 'down' ? 503 : 200);
});

// Bot check (Admin settings: CAPTCHA_PROVIDER / CAPTCHA_SITE_KEY / CAPTCHA_SECRET).
// The website, portal and phone app solve one check (usually invisible) and
// get a "human pass" for every search, sign-in, sign-up, lead and guest
// booking for the next half hour. See App\Support\Security\BotGuard.
Route::get('/bot-check', [\App\Http\Controllers\Api\BotCheckController::class, 'config']);
// What the QR code on a staff / agent ID card opens (StaffCardController::verify).
Route::get('/staff-cards/verify/{token}', [\App\Http\Controllers\Api\StaffCardController::class, 'verify'])->middleware('throttle:30,1,get-staff-cards-verify-token');
Route::get('/bot-check/widget', [\App\Http\Controllers\Api\BotCheckController::class, 'widget']);
Route::post('/bot-check', [\App\Http\Controllers\Api\BotCheckController::class, 'pass'])->middleware('throttle:20,1,post-bot-check');

// Search-engine data for the public website (titles, descriptions, structured
// data, sitemap). The site comes from the host name, never from the signed-in
// account; the website's seo.php calls these server to server and caches them.
Route::get('/seo/page', [\App\Http\Controllers\Api\SeoController::class, 'page'])->middleware('throttle:600,1,get-seo-page');
Route::get('/seo/sitemap', [\App\Http\Controllers\Api\SeoController::class, 'sitemap'])->middleware('throttle:120,1,get-seo-sitemap');

// What the website's report-only Content-Security-Policy would block (security log only).
Route::post('/security/csp-report', [\App\Http\Controllers\Api\CspReportController::class, 'store'])->middleware('throttle:60,1,post-security-csp-report');

// Razorpay / Stripe server-to-server notifications (signature-checked).
Route::post('/payments/webhooks/{gateway}', [\App\Http\Controllers\Api\PaymentCheckoutController::class, 'webhook']);
// Travel assistant on phone calls (docs/assistant/VOICE.md). Signature or
// shared-secret checked in the controller; off until Admin turns voice on.
Route::post('/assistant/voice/turn', [\App\Http\Controllers\Api\AssistantVoiceController::class, 'turn'])->middleware(['tenant', 'throttle:120,1,post-assistant-voice-turn']);
Route::post('/assistant/voice/greeting', [\App\Http\Controllers\Api\AssistantVoiceController::class, 'greeting'])->middleware(['tenant', 'throttle:60,1,post-assistant-voice-greeting']);
Route::post('/assistant/voice/plivo/answer', [\App\Http\Controllers\Api\AssistantVoiceController::class, 'plivoAnswer'])->middleware(['tenant', 'throttle:120,1,post-assistant-voice-plivo-answer']);
Route::post('/assistant/voice/plivo/input', [\App\Http\Controllers\Api\AssistantVoiceController::class, 'plivoInput'])->middleware(['tenant', 'throttle:240,1,post-assistant-voice-plivo-input']);
// Hosted gateways (PayU, Cashfree, CCAvenue): our page that hands the customer to the gateway (signed
// link for one payment), and where the gateway sends them back (the reply is checked before use).
Route::get('/payments/hosted/{transaction}/start', [\App\Http\Controllers\Api\HostedPaymentController::class, 'start'])->whereNumber('transaction')->middleware('throttle:30,1,payments-hosted-start')->name('payments.hosted.start');
Route::match(['get', 'post'], '/payments/hosted/{gateway}/return', [\App\Http\Controllers\Api\HostedPaymentController::class, 'return'])->whereIn('gateway', ['payu', 'cashfree', 'ccavenue'])->middleware('throttle:60,1,payments-hosted-return')->name('payments.hosted.return');

Route::middleware('tenant')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1,post-auth-register')->name('auth.register')->middleware('captcha');
    // Website pages edited in Admin settings → Pages (privacy, terms...).
    Route::get('/pages/{slug}', [\App\Http\Controllers\Api\CmsPageController::class, 'show']);
    Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login')->middleware(['throttle:login', 'captcha']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1,post-auth-forgot-password')->name('auth.forgot-password')->middleware('captcha');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware(['throttle:10,1,post-auth-reset-password', 'captcha'])->name('auth.reset-password');
    // Login with OTP: a one-time code by email / SMS instead of the password.
    Route::post('/auth/otp/request', [AuthController::class, 'requestOtp'])->middleware(['throttle:5,1,post-auth-otp-request', 'captcha'])->name('auth.otp.request');
    Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp'])->middleware(['throttle:login', 'captcha'])->name('auth.otp.verify');
    // Quick sign-up at Apply (name, email, mobile, then a code by email): QuickSignupController.
    Route::post('/auth/quick-signup', [\App\Http\Controllers\Api\QuickSignupController::class, 'request'])->middleware(['throttle:5,1,post-auth-quick-signup', 'captcha'])->name('auth.quick-signup');
    Route::post('/auth/quick-signup/verify', [\App\Http\Controllers\Api\QuickSignupController::class, 'verify'])->middleware(['throttle:login', 'captcha'])->name('auth.quick-signup.verify');

    // Public, guest-accessible browsing — genuinely no login required, so a
    // direct customer or an agent's own customer can look at (and an agent
    // can share a link to) a package before anyone signs up.
    Route::get('/packages', [HolidayPackageSearchController::class, 'index']);
    // Must be registered before '/packages/{slug}' — otherwise the
    // wildcard route below would greedily match "filters" as a slug.
    Route::get('/packages/filters', [HolidayPackageSearchController::class, 'filters']);
    Route::get('/packages/destinations', [HolidayPackageSearchController::class, 'destinations']);
    Route::get('/packages/{slug}', [HolidayPackageSearchController::class, 'show']);
    Route::get('/packages/{slug}/itinerary.pdf', [HolidayPackagePdfController::class, 'download']);
    // "Once customers enquired email need to go with details" — a public
    // "email me this itinerary" action, separate from booking.
    Route::post('/packages/{slug}/enquire', [HolidayPackageSearchController::class, 'enquire'])->middleware(['throttle:public-write', 'captcha']);
    // Customise a package (places, nights): a CRM holiday enquiry for a revised quote.
    Route::post('/packages/{slug}/customise', [\App\Http\Controllers\Api\HolidayEnquiryController::class, 'customise'])->middleware(['throttle:public-write', 'captcha']);
    // Guest checkout — "direct customers can book by login/signup or as a
    // guest" — see HolidayBookingController::guestStore()'s docblock.
    Route::post('/packages/{slug}/guest-bookings', [HolidayBookingController::class, 'guestStore'])->middleware(['throttle:public-write', 'captcha']);
    Route::post('/packages/{slug}/quote', [HolidayBookingController::class, 'quote'])->middleware(['throttle:search', 'captcha']);
    // Group offers a visitor can get for a service / product (public).
    Route::get('/group-pricing/offers', [\App\Http\Controllers\Api\GroupPricingController::class, 'offers'])->middleware('throttle:search');

    // Public storefront's flight search — "guest-accessible browsing,
    // login required only to complete a booking" (Platform Roadmap's B2C
    // public portal). Kept as its own public route rather than moved
    // wholesale with the rest of /flights/*: hold/confirm/pay and every
    // other module's search still require an account (see
    // FlightBookingController::search()'s docblock for how it prices a
    // guest the same as a signed-in B2C customer).
    Route::post('/flights/search', [FlightBookingController::class, 'search'])->middleware(['throttle:search', 'captcha', \App\Http\Middleware\RecordSearchActivity::class.':flight']);
    // Guest checkout — "from home page to till booking, only during the
    // payment page you may ask book as guest or login and book" — see
    // FlightBookingController::guestHold()'s docblock. Mirrors
    // /packages/{slug}/guest-bookings above.
    Route::post('/flights/guest-bookings', [FlightBookingController::class, 'guestHold'])->middleware(['throttle:public-write', 'captcha', 'hold.limit']);
    // Find my booking (guests): email a one-time link, then swap it for a guest session — see ManageBookingController.
    Route::post('/manage-booking/request', [\App\Http\Controllers\Api\ManageBookingController::class, 'requestLink'])->middleware(['throttle:5,1,manage-booking-request', 'captcha']);
    Route::post('/manage-booking/open', [\App\Http\Controllers\Api\ManageBookingController::class, 'open'])->middleware(['throttle:20,1,manage-booking-open', 'captcha']);

    // Public storefront's hotel search — same "guest-accessible browsing,
    // login required only to complete a booking" convention as /flights/*
    // above (see HotelBookingController::search()'s docblock).
    // Hotel landing page rows (own inventory, no prices).
    Route::get('/hotels/featured', [HotelBookingController::class, 'featured'])->middleware('throttle:search');
    Route::post('/hotels/search', [HotelBookingController::class, 'search'])->middleware(['throttle:search', 'captcha', \App\Http\Middleware\RecordSearchActivity::class.':hotel']);
    // Guest checkout — see HotelBookingController::guestHold()'s docblock.
    // Mirrors /flights/guest-bookings above.
    Route::post('/hotels/guest-bookings', [HotelBookingController::class, 'guestHold'])->middleware(['throttle:public-write', 'captcha', 'hold.limit']);

    // Public storefront's bus search + inline seat map — same convention as
    // /flights/* and /hotels/* above (see BusBookingController::search()'s
    // docblock). /bus/seatmap is public too: the seat picker is shown
    // inline on the search-results card, before any login.
    Route::post('/bus/search', [BusBookingController::class, 'search'])->middleware(['throttle:search', 'captcha', \App\Http\Middleware\RecordSearchActivity::class.':bus']);
    Route::post('/bus/seatmap', [BusBookingController::class, 'seatMap'])->middleware(['throttle:search', 'captcha']);
    // Guest checkout — see BusBookingController::guestHold()'s docblock.
    // Mirrors /flights/guest-bookings above.
    Route::post('/bus/guest-bookings', [BusBookingController::class, 'guestHold'])->middleware(['throttle:public-write', 'captcha', 'hold.limit']);

    // Cabs/Insurance/Cruises/Activities search — made guest-accessible for
    // the same reason Flights/Hotels/Buses already are: the storefront
    // header lists all nine verticals as one menu for every visitor (see
    // frontend HomePage.tsx's docblock, "this menu... to all b2b and
    // b2c"), so a guest clicking any of them needs a working search page,
    // not a bounce to /login. Only search moved here — hold/confirm/pay
    // still require an account (guest checkout for these four hasn't been
    // built yet, same gap Flights/Hotels/Buses had until their own
    // guest-bookings routes above were added). See each controller's
    // search()/markupRoleFor() for the null-$user handling this needed.
    Route::post('/cabs/search', [CabBookingController::class, 'search'])->middleware(['throttle:search', 'captcha']);
    Route::post('/insurance/search', [InsuranceBookingController::class, 'search'])->middleware(['throttle:search', 'captcha']);
    Route::post('/cruises/search', [CruiseBookingController::class, 'search'])->middleware(['throttle:search', 'captcha']);
    Route::get('/cruises/options', [CruiseBookingController::class, 'options'])->middleware('throttle:search');
    Route::post('/activities/search', [ActivityBookingController::class, 'search'])->middleware(['throttle:search', 'captcha']);

    // Visa product browsing — same "guest-accessible catalog browsing"
    // convention as /packages above (see HolidayPackageSearchController's
    // scopeVisibleTo() docblock); booking a visa product still requires an
    // account, same gap as Cabs/Insurance/Cruises/Activities above.
    // Exchange rates for the storefront currency switcher — not sensitive,
    // and guests use the switcher too (it 401'd for every signed-out visitor).
    // Optional passport upload with auto-check (flights, insurance, visa) —
    // guests too, so these sit outside auth; each scan is only visible to
    // its uploader (account or one-time X-Passport-Token) and staff. See
    // PassportScanController.
    Route::post('/passport-scans', [\App\Http\Controllers\Api\PassportScanController::class, 'store'])->middleware(['throttle:public-write', 'captcha']);
    Route::get('/passport-scans/{uuid}', [\App\Http\Controllers\Api\PassportScanController::class, 'show'])->whereUuid('uuid')->middleware('throttle:60,1,get-passport-scans-uuid');
    Route::get('/passport-scans/{uuid}/file', [\App\Http\Controllers\Api\PassportScanController::class, 'file'])->whereUuid('uuid')->middleware('throttle:60,1,get-passport-scans-uuid-file');
    Route::patch('/passport-scans/{uuid}', [\App\Http\Controllers\Api\PassportScanController::class, 'update'])->whereUuid('uuid')->middleware('throttle:public-write');
    Route::delete('/passport-scans/{uuid}', [\App\Http\Controllers\Api\PassportScanController::class, 'destroy'])->whereUuid('uuid')->middleware('throttle:public-write');
    Route::get('/currency-rates', [CurrencyRateController::class, 'index']);
    // How each airline wants a single-name passport filled in (AirlineNameRuleController).
    Route::get('/flights/name-rules', [\App\Http\Controllers\Api\AirlineNameRuleController::class, 'public'])->middleware('throttle:60,1,get-flights-name-rules');
    Route::get('/visa-service-fees', [VisaProductSearchController::class, 'serviceFees']);
    Route::get('/visa', [VisaProductSearchController::class, 'index']);
    Route::get('/visa/{visaProduct}', [VisaProductSearchController::class, 'show']);
    // "Email me this checklist" on the Visa page (a lead for the CRM).
    Route::post('/visa-checklists/{cc}', [\App\Http\Controllers\Api\VisaChecklistController::class, 'send'])->middleware(['throttle:public-write', 'captcha']);

    // Public storefront homepage's "Offers & promos" section — see
    // CouponController::active()'s docblock. Registered before
    // '/coupons/validate' below only for readability; there's no wildcard
    // conflict between them.
    Route::get('/coupons/active', [CouponController::class, 'active']);
    // Storefront footer's "Subscribe for deals" box — see
    // NewsletterController::subscribe()'s docblock.
    Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->middleware(['throttle:public-write', 'captcha']);
    // One-click unsubscribe from offer / reminder emails (signed link in the email footer).
    Route::get('/email/unsubscribe', [\App\Http\Controllers\Api\EmailPreferencesController::class, 'unsubscribe'])->name('email.unsubscribe')->middleware(['signed', 'throttle:30,1,get-email-unsubscribe']);
    // Customer journeys: the tracked button in every journey email, and the open pixel.
    Route::get('/e/c/{token}', [\App\Http\Controllers\Api\EngagementController::class, 'click'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1,get-e-c-token')->name('engagement.click');
    Route::get('/e/o/{token}', [\App\Http\Controllers\Api\EngagementController::class, 'open'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:120,1,get-e-o-token');

    // Storefront floating chat widget's optional "smart reply" upgrade —
    // see AssistantController's docblock. Throttled separately from the
    // general API rate limit (and much tighter) since each call spends a
    // slice of the configured Gemini key's free quota; status() is cheap
    // and unthrottled so the widget can check it on every page load.
    Route::get('/assistant/status', [AssistantController::class, 'status']);
    Route::post('/assistant/chat', [AssistantController::class, 'chat'])->middleware(['throttle:20,1,post-assistant-chat', 'captcha']);
    // Travel assistant v2 (website widget + phone app): conversations with
    // booking status, search links, visa facts, FAQ and hand-off to staff.
    // See docs/assistant/README.md.
    Route::get('/assistant/config', [\App\Http\Controllers\Api\AssistantConversationController::class, 'config']);
    Route::post('/assistant/messages', [\App\Http\Controllers\Api\AssistantConversationController::class, 'message'])->middleware(['throttle:30,1,post-assistant-messages', 'captcha']);
    Route::get('/assistant/conversations/{uuid}', [\App\Http\Controllers\Api\AssistantConversationController::class, 'show'])->whereUuid('uuid')->middleware('throttle:60,1,get-assistant-conversation');

    // Storefront footer's app badges + certification logos — see
    // PlatformSettingsController::publicSettings()'s docblock for why this
    // is a separate no-auth route rather than relaxing /platform-settings.
    Route::get('/platform-settings/public', [PlatformSettingsController::class, 'publicSettings']);
    // Quotation link a travel agent shares with a client (no sign-in).
    Route::get('/public/quotes/{token}', [\App\Http\Controllers\Api\QuoteController::class, 'publicShow'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:60,1,get-public-quotes-token');
    Route::get('/public/quotes/{token}/pdf', [\App\Http\Controllers\Api\QuoteController::class, 'publicPdf'])->where('token', '[A-Za-z0-9]{32}')->middleware('throttle:20,1,get-public-quotes-token-pdf');
    Route::post('/public/quotes/{token}/respond', [\App\Http\Controllers\Api\QuoteController::class, 'respond'])->where('token', '[A-Za-z0-9]{32}')->middleware(['throttle:public-write', 'captcha']);
    // CRM payment link a customer pays (no sign-in): routes/crm_public.php.
    require __DIR__.'/crm_public.php';
    // Verified traveller reviews (approved only) for a package, hotel, airline or bus operator.
    Route::get('/public/reviews', [\App\Http\Controllers\Api\ReviewController::class, 'publicIndex'])->middleware('throttle:60,1,get-public-reviews');
    Route::post('/public/reviews/{id}/helpful', [\App\Http\Controllers\Api\ReviewController::class, 'helpful'])->whereNumber('id')->middleware(['throttle:10,1,post-public-reviews-id-helpful', 'captcha']);

    // The resolved tenant's own name/logo/theme for every pre-login or
    // guest page — StorefrontHeader and the Login/Register/Forgot-/Reset-
    // Password screens — see WhiteLabelController::current()'s docblock.
    Route::get('/whitelabel/current', [WhiteLabelController::class, 'current']);
    // The GitHub build of a partner app reads its branding here (X-Build-Token = MOBILE_BUILD_TOKEN).
    Route::get('/mobile-build/{key}', [\App\Http\Controllers\Api\MobileAppController::class, 'ciBuildConfig'])->where('key', '[A-Za-z0-9-]{2,64}')->middleware('throttle:30,1,get-mobile-build-key');
    // Which services and inventories this account (signed-in user's
    // account, else the site being visited) can sell. Used by the partner
    // portal, storefronts and the mobile app to hide what is switched off.
    Route::get('/account/services', [\App\Http\Controllers\Api\AccountInventoryController::class, 'mine']);

    // Phase 2: banners, offers, FAQ and SEO text; public images; agent sign-up.
    Route::get('/content', [\App\Http\Controllers\Api\ContentController::class, 'index']);
    Route::get('/fare-alerts/stop/{token}', [\App\Http\Controllers\Api\FareAlertController::class, 'stop'])->where('token', '[A-Za-z0-9]{40}');
    Route::get('/media/{id}/{name?}', [\App\Http\Controllers\Api\ContentController::class, 'media'])->whereNumber('id');
    Route::post('/agent-signup', [\App\Http\Controllers\Api\AgentApplicationController::class, 'store'])->middleware('throttle:5,1,post-agent-signup')->middleware('captcha');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:10,1,post-auth-refresh')->name('auth.refresh');
        Route::put('/auth/profile', [AuthController::class, 'updateProfile'])->name('auth.profile.update');
        Route::post('/auth/profile/contact-code', [AuthController::class, 'sendContactCode'])->middleware('throttle:5,10')->name('auth.profile.contact-code');
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->name('auth.change-password');
        // Privacy: consent, download my data, delete my account.
        Route::get('/privacy', [\App\Http\Controllers\Api\PrivacyController::class, 'show']);
        Route::put('/privacy/consent', [\App\Http\Controllers\Api\PrivacyController::class, 'consent']);
        // ID cards and business cards (StaffCardController).
        Route::get('/staff-cards', [\App\Http\Controllers\Api\StaffCardController::class, 'index']);
        Route::get('/staff-cards/render', [\App\Http\Controllers\Api\StaffCardController::class, 'render']);
        Route::put('/staff-cards/{user}', [\App\Http\Controllers\Api\StaffCardController::class, 'update'])->whereNumber('user');
        Route::post('/staff-cards/{user}/photo', [\App\Http\Controllers\Api\StaffCardController::class, 'photo'])->whereNumber('user')->middleware('throttle:30,1,post-staff-cards-user-photo');
        Route::delete('/staff-cards/{user}/photo', [\App\Http\Controllers\Api\StaffCardController::class, 'removePhoto'])->whereNumber('user');
        Route::post('/staff-cards/{user}/{action}', [\App\Http\Controllers\Api\StaffCardController::class, 'action'])->whereNumber('user')->whereIn('action', ['revoke', 'reinstate', 'new-qr']);
        Route::get('/privacy/export', [\App\Http\Controllers\Api\PrivacyController::class, 'export'])->middleware('throttle:5,1,get-privacy-export');
        Route::post('/privacy/delete-account', [\App\Http\Controllers\Api\PrivacyController::class, 'destroy'])->middleware('throttle:5,1,post-privacy-delete-account');

        // Two-factor login for the signed-in user.
        Route::get('/auth/two-factor', [\App\Http\Controllers\Api\TwoFactorController::class, 'show']);
        Route::post('/auth/two-factor/setup', [\App\Http\Controllers\Api\TwoFactorController::class, 'setup']);
        Route::post('/auth/two-factor/confirm', [\App\Http\Controllers\Api\TwoFactorController::class, 'confirm']);
        Route::post('/auth/two-factor/recovery-codes', [\App\Http\Controllers\Api\TwoFactorController::class, 'recoveryCodes']);
        Route::post('/auth/two-factor/disable', [\App\Http\Controllers\Api\TwoFactorController::class, 'disable']);

        // Real card/UPI payments (Razorpay / Stripe).
        Route::post('/payments/checkout', [\App\Http\Controllers\Api\PaymentCheckoutController::class, 'create'])->middleware('throttle:payment');
        Route::get('/payments/quote', [\App\Http\Controllers\Api\PaymentCheckoutController::class, 'quote']);
        // Payment page extras (Dec 28 2026): payment charge per method, bank / wallet / UPI offers.
        Route::get('/payments/charges', [\App\Http\Controllers\Api\PaymentOffersController::class, 'charges']);
        Route::get('/payments/offers', [\App\Http\Controllers\Api\PaymentOffersController::class, 'offers']);
        Route::get('/payments/checkout/{transaction}/status', [\App\Http\Controllers\Api\PaymentCheckoutController::class, 'status']);
        Route::post('/payments/checkout/{transaction}/closed', [\App\Http\Controllers\Api\PaymentCheckoutController::class, 'closed'])->whereNumber('transaction')->middleware('throttle:30,1,payments-closed');

        // Admin settings (Phase 1): tax, security, monitoring, messages,
        // website pages, failed bookings, GST register, system health.
        Route::get('/admin/settings', [\App\Http\Controllers\Api\AdminSettingsController::class, 'index']);
        Route::put('/admin/settings/{group}', [\App\Http\Controllers\Api\AdminSettingsController::class, 'update']);
        Route::get('/admin/notification-templates', [\App\Http\Controllers\Api\AdminSettingsController::class, 'templates']);
        Route::put('/admin/notification-templates', [\App\Http\Controllers\Api\AdminSettingsController::class, 'saveTemplate']);
        Route::delete('/admin/notification-templates/{event}/{channel}', [\App\Http\Controllers\Api\AdminSettingsController::class, 'resetTemplate']);
        Route::post('/admin/notification-templates/test', [\App\Http\Controllers\Api\AdminSettingsController::class, 'testTemplate'])->middleware('throttle:10,1,post-admin-notification-templates-test');
        Route::get('/admin/notification-logs', [\App\Http\Controllers\Api\AdminSettingsController::class, 'logs']);
        Route::get('/admin/gst-register', [\App\Http\Controllers\Api\AdminSettingsController::class, 'invoiceRegister']);
        Route::get('/admin/system-status', [\App\Http\Controllers\Api\AdminSettingsController::class, 'systemStatus']);
        Route::get('/admin/launch-readiness', [\App\Http\Controllers\Api\AdminSettingsController::class, 'launchReadiness']);
        Route::get('/admin/pages', [\App\Http\Controllers\Api\CmsPageController::class, 'index']);
        Route::get('/admin/page-legal-details', [\App\Http\Controllers\Api\CmsPageController::class, 'legalDetails']);
        Route::put('/admin/page-legal-details', [\App\Http\Controllers\Api\CmsPageController::class, 'saveLegalDetails']);
        Route::put('/admin/pages/{slug}', [\App\Http\Controllers\Api\CmsPageController::class, 'upsert']);
        Route::delete('/admin/pages/{slug}', [\App\Http\Controllers\Api\CmsPageController::class, 'destroy']);
        // Customer journeys: sign-up emails, quiet-account follow-ups, announcements, results.
        Route::get('/engagement', [\App\Http\Controllers\Api\EngagementController::class, 'show']);
        Route::put('/engagement', [\App\Http\Controllers\Api\EngagementController::class, 'update']);
        Route::post('/engagement/test', [\App\Http\Controllers\Api\EngagementController::class, 'test'])->middleware('throttle:10,1,post-engagement-test');
        Route::get('/engagement/audience', [\App\Http\Controllers\Api\EngagementController::class, 'audience'])->middleware('throttle:60,1,get-engagement-audience');
        Route::post('/engagement/run-now', [\App\Http\Controllers\Api\EngagementController::class, 'runNow'])->middleware('throttle:5,1,post-engagement-run-now');
        Route::post('/engagement/announcements', [\App\Http\Controllers\Api\EngagementController::class, 'storeAnnouncement']);
        Route::put('/engagement/announcements/{id}', [\App\Http\Controllers\Api\EngagementController::class, 'updateAnnouncement'])->whereNumber('id');
        Route::delete('/engagement/announcements/{id}', [\App\Http\Controllers\Api\EngagementController::class, 'destroyAnnouncement'])->whereNumber('id');
        Route::post('/engagement/announcements/{id}/send', [\App\Http\Controllers\Api\EngagementController::class, 'sendAnnouncement'])->whereNumber('id')->middleware('throttle:10,1,post-engagement-announcements-id-send');
        // Instant agent accounts: business verification documents.
        Route::get('/agent/verification', [\App\Http\Controllers\Api\AgentApplicationController::class, 'verification']);
        Route::post('/agent/verification', [\App\Http\Controllers\Api\AgentApplicationController::class, 'uploadVerification'])->middleware('throttle:10,1,post-agent-verification');
        // AI & automation: insights, auto-ticketing, workflow rules, Ask your data, own AI key.
        // Travel assistant: conversations handed to staff, staff replies, settings.
        Route::get('/admin/assistant/conversations', [\App\Http\Controllers\Api\AssistantAdminController::class, 'index']);
        Route::get('/admin/assistant/conversations/{id}', [\App\Http\Controllers\Api\AssistantAdminController::class, 'show'])->whereNumber('id');
        Route::post('/admin/assistant/conversations/{id}/reply', [\App\Http\Controllers\Api\AssistantAdminController::class, 'reply'])->whereNumber('id')->middleware('throttle:60,1,post-admin-assistant-reply');
        Route::post('/admin/assistant/conversations/{id}/close', [\App\Http\Controllers\Api\AssistantAdminController::class, 'close'])->whereNumber('id');
        Route::get('/admin/assistant/settings', [\App\Http\Controllers\Api\AssistantAdminController::class, 'settings']);
        Route::put('/admin/assistant/settings', [\App\Http\Controllers\Api\AssistantAdminController::class, 'updateSettings']);
        Route::get('/admin/ai/overview', [\App\Http\Controllers\Api\AiAutomationController::class, 'overview']);
        Route::put('/admin/ai/settings', [\App\Http\Controllers\Api\AiAutomationController::class, 'updateSettings']);
        Route::put('/admin/ai/provider', [\App\Http\Controllers\Api\AiAutomationController::class, 'updateProvider']);
        Route::post('/admin/ai/provider/test', [\App\Http\Controllers\Api\AiAutomationController::class, 'testProvider'])->middleware('throttle:10,1,post-admin-ai-provider-test');
        Route::post('/admin/ai/ask', [\App\Http\Controllers\Api\AiAutomationController::class, 'ask'])->middleware('throttle:30,1,post-admin-ai-ask');
        Route::get('/admin/ai/briefing', [\App\Http\Controllers\Api\AiAutomationController::class, 'briefing']);
        Route::post('/admin/ai/run-now', [\App\Http\Controllers\Api\AiAutomationController::class, 'runNow'])->middleware('throttle:10,1,post-admin-ai-run-now');
        Route::get('/admin/ai/rules', [\App\Http\Controllers\Api\AiAutomationController::class, 'rules']);
        Route::post('/admin/ai/rules', [\App\Http\Controllers\Api\AiAutomationController::class, 'storeRule']);
        Route::put('/admin/ai/rules/{rule}', [\App\Http\Controllers\Api\AiAutomationController::class, 'updateRule'])->whereNumber('rule');
        Route::delete('/admin/ai/rules/{rule}', [\App\Http\Controllers\Api\AiAutomationController::class, 'destroyRule'])->whereNumber('rule');
        Route::post('/admin/ai/rules/{rule}/preview', [\App\Http\Controllers\Api\AiAutomationController::class, 'previewRule'])->whereNumber('rule');
        Route::get('/admin/failed-bookings', [\App\Http\Controllers\Api\FailedBookingController::class, 'index']);
        Route::post('/admin/failed-bookings/{booking}/issue', [\App\Http\Controllers\Api\FailedBookingController::class, 'issue'])->middleware('booking.lock');
        Route::post('/admin/failed-bookings/{booking}/refund', [\App\Http\Controllers\Api\FailedBookingController::class, 'refund'])->middleware('booking.lock');

        // Phase 2: change history, roles and per-user rights.
        Route::get('/admin/audit-logs', [\App\Http\Controllers\Api\AdminSettingsController::class, 'auditLogs']);
        Route::get('/admin/roles', [\App\Http\Controllers\Api\RolesController::class, 'index']);
        Route::put('/admin/roles/{role}', [\App\Http\Controllers\Api\RolesController::class, 'update']);
        Route::post('/admin/roles/{role}/reset', [\App\Http\Controllers\Api\RolesController::class, 'reset']);
        // Accounts & inventory: share the master's inventories and services
        // with each account below it, and monitor every account.
        Route::get('/admin/accounts', [\App\Http\Controllers\Api\AccountInventoryController::class, 'index']);
        Route::post('/admin/accounts/bulk', [\App\Http\Controllers\Api\AccountInventoryController::class, 'bulk']);
        Route::put('/admin/accounts/default-access', [\App\Http\Controllers\Api\AccountInventoryController::class, 'setDefault']);
        Route::get('/admin/accounts/{tenant}', [\App\Http\Controllers\Api\AccountInventoryController::class, 'show'])->whereNumber('tenant');
        Route::put('/admin/accounts/{tenant}', [\App\Http\Controllers\Api\AccountInventoryController::class, 'update'])->whereNumber('tenant');
        Route::put('/tenants/{tenant}/users/{user}/rights', [TenantUserController::class, 'rights']);
        // Profile pages (Dec 28 2026): clicking a traveller's, login's or account's name opens its profile.
        Route::get('/admin/profiles/accounts/{tenant}', [\App\Http\Controllers\Api\ProfileController::class, 'account'])->whereNumber('tenant');
        Route::put('/admin/profiles/accounts/{tenant}', [\App\Http\Controllers\Api\ProfileController::class, 'updateAccount'])->whereNumber('tenant');
        Route::delete('/admin/profiles/accounts/{tenant}', [\App\Http\Controllers\Api\ProfileController::class, 'deleteAccount'])->whereNumber('tenant');
        Route::get('/admin/profiles/users/{target}', [\App\Http\Controllers\Api\ProfileController::class, 'user'])->whereNumber('target');
        Route::delete('/admin/profiles/users/{target}', [\App\Http\Controllers\Api\ProfileController::class, 'deleteUser'])->whereNumber('target');
        Route::get('/admin/profiles/travellers/{passenger}', [\App\Http\Controllers\Api\ProfileController::class, 'traveller'])->whereNumber('passenger');
        // Full history behind each profile (bookings, wallet, payments, refunds, cancellations, deposits, commission, API keys).
        Route::get('/admin/profiles/accounts/{tenant}/history', [\App\Http\Controllers\Api\ProfileController::class, 'accountHistory'])->whereNumber('tenant');
        Route::get('/admin/profiles/users/{target}/history', [\App\Http\Controllers\Api\ProfileController::class, 'userHistory'])->whereNumber('target');
        Route::get('/admin/profiles/travellers/{passenger}/history', [\App\Http\Controllers\Api\ProfileController::class, 'travellerHistory'])->whereNumber('passenger');
        Route::put('/admin/profiles/travellers/{passenger}', [\App\Http\Controllers\Api\ProfileController::class, 'updateTraveller'])->whereNumber('passenger');
        // Phase 3: rewards, fare alerts, marketing tags.
        Route::get('/loyalty', [\App\Http\Controllers\Api\LoyaltyController::class, 'show']);
        Route::post('/loyalty/redeem', [\App\Http\Controllers\Api\LoyaltyController::class, 'redeem'])->middleware('throttle:10,1,post-loyalty-redeem');
        Route::get('/loyalty/bookings/{booking}', [\App\Http\Controllers\Api\LoyaltyController::class, 'bookingOptions'])->whereNumber('booking');
        Route::put('/loyalty/bookings/{booking}', [\App\Http\Controllers\Api\LoyaltyController::class, 'applyToBooking'])->whereNumber('booking')->middleware(['throttle:30,1,put-loyalty-bookings-booking', 'booking.lock']);
        Route::delete('/loyalty/bookings/{booking}', [\App\Http\Controllers\Api\LoyaltyController::class, 'applyToBooking'])->whereNumber('booking')->middleware('booking.lock');
        Route::get('/loyalty/programme', [\App\Http\Controllers\Api\LoyaltyController::class, 'programme']);
        Route::put('/loyalty/programme', [\App\Http\Controllers\Api\LoyaltyController::class, 'updateProgramme']);
        Route::get('/admin/loyalty', [\App\Http\Controllers\Api\LoyaltyController::class, 'adminOverview']);
        Route::get('/admin/loyalty/customers', [\App\Http\Controllers\Api\LoyaltyController::class, 'adminCustomers']);
        Route::post('/admin/loyalty/adjust', [\App\Http\Controllers\Api\LoyaltyController::class, 'adminAdjust'])->middleware('throttle:60,1,post-admin-loyalty-adjust');
        Route::get('/fare-alerts', [\App\Http\Controllers\Api\FareAlertController::class, 'index']);
        Route::post('/fare-alerts', [\App\Http\Controllers\Api\FareAlertController::class, 'store'])->middleware('throttle:20,1,post-fare-alerts');
        Route::delete('/fare-alerts/{id}', [\App\Http\Controllers\Api\FareAlertController::class, 'destroy'])->whereNumber('id');
        Route::get('/marketing-tags', [\App\Http\Controllers\Api\MarketingTagsController::class, 'show']);
        Route::put('/marketing-tags', [\App\Http\Controllers\Api\MarketingTagsController::class, 'update']);
        // Corporate travel.
        Route::get('/corporate/companies/{tenant}', [\App\Http\Controllers\Api\CorporateController::class, 'settings']);
        Route::put('/corporate/companies/{tenant}', [\App\Http\Controllers\Api\CorporateController::class, 'updateSettings']);
        Route::get('/corporate/companies/{tenant}/statement', [\App\Http\Controllers\Api\CorporateController::class, 'statement']);
        Route::get('/corporate/trip-requests', [\App\Http\Controllers\Api\CorporateController::class, 'index']);
        Route::post('/corporate/trip-requests', [\App\Http\Controllers\Api\CorporateController::class, 'store'])->middleware('throttle:30,1,post-corporate-trip-requests');
        Route::post('/corporate/trip-requests/{tripRequest}/{decision}', [\App\Http\Controllers\Api\CorporateController::class, 'decide'])->whereIn('decision', ['approve', 'reject']);
        Route::post('/corporate/trip-requests/{tripRequest}/link', [\App\Http\Controllers\Api\CorporateController::class, 'link']);
        // Fraud checks and offline / imported bookings.
        Route::get('/admin/fraud-flags', [\App\Http\Controllers\Api\FraudController::class, 'index']);
        Route::put('/admin/fraud-flags/{flag}', [\App\Http\Controllers\Api\FraudController::class, 'update']);
        Route::post('/offline-bookings', [\App\Http\Controllers\Api\OfflineBookingController::class, 'store'])->middleware('throttle:60,1,post-offline-bookings');
        Route::post('/offline-bookings/import', [\App\Http\Controllers\Api\OfflineBookingController::class, 'import'])->middleware('throttle:10,1,post-offline-bookings-import');
        Route::get('/offline-bookings/template', [\App\Http\Controllers\Api\OfflineBookingController::class, 'template']);
        // Content (banners, offers, FAQ, SEO) and agent applications.
        Route::get('/admin/content', [\App\Http\Controllers\Api\ContentController::class, 'adminIndex']);
        Route::post('/admin/content', [\App\Http\Controllers\Api\ContentController::class, 'store']);
        Route::put('/admin/content/{item}', [\App\Http\Controllers\Api\ContentController::class, 'update']);
        Route::delete('/admin/content/{item}', [\App\Http\Controllers\Api\ContentController::class, 'destroy']);
        Route::post('/admin/media', [\App\Http\Controllers\Api\ContentController::class, 'upload'])->middleware('throttle:30,1,post-admin-media');
        // Coupons: codes, offer banners and publishing them to the website (CRM).
        Route::get('/admin/coupons', [\App\Http\Controllers\Api\CouponAdminController::class, 'index']);
        Route::post('/admin/coupons', [\App\Http\Controllers\Api\CouponAdminController::class, 'store']);
        Route::put('/admin/coupons/{coupon}', [\App\Http\Controllers\Api\CouponAdminController::class, 'update']);
        Route::delete('/admin/coupons/{coupon}', [\App\Http\Controllers\Api\CouponAdminController::class, 'destroy']);
        Route::post('/admin/coupons/{coupon}/banner', [\App\Http\Controllers\Api\CouponAdminController::class, 'banner'])->middleware('throttle:30,1,post-admin-coupon-banner');
        Route::post('/admin/coupons/{coupon}/publish', [\App\Http\Controllers\Api\CouponAdminController::class, 'publish']);
        Route::post('/admin/coupons/{coupon}/unpublish', [\App\Http\Controllers\Api\CouponAdminController::class, 'unpublish']);
        Route::get('/admin/agent-applications', [\App\Http\Controllers\Api\AgentApplicationController::class, 'index']);
        Route::get('/admin/agent-applications/{id}', [\App\Http\Controllers\Api\AgentApplicationController::class, 'show'])->whereNumber('id');
        Route::post('/admin/agent-applications/{id}/approve', [\App\Http\Controllers\Api\AgentApplicationController::class, 'approve'])->whereNumber('id');
        Route::post('/admin/agent-applications/{id}/reject', [\App\Http\Controllers\Api\AgentApplicationController::class, 'reject'])->whereNumber('id');
        Route::get('/admin/kyc-documents/{doc}/file', [\App\Http\Controllers\Api\AgentApplicationController::class, 'file'])->whereNumber('doc');
        // Partner webhooks.
        Route::get('/webhooks', [\App\Http\Controllers\Api\WebhookController::class, 'index']);
        Route::post('/webhooks', [\App\Http\Controllers\Api\WebhookController::class, 'store']);
        Route::put('/webhooks/{webhook}', [\App\Http\Controllers\Api\WebhookController::class, 'update']);
        Route::delete('/webhooks/{webhook}', [\App\Http\Controllers\Api\WebhookController::class, 'destroy']);
        Route::post('/webhooks/{webhook}/test', [\App\Http\Controllers\Api\WebhookController::class, 'test'])->middleware('throttle:10,1,post-webhooks-webhook-test');
        Route::get('/webhooks/{webhook}/deliveries', [\App\Http\Controllers\Api\WebhookController::class, 'deliveries']);
        Route::post('/webhook-deliveries/{delivery}/retry', [\App\Http\Controllers\Api\WebhookController::class, 'retry'])->middleware('throttle:20,1,post-webhook-deliveries-delivery-retry');
        // Business reports (CSV with ?format=csv).
        Route::get('/business-reports/profit', [\App\Http\Controllers\Api\BusinessReportsController::class, 'profit']);
        Route::get('/business-reports/sales', [\App\Http\Controllers\Api\BusinessReportsController::class, 'sales']);
        Route::get('/business-reports/cancellations', [\App\Http\Controllers\Api\BusinessReportsController::class, 'cancellations']);
        Route::get('/business-reports/funnel', [\App\Http\Controllers\Api\BusinessReportsController::class, 'funnel']);
        Route::get('/business-reports/gstr1', [\App\Http\Controllers\Api\BusinessReportsController::class, 'gstr1']);
        Route::get('/business-reports/tcs', [\App\Http\Controllers\Api\BusinessReportsController::class, 'tcs']);
        Route::get('/business-reports/tds', [\App\Http\Controllers\Api\BusinessReportsController::class, 'tds']);

        Route::apiResource('tenants', TenantController::class)->only(['index', 'show', 'store']);
        Route::get('/tenants/{tenant}/users', [TenantUserController::class, 'index']);
        Route::post('/tenants/{tenant}/users', [TenantUserController::class, 'store']);
        Route::put('/tenants/{tenant}/users/{user}', [TenantUserController::class, 'update']);
        Route::post('/tenants/{tenant}/users/{user}/reset-password', [TenantUserController::class, 'resetPassword']);
        Route::post('/tenants/{tenant}/users/{user}/reset-two-factor', [TenantUserController::class, 'resetTwoFactor']);

        Route::get('/platform-settings', [PlatformSettingsController::class, 'show']);
        Route::put('/platform-settings', [PlatformSettingsController::class, 'update']);

        Route::get('/whitelabel/templates', [WhiteLabelController::class, 'templates']);
        Route::get('/tenants/{tenant}/whitelabel', [WhiteLabelController::class, 'show']);
        Route::put('/tenants/{tenant}/whitelabel', [WhiteLabelController::class, 'update']);
        Route::post('/tenants/{tenant}/whitelabel/verify-dns', [WhiteLabelController::class, 'verifyDns']);

        // White-label partner apps (Play Store / App Store), see MobileAppController.
        Route::get('/tenants/{tenant}/mobile-app', [\App\Http\Controllers\Api\MobileAppController::class, 'show']);
        Route::put('/tenants/{tenant}/mobile-app', [\App\Http\Controllers\Api\MobileAppController::class, 'update']);
        Route::post('/tenants/{tenant}/mobile-app/assets', [\App\Http\Controllers\Api\MobileAppController::class, 'upload'])->middleware('throttle:30,1,post-tenants-tenant-mobile-app-assets');
        Route::delete('/tenants/{tenant}/mobile-app/screenshots/{media}', [\App\Http\Controllers\Api\MobileAppController::class, 'removeScreenshot'])->whereNumber('media');
        Route::post('/tenants/{tenant}/mobile-app/submit', [\App\Http\Controllers\Api\MobileAppController::class, 'submit'])->middleware('throttle:10,1,post-tenants-tenant-mobile-app-submit');
        Route::get('/tenants/{tenant}/mobile-app/build-config', [\App\Http\Controllers\Api\MobileAppController::class, 'buildConfig']);
        Route::get('/admin/mobile-apps', [\App\Http\Controllers\Api\MobileAppController::class, 'index']);

        // An API Partner tenant's own "FyndMyTrip Connect API" credentials —
        // see ApiPartnerCredentialController's docblock. Deliberately a
        // separate resource from /whitelabel above: an API Partner has no
        // storefront to theme, it has credentials to integrate with.
        Route::get('/tenants/{tenant}/api-credentials', [ApiPartnerCredentialController::class, 'index']);
        Route::post('/tenants/{tenant}/api-credentials', [ApiPartnerCredentialController::class, 'store']);
        Route::put('/tenants/{tenant}/api-credentials/{credential}', [ApiPartnerCredentialController::class, 'update']);
        Route::post('/tenants/{tenant}/api-credentials/{credential}/regenerate-secret', [ApiPartnerCredentialController::class, 'regenerateSecret']);
        Route::delete('/tenants/{tenant}/api-credentials/{credential}', [ApiPartnerCredentialController::class, 'destroy']);


        // Analytics & operations hub: analytics, global search (Ctrl+K) and
        // the group desk (every group request, all services).
        Route::get('/analytics/overview', [\App\Http\Controllers\Api\AnalyticsController::class, 'overview']);
        Route::get('/admin/search', \App\Http\Controllers\Api\GlobalSearchController::class)->middleware('throttle:60,1,get-admin-search');
        Route::get('/group-desk', [\App\Http\Controllers\Api\GroupDeskController::class, 'desk']);

        Route::get('/reports/summary', [ReportsController::class, 'summary']);
        Route::get('/reports/bookings', [ReportsController::class, 'bookings']);
        Route::get('/reports/bookings/{booking}', [ReportsController::class, 'bookingDetail']);
        Route::post('/reports/bookings/{booking}/status', [ReportsController::class, 'updateBookingStatus']);
        Route::post('/reports/bookings/{booking}/notes', [ReportsController::class, 'addBookingNote']);
        Route::get('/reports/bookings/{booking}/cancellation-quote', [ReportsController::class, 'cancellationQuote']);
        Route::post('/reports/bookings/{booking}/refunds', [ReportsController::class, 'initiateRefund'])->middleware('booking.lock');
        Route::post('/reports/bookings/{booking}/refunds/{refund}/complete', [ReportsController::class, 'completeRefund'])->middleware('booking.lock');
        Route::post('/reports/bookings/{booking}/refunds/{refund}/fail', [ReportsController::class, 'failRefund']);
        Route::get('/reports/traveller-cancellations', [\App\Http\Controllers\Api\PassengerCancellationController::class, 'index']);
        Route::post('/reports/traveller-cancellations/{id}/confirm', [\App\Http\Controllers\Api\PassengerCancellationController::class, 'confirm'])->whereNumber('id');
        Route::post('/reports/traveller-cancellations/{id}/reject', [\App\Http\Controllers\Api\PassengerCancellationController::class, 'reject'])->whereNumber('id');
        Route::post('/reports/bookings/{booking}/reschedule', [ReportsController::class, 'reschedule']);
        Route::post('/reports/bookings/{booking}/reissue', [ReportsController::class, 'reissue']);
        Route::get('/reports/payments', [ReportsController::class, 'payments']);
        Route::get('/reports/ledger', [ReportsController::class, 'ledger']);
        // Booking activity and accounts (Dec 26): full timeline per booking, money statement, supplier refunds.
        Route::get('/admin/bookings/lookup', [\App\Http\Controllers\Api\BookingAccountsController::class, 'lookup']);
        Route::get('/admin/bookings/{booking}/activity', [\App\Http\Controllers\Api\BookingAccountsController::class, 'activity'])->whereNumber('booking');
        Route::post('/admin/bookings/{booking}/supplier-lines', [\App\Http\Controllers\Api\BookingAccountsController::class, 'addLine'])->whereNumber('booking');
        Route::post('/admin/supplier-lines/{line}/settle', [\App\Http\Controllers\Api\BookingAccountsController::class, 'settle'])->whereNumber('line');
        Route::get('/admin/booking-accounts', [\App\Http\Controllers\Api\BookingAccountsController::class, 'index']);
        Route::get('/admin/booking-accounts/supplier-dues', [\App\Http\Controllers\Api\BookingAccountsController::class, 'supplierDues']);
        Route::get('/admin/booking-accounts/settings', [\App\Http\Controllers\Api\BookingAccountsController::class, 'settingsShow']);
        Route::put('/admin/booking-accounts/settings', [\App\Http\Controllers\Api\BookingAccountsController::class, 'settingsUpdate']);
        Route::get('/reports/commission-statement', [ReportsController::class, 'commissionStatement']);

        Route::get('/report-schedules', [ReportScheduleController::class, 'index']);
        Route::post('/report-schedules', [ReportScheduleController::class, 'store']);
        Route::put('/report-schedules/{reportSchedule}', [ReportScheduleController::class, 'update']);
        Route::delete('/report-schedules/{reportSchedule}', [ReportScheduleController::class, 'destroy']);
        Route::post('/report-schedules/{reportSchedule}/send-now', [ReportScheduleController::class, 'sendNow']);

        // "Amendment / support ticket" module — raise a correction/query
        // against a specific booking, assign it to an agent/staff, and
        // converse until it's solved. See SupportTicketController.
        Route::get('/support-tickets', [SupportTicketController::class, 'index']);
        Route::post('/support-tickets', [SupportTicketController::class, 'store']);
        Route::get('/support-tickets/assignable-users', [SupportTicketController::class, 'assignableUsers']);
        Route::get('/support-tickets/{ticket}', [SupportTicketController::class, 'show']);
        Route::patch('/support-tickets/{ticket}', [SupportTicketController::class, 'update']);
        Route::post('/support-tickets/{ticket}/replies', [SupportTicketController::class, 'reply']);

        Route::get('/wallet', [WalletController::class, 'me']);
        Route::get('/wallet/statement', [WalletController::class, 'statement']);
        Route::post('/wallet/topup', [WalletController::class, 'topup']);
        Route::get('/wallet/tenant', [WalletController::class, 'tenantWallet']);
        Route::get('/wallet/tenant/statement', [WalletController::class, 'tenantStatement']);

        // Offline payment capture — "Capture offline payment request from
        // partners, Agents, API, Whitelable ... verify and approve or
        // reject." See OfflinePaymentController/Service.
        Route::get('/offline-payments', [OfflinePaymentController::class, 'index']);
        Route::post('/offline-payments', [OfflinePaymentController::class, 'store']);
        Route::get('/offline-payments/form-options', [OfflinePaymentController::class, 'formOptions']);
        Route::get('/offline-payments/{offlinePayment}', [OfflinePaymentController::class, 'show']);
        Route::post('/offline-payments/{offlinePayment}/approve', [OfflinePaymentController::class, 'approve']);
        Route::post('/offline-payments/{offlinePayment}/reject', [OfflinePaymentController::class, 'reject']);
        Route::get('/offline-payments/{offlinePayment}/attachments/{attachment}', [OfflinePaymentController::class, 'downloadAttachment']);

        // Two-step money approval: staff ask, a money.check login checks, a
        // super admin approves. See MoneyApprovalService.
        Route::get('/money-approvals', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'index']);
        Route::get('/money-approvals/checkers', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'checkers']);
        Route::put('/money-approvals/checkers/{user}', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'setChecker']);
        Route::post('/money-approvals/{moneyApproval}/check', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'check'])->middleware('throttle:60,1,post-money-approval-check');
        Route::post('/money-approvals/{moneyApproval}/approve', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'approve'])->middleware('throttle:60,1,post-money-approval-approve');
        Route::post('/money-approvals/{moneyApproval}/reject', [\App\Http\Controllers\Api\MoneyApprovalController::class, 'reject'])->middleware('throttle:60,1,post-money-approval-reject');

        // Credit system — "enable credit system to partners, Agents, API,
        // Whitelable, Sub Agents, Corporates ... fix the limit." See
        // CreditController/Wallet::debitFloor().
        Route::get('/credit', [CreditController::class, 'index']);
        Route::get('/credit/{targetUser}', [CreditController::class, 'show']);
        Route::patch('/credit/{targetUser}', [CreditController::class, 'update']);
        Route::post('/credit/{targetUser}/interest/charge', [CreditController::class, 'chargeInterest']);
        Route::post('/credit/{targetUser}/interest/waive', [CreditController::class, 'waiveInterest']);

        // Staff roles and daily limits for a partner's own logins (Dec 31 2026, gaps-4).
        Route::get('/partner-staff', [\App\Http\Controllers\Api\PartnerStaffController::class, 'index']);
        Route::put('/partner-staff/{user}', [\App\Http\Controllers\Api\PartnerStaffController::class, 'update']);

        // Manage bookings, saved filters and the download centre (Dec 31 2026, gaps-3).
        Route::get('/booking-finder', [\App\Http\Controllers\Api\Bookings\BookingFinderController::class, 'index']);
        Route::get('/booking-finder/counts', [\App\Http\Controllers\Api\Bookings\BookingFinderController::class, 'counts']);
        Route::put('/booking-finder/{booking}/travellers/{passenger}', [\App\Http\Controllers\Api\Bookings\BookingFinderController::class, 'updateTraveller'])->whereNumber(['booking', 'passenger']);
        Route::put('/booking-finder/{booking}/pcc', [\App\Http\Controllers\Api\Bookings\BookingFinderController::class, 'updatePcc'])->whereNumber('booking');
        Route::get('/saved-filters', [\App\Http\Controllers\Api\Bookings\SavedFilterController::class, 'index']);
        Route::post('/saved-filters', [\App\Http\Controllers\Api\Bookings\SavedFilterController::class, 'store']);
        Route::delete('/saved-filters/{filter}', [\App\Http\Controllers\Api\Bookings\SavedFilterController::class, 'destroy'])->whereNumber('filter');
        Route::get('/downloads', [\App\Http\Controllers\Api\Bookings\DownloadCentreController::class, 'index']);
        Route::get('/downloads/kinds', [\App\Http\Controllers\Api\Bookings\DownloadCentreController::class, 'kinds']);
        Route::post('/downloads', [\App\Http\Controllers\Api\Bookings\DownloadCentreController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/downloads/{download}/file', [\App\Http\Controllers\Api\Bookings\DownloadCentreController::class, 'file'])->whereNumber('download');

        // gaps-5 (Dec 31 2026): partner earnings, GSTR-2B match, suggested credit limits.
        Route::get('/my-earnings', [\App\Http\Controllers\Api\PartnerFinance\PartnerInsightsController::class, 'earnings']);
        Route::get('/gst-match', [\App\Http\Controllers\Api\PartnerFinance\PartnerInsightsController::class, 'gstMatch']);
        Route::post('/gst-match', [\App\Http\Controllers\Api\PartnerFinance\PartnerInsightsController::class, 'gstMatch'])->middleware('throttle:20,1');
        Route::get('/credit-suggestions', [\App\Http\Controllers\Api\PartnerFinance\PartnerInsightsController::class, 'creditSuggestions']);

        // Staff mailbox (Dec 31 2026): each login's own webmail inside the portal (MailboxController).
        Route::prefix('mailbox')->controller(\App\Http\Controllers\Api\MailboxController::class)->group(function () {
            Route::get('/settings', 'settings');
            Route::put('/settings', 'saveOwn')->middleware('throttle:10,1');
            Route::delete('/settings', 'deleteOwn');
            Route::get('/accounts', 'accounts');
            Route::put('/accounts/{user}', 'saveFor')->whereNumber('user')->middleware('throttle:20,1');
            Route::delete('/accounts/{user}', 'deleteFor')->whereNumber('user');
            Route::match(['get', 'put'], '/defaults', 'defaults');
            Route::get('/folders', 'folders')->middleware('throttle:60,1');
            Route::get('/messages', 'messages')->middleware('throttle:120,1');
            Route::get('/messages/{uid}', 'show')->whereNumber('uid')->middleware('throttle:120,1');
            Route::get('/messages/{uid}/attachments/{index}', 'attachment')->whereNumber(['uid', 'index']);
            Route::post('/messages/{uid}/flags', 'flags')->whereNumber('uid');
            Route::post('/messages/{uid}/move', 'move')->whereNumber('uid');
            Route::delete('/messages/{uid}', 'destroy')->whereNumber('uid');
            Route::post('/send', 'send')->middleware('throttle:30,1');
        });

        // The bell in the portal header (Dec 31 2026, gaps-2): every login's own notifications.
        Route::get('/notifications', [\App\Http\Controllers\Api\NotificationBellController::class, 'index']);
        Route::get('/notifications/count', [\App\Http\Controllers\Api\NotificationBellController::class, 'count']);
        Route::post('/notifications/read-all', [\App\Http\Controllers\Api\NotificationBellController::class, 'readAll']);
        Route::post('/notifications/{notification}/read', [\App\Http\Controllers\Api\NotificationBellController::class, 'read'])->whereNumber('notification');

        // Partner finance gaps from the TripJack comparison (Dec 31 2026, gaps-1):
        // credit bills with ageing, GST on commission, TDS centre, low balance alert, account manager.
        Route::get('/credit-bills', [\App\Http\Controllers\Api\PartnerFinance\CreditBillController::class, 'index']);
        Route::get('/credit-bills/overview', [\App\Http\Controllers\Api\PartnerFinance\CreditBillController::class, 'overview']);
        Route::get('/gst-claims', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'index']);
        Route::post('/gst-claims/build', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'build']);
        Route::get('/gst-claims/{claim}', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'show'])->whereNumber('claim');
        Route::post('/gst-claims/{claim}/invoice', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'uploadInvoice'])->whereNumber('claim');
        Route::get('/gst-claims/{claim}/invoice', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'invoice'])->whereNumber('claim');
        Route::post('/gst-claims/{claim}/approve', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'approve'])->whereNumber('claim');
        Route::post('/gst-claims/{claim}/reject', [\App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'reject'])->whereNumber('claim');
        Route::get('/tds-centre', [\App\Http\Controllers\Api\PartnerFinance\TdsCentreController::class, 'index']);
        Route::get('/tds-centre/partners', [\App\Http\Controllers\Api\PartnerFinance\TdsCentreController::class, 'partners']);
        Route::post('/tds-centre/certificates', [\App\Http\Controllers\Api\PartnerFinance\TdsCentreController::class, 'upload']);
        Route::get('/tds-centre/certificates/{certificate}', [\App\Http\Controllers\Api\PartnerFinance\TdsCentreController::class, 'download'])->whereNumber('certificate');
        Route::get('/partner-dashboard/extras', [\App\Http\Controllers\Api\PartnerFinance\PartnerDashboardController::class, 'extras']);
        Route::put('/wallet/low-balance-alert', [\App\Http\Controllers\Api\PartnerFinance\PartnerDashboardController::class, 'setLowBalance']);
        Route::get('/account-managers', [\App\Http\Controllers\Api\PartnerFinance\PartnerDashboardController::class, 'managers']);
        Route::put('/tenants/{tenant}/account-manager', [\App\Http\Controllers\Api\PartnerFinance\PartnerDashboardController::class, 'setAccountManager']);

        // Flight group bookings, staff-quoted flow — "These group bookings
        // only shown to b2b not to b2c users." See GroupBookingController/
        // Service/Request. (The other agreed flow, instant bulk booking, is
        // just the existing /flights/bookings hold()/confirm() path with a
        // higher passenger cap for non-customer roles — no new routes.)
        Route::get('/group-bookings', [GroupBookingController::class, 'index']);
        Route::post('/group-bookings', [GroupBookingController::class, 'store']);
        Route::get('/group-bookings/{groupBooking}', [GroupBookingController::class, 'show']);
        Route::post('/group-bookings/{groupBooking}/quote', [GroupBookingController::class, 'quote']);
        Route::post('/group-bookings/{groupBooking}/accept', [GroupBookingController::class, 'acceptQuote']);
        Route::post('/group-bookings/{groupBooking}/cancel', [GroupBookingController::class, 'cancel']);
        Route::post('/group-bookings/{groupBooking}/name-list', [GroupBookingController::class, 'submitNameList']);
        Route::post('/group-bookings/{groupBooking}/reject', [GroupBookingController::class, 'reject']);
        Route::post('/group-bookings/{groupBooking}/expire', [GroupBookingController::class, 'markExpired']);
        Route::post('/group-bookings/{groupBooking}/finalize', [GroupBookingController::class, 'finalize']);

        // Hotel group bookings, staff-quoted flow — the hotel counterpart
        // to Flight Group Bookings above, same "b2b only" rule. See
        // HotelGroupBookingController/Service/Request. (The other agreed
        // flow, instant bulk booking, is just the existing /hotels/... hold()/
        // confirm() path with a higher rooms/guests cap for non-customer
        // roles — no new routes; see HotelBookingController::MAX_ROOMS_B2B_BULK.)
        Route::get('/hotel-group-bookings', [HotelGroupBookingController::class, 'index']);
        Route::post('/hotel-group-bookings', [HotelGroupBookingController::class, 'store']);
        Route::get('/hotel-group-bookings/{hotelGroupBooking}', [HotelGroupBookingController::class, 'show']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/quote', [HotelGroupBookingController::class, 'quote']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/accept', [HotelGroupBookingController::class, 'acceptQuote']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/cancel', [HotelGroupBookingController::class, 'cancel']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/rooming-list', [HotelGroupBookingController::class, 'submitRoomingList']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/reject', [HotelGroupBookingController::class, 'reject']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/expire', [HotelGroupBookingController::class, 'markExpired']);
        Route::post('/hotel-group-bookings/{hotelGroupBooking}/finalize', [HotelGroupBookingController::class, 'finalize']);

        // "Where is the booking history then?" — every module's bookings
        // for the logged-in user, in one list (see MyBookingsController).
        Route::get('/my-bookings', [MyBookingsController::class, 'index']);
        Route::get('/my-bookings/{booking}/cancellation-quote', [\App\Http\Controllers\Api\MyBookingCancellationController::class, 'quote']);
        Route::get('/manage-booking/{booking}', [\App\Http\Controllers\Api\ManageBookingController::class, 'show'])->whereNumber('booking');
        Route::post('/my-bookings/{booking}/cancel', [\App\Http\Controllers\Api\MyBookingCancellationController::class, 'cancel'])->middleware('booking.lock');
        // Cancel some travellers (Dec 30): the booker asks, staff confirm the refund with the supplier.
        Route::get('/my-bookings/{booking}/travellers/cancel-quote', [\App\Http\Controllers\Api\PassengerCancellationController::class, 'quote'])->whereNumber('booking');
        Route::post('/my-bookings/{booking}/travellers/cancel', [\App\Http\Controllers\Api\PassengerCancellationController::class, 'cancel'])->whereNumber('booking')->middleware('booking.lock');
        // Manage trip: web check-in / flight status links, refund tracker, change requests.
        // Quotations (agents, partners, staff): build, share, track.
        Route::get('/quotes', [\App\Http\Controllers\Api\QuoteController::class, 'index']);
        Route::post('/quotes', [\App\Http\Controllers\Api\QuoteController::class, 'store'])->middleware('throttle:60,1,post-quotes');
        Route::get('/quotes/{id}', [\App\Http\Controllers\Api\QuoteController::class, 'show'])->whereNumber('id');
        Route::put('/quotes/{id}', [\App\Http\Controllers\Api\QuoteController::class, 'update'])->whereNumber('id');
        Route::delete('/quotes/{id}', [\App\Http\Controllers\Api\QuoteController::class, 'destroy'])->whereNumber('id');
        Route::post('/quotes/{id}/duplicate', [\App\Http\Controllers\Api\QuoteController::class, 'duplicate'])->whereNumber('id');
        Route::post('/quotes/{id}/send', [\App\Http\Controllers\Api\QuoteController::class, 'send'])->whereNumber('id')->middleware('throttle:30,1,post-quotes-id-send');
        Route::get('/quotes/{id}/pdf', [\App\Http\Controllers\Api\QuoteController::class, 'pdf'])->whereNumber('id');
        Route::get('/my-bookings/{booking}/manage', [\App\Http\Controllers\Api\ManageTripController::class, 'show'])->whereNumber('booking');
        Route::post('/my-bookings/{booking}/change-requests', [\App\Http\Controllers\Api\ManageTripController::class, 'requestChange'])->whereNumber('booking')->middleware('throttle:20,1,post-my-bookings-booking-change-requests');
        // Saved travellers (co-travellers) for one-tap checkout.
        Route::get('/admin/passport-scans', [\App\Http\Controllers\Api\PassportScanController::class, 'index']);
        Route::get('/my/travellers', [\App\Http\Controllers\Api\SavedTravellerController::class, 'index']);
        Route::post('/my/travellers', [\App\Http\Controllers\Api\SavedTravellerController::class, 'store'])->middleware('throttle:60,1,post-my-travellers');
        Route::put('/my/travellers/{id}', [\App\Http\Controllers\Api\SavedTravellerController::class, 'update'])->whereNumber('id');
        Route::post('/my/travellers/{id}/used', [\App\Http\Controllers\Api\SavedTravellerController::class, 'touch'])->whereNumber('id');
        Route::delete('/my/travellers/{id}', [\App\Http\Controllers\Api\SavedTravellerController::class, 'destroy'])->whereNumber('id');
        // Reviews of finished trips and the wishlist (with package price-drop emails).
        Route::get('/my/reviews', [\App\Http\Controllers\Api\ReviewController::class, 'my']);
        Route::post('/my/reviews', [\App\Http\Controllers\Api\ReviewController::class, 'store'])->middleware('throttle:20,1,post-my-reviews');
        Route::put('/my/reviews/{id}', [\App\Http\Controllers\Api\ReviewController::class, 'update'])->whereNumber('id')->middleware('throttle:20,1,put-my-reviews-id');
        Route::get('/my/wishlist', [\App\Http\Controllers\Api\WishlistController::class, 'index']);
        Route::post('/my/wishlist', [\App\Http\Controllers\Api\WishlistController::class, 'store'])->middleware('throttle:60,1,post-my-wishlist');
        Route::patch('/my/wishlist/{id}', [\App\Http\Controllers\Api\WishlistController::class, 'update'])->whereNumber('id');
        Route::delete('/my/wishlist/{id}', [\App\Http\Controllers\Api\WishlistController::class, 'destroy'])->whereNumber('id');
        Route::get('/admin/reviews', [\App\Http\Controllers\Api\ReviewController::class, 'adminIndex']);
        Route::put('/admin/reviews/{id}', [\App\Http\Controllers\Api\ReviewController::class, 'moderate'])->whereNumber('id');

        // Platform Roadmap Phase 7 — "Invoices, generated per booking, per
        // user... visible under that user's own login, not just to
        // staff." One generic endpoint for every module (see
        // InvoiceController) rather than one per booking controller.
        Route::get('/bookings/{booking}/invoice.pdf', [InvoiceController::class, 'show']);

        // "One payment history view... reused by every role" (Platform
        // Roadmap Phase 4) — see MyPaymentsController.
        Route::get('/my-payments', [MyPaymentsController::class, 'index']);

        // "Recent searches remembered per user underneath the search box"
        // (Platform Roadmap Phase 4) — every module's search page reads
        // and writes this same pair of endpoints (see RecentSearchController).
        Route::get('/recent-searches', [RecentSearchController::class, 'index']);
        Route::post('/recent-searches', [RecentSearchController::class, 'store']);

        Route::post('/coupons/validate', [CouponController::class, 'validateCoupon']);

        Route::get('/flights/bookings', [FlightBookingController::class, 'index']);
        // /flights/search itself is now registered publicly, above, outside
        // this auth:sanctum group — see that route's comment.
        Route::get('/flights/ancillary-catalog', [FlightBookingController::class, 'ancillaryCatalog']);
        Route::post('/flights/bookings', [FlightBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/flights/bookings/{booking}', [FlightBookingController::class, 'show']);
        Route::get('/flights/bookings/{booking}/ticket.pdf', [FlightBookingController::class, 'ticketPdf']);
        Route::get('/flights/bookings/{booking}/seatmap', [FlightBookingController::class, 'seatMap']);
        Route::post('/flights/bookings/{booking}/extras', [FlightBookingController::class, 'extras']);
        Route::post('/flights/bookings/{booking}/coupon', [FlightBookingController::class, 'applyCoupon'])->middleware('booking.lock');
        Route::delete('/flights/bookings/{booking}/coupon', [FlightBookingController::class, 'removeCoupon'])->middleware('booking.lock');
        Route::post('/flights/bookings/{booking}/confirm', [FlightBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/flights/bookings/{booking}/pay', [FlightBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);

        Route::apiResource('cashback-rules', CashbackRuleController::class)->only(['index', 'store', 'update', 'destroy']);
        // Registered before the apiResource so 'options'/'preview' aren't
        // swallowed by the {markup_rule} wildcard.
        Route::get('/markup-rules/options', [MarkupRuleController::class, 'options']);
        Route::post('/markup-rules/preview', [MarkupRuleController::class, 'preview']);
        Route::apiResource('markup-rules', MarkupRuleController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('commission-rules', CommissionRuleController::class)->only(['index', 'store', 'update', 'destroy']);
        // Partner pricing and finance (PartnerFinanceController / OwnMarkupController).
        Route::get('/markup-rules/{markup_rule}/history', [MarkupRuleController::class, 'history'])->whereNumber('markup_rule');
        Route::put('/markup-rules/{markup_rule}/traveller-types', [MarkupRuleController::class, 'travellerTypes'])->whereNumber('markup_rule');
        Route::get('/commission-rules/{commission_rule}/history', [CommissionRuleController::class, 'history'])->whereNumber('commission_rule');
        Route::get('/own-markup-rules', [\App\Http\Controllers\Api\OwnMarkupController::class, 'index']);
        Route::post('/own-markup-rules', [\App\Http\Controllers\Api\OwnMarkupController::class, 'store']);
        Route::put('/own-markup-rules/{ownMarkupRule}', [\App\Http\Controllers\Api\OwnMarkupController::class, 'update'])->whereNumber('ownMarkupRule');
        Route::delete('/own-markup-rules/{ownMarkupRule}', [\App\Http\Controllers\Api\OwnMarkupController::class, 'destroy'])->whereNumber('ownMarkupRule');
        Route::get('/own-markup-rules/{ownMarkupRule}/history', [\App\Http\Controllers\Api\OwnMarkupController::class, 'history'])->whereNumber('ownMarkupRule');
        Route::get('/bookings/{booking}/customer-price', [\App\Http\Controllers\Api\OwnMarkupController::class, 'bookingPrice'])->whereNumber('booking');
        Route::put('/bookings/{booking}/customer-markup', [\App\Http\Controllers\Api\OwnMarkupController::class, 'setBookingMarkup'])->whereNumber('booking');
        Route::post('/admin/partners/onboard', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'onboard']);
        Route::get('/admin/booking-queue', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'queue']);
        Route::get('/admin/supplier-balances', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'supplierBalances']);
        Route::get('/admin/wallet-balances', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'walletBalances']);
        Route::get('/admin/reconciliation', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'reconciliation']);
        Route::get('/admin/finance-settings', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'settings']);
        Route::put('/admin/finance-settings', [\App\Http\Controllers\Api\PartnerFinanceController::class, 'updateSettings']);

        // Partner gateways: each partner uses our payment / SMS / WhatsApp /
        // email accounts or its own (PartnerGatewayController).
        Route::get('/my/gateways', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'myShow']);
        Route::put('/my/gateways/settings', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'myUpdateSettings']);
        Route::post('/my/gateways/payment', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'mySavePayment'])->middleware('throttle:20,1,post-my-gateways-payment');
        Route::post('/my/gateways/messaging', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'mySaveMessaging'])->middleware('throttle:20,1,post-my-gateways-messaging');
        Route::post('/my/gateways/{kind}/{id}/test', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'myTest'])->whereNumber('id')->middleware('throttle:10,1,post-my-gateways-kind-id-test');
        Route::delete('/my/gateways/{kind}/{id}', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'myRemove'])->whereNumber('id');
        Route::get('/my/gateway-settlements', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'mySettlements']);
        Route::get('/admin/partner-gateways', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminIndex']);
        Route::get('/admin/partner-gateways/{tenant}', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminShow'])->whereNumber('tenant');
        Route::put('/admin/partner-gateways/{tenant}/settings', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminUpdateSettings'])->whereNumber('tenant');
        Route::post('/admin/partner-gateways/{tenant}/payment', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminSavePayment'])->whereNumber('tenant')->middleware('throttle:30,1,post-admin-partner-gateways-tenant-payment');
        Route::post('/admin/partner-gateways/{tenant}/messaging', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminSaveMessaging'])->whereNumber('tenant')->middleware('throttle:30,1,post-admin-partner-gateways-tenant-messaging');
        Route::post('/admin/partner-gateways/{tenant}/{kind}/{id}/test', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminTest'])->whereNumber('tenant')->whereNumber('id')->middleware('throttle:20,1,post-admin-partner-gateways-tenant-kind-id-test');
        Route::delete('/admin/partner-gateways/{tenant}/{kind}/{id}', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminRemove'])->whereNumber('tenant')->whereNumber('id');
        Route::get('/admin/gateway-settlements', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminSettlements']);
        Route::post('/admin/gateway-settlements/{settlement}/mark-paid', [\App\Http\Controllers\Api\PartnerGatewayController::class, 'adminMarkSettled'])->whereNumber('settlement');
        Route::apiResource('cancellation-policies', CancellationPolicyController::class)->only(['index', 'store', 'update', 'destroy']);
        // International card markup (Stripe): extra margin per service / currency.
        // Payment charges passed to the customer, and payment page offers (Dec 28 2026).
        // Airline name rules (Dec 31 2026): passports with only one name.
        Route::get('/admin/airline-name-rules', [\App\Http\Controllers\Api\AirlineNameRuleController::class, 'index']);
        Route::post('/admin/airline-name-rules', [\App\Http\Controllers\Api\AirlineNameRuleController::class, 'store']);
        Route::put('/admin/airline-name-rules/{airlineNameRule}', [\App\Http\Controllers\Api\AirlineNameRuleController::class, 'update'])->whereNumber('airlineNameRule');
        Route::delete('/admin/airline-name-rules/{airlineNameRule}', [\App\Http\Controllers\Api\AirlineNameRuleController::class, 'destroy'])->whereNumber('airlineNameRule');
        Route::get('/admin/payment-charges', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'index']);
        Route::put('/admin/payment-charges/settings', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'settings']);
        Route::post('/admin/payment-charges/preview', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'preview']);
        Route::post('/admin/payment-charge-rules', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'store']);
        Route::put('/admin/payment-charge-rules/{paymentChargeRule}', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'update'])->whereNumber('paymentChargeRule');
        Route::delete('/admin/payment-charge-rules/{paymentChargeRule}', [\App\Http\Controllers\Api\PaymentChargeAdminController::class, 'destroy'])->whereNumber('paymentChargeRule');
        Route::get('/admin/payment-offers', [\App\Http\Controllers\Api\PaymentOfferAdminController::class, 'index']);
        Route::post('/admin/payment-offers', [\App\Http\Controllers\Api\PaymentOfferAdminController::class, 'store']);
        Route::put('/admin/payment-offers/{paymentOffer}', [\App\Http\Controllers\Api\PaymentOfferAdminController::class, 'update'])->whereNumber('paymentOffer');
        Route::delete('/admin/payment-offers/{paymentOffer}', [\App\Http\Controllers\Api\PaymentOfferAdminController::class, 'destroy'])->whereNumber('paymentOffer');
        Route::put('/admin/coupons/{coupon}/extras', [\App\Http\Controllers\Api\PaymentOfferAdminController::class, 'couponExtras'])->whereNumber('coupon');
        Route::post('/admin/card-fee-rules/preview', [\App\Http\Controllers\Api\CardFeeRuleController::class, 'preview']);
        Route::get('/admin/card-fee-rules', [\App\Http\Controllers\Api\CardFeeRuleController::class, 'index']);
        Route::post('/admin/card-fee-rules', [\App\Http\Controllers\Api\CardFeeRuleController::class, 'store']);
        Route::put('/admin/card-fee-rules/{cardFeeRule}', [\App\Http\Controllers\Api\CardFeeRuleController::class, 'update'])->whereNumber('cardFeeRule');
        Route::delete('/admin/card-fee-rules/{cardFeeRule}', [\App\Http\Controllers\Api\CardFeeRuleController::class, 'destroy'])->whereNumber('cardFeeRule');
        Route::apiResource('payment-method-routes', PaymentMethodRouteController::class)->only(['index', 'store', 'update', 'destroy']);
        // Supplier routing: which supplier serves which service, priority,
        // airline rules, lowest-price merging, live price comparison.
        Route::get('/admin/supplier-routing', [\App\Http\Controllers\Api\SupplierRoutingController::class, 'index']);
        Route::post('/admin/supplier-routing/compare', [\App\Http\Controllers\Api\SupplierRoutingController::class, 'compare']);
        Route::put('/admin/supplier-routing/{module}', [\App\Http\Controllers\Api\SupplierRoutingController::class, 'update'])->where('module', '[a-z]+');
        Route::delete('/admin/supplier-routing/{module}', [\App\Http\Controllers\Api\SupplierRoutingController::class, 'destroy'])->where('module', '[a-z]+');
        Route::apiResource('supplier-connections', SupplierConnectionController::class)->only(['index', 'store', 'update', 'destroy'])
            // The controller takes $tenantSupplierConfig, so bind {tenantSupplierConfig}; with the default {supplier_connection} edit and disconnect always got 403.
            ->parameters(['supplier-connections' => 'tenantSupplierConfig']);
        Route::apiResource('payment-gateway-configs', PaymentGatewayConfigController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('notification-gateway-configs', NotificationGatewayConfigController::class)->only(['index', 'store', 'update', 'destroy']);
        // Own inventory — dedicated model/table/controller per Product
        // Module (see task "Build the super product"), replacing the old
        // single generic 'inventory-items' endpoint.
        Route::apiResource('inventory/flights', FlightInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/hotels', HotelInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/buses', BusInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/cabs', CabInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/insurance', InsuranceInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/cruises', CruiseInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::apiResource('inventory/activities', ActivityInventoryItemController::class)->only(['index', 'store', 'update', 'destroy']);

        // Manual/offline booking creation against a tenant's own inventory
        // allotment — "create the dummy/test hotels bus for booking test.
        // once API integrated then we will get real API" (Hotel/Bus have
        // no live supplier search+booking engine yet, see Task #116).
        Route::post('/inventory/hotels/{hotelInventoryItem}/bookings', [HotelBookingController::class, 'store']);
        Route::get('/hotels/bookings/{booking}/voucher.pdf', [HotelBookingController::class, 'voucherPdf']);
        Route::post('/inventory/buses/{busInventoryItem}/bookings', [BusBookingController::class, 'store']);
        Route::get('/bus/bookings/{booking}/ticket.pdf', [BusBookingController::class, 'ticketPdf']);

        // Phase 3's real Bus booking flow — hold -> confirm/pay, mirroring
        // the /flights/* endpoints above (see BusBookingController).
        // search()/seatMap() are now public — see the guest-accessible
        // /bus/search and /bus/seatmap routes above, alongside
        // /flights/search.
        Route::post('/bus/bookings', [BusBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/bus/bookings/{booking}', [BusBookingController::class, 'show']);
        Route::post('/bus/bookings/{booking}/confirm', [BusBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/bus/bookings/{booking}/pay', [BusBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);

        // Phase 3's real Hotel booking flow — hold -> confirm/pay, mirroring
        // the /bus/* endpoints above (see HotelBookingController). search()
        // is now public — see the guest-accessible /hotels/search route
        // above, alongside /flights/search.
        Route::post('/hotels/bookings', [HotelBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/hotels/bookings/{booking}', [HotelBookingController::class, 'show']);
        Route::post('/hotels/bookings/{booking}/confirm', [HotelBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/hotels/bookings/{booking}/pay', [HotelBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);

        // Phase 3's real Cab booking flow — hold -> confirm/pay, mirroring
        // the /bus/* and /hotels/* endpoints above (see
        // CabBookingController). No legacy store()/ticket-tool route for
        // Cab — it never had one, unlike Bus/Hotel. search() is now public
        // — see the guest-accessible /cabs/search route above, alongside
        // /flights/search.
        Route::post('/cabs/bookings', [CabBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/cabs/bookings/{booking}', [CabBookingController::class, 'show']);
        Route::post('/cabs/bookings/{booking}/confirm', [CabBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/cabs/bookings/{booking}/pay', [CabBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);
        Route::get('/cabs/bookings/{booking}/voucher.pdf', [CabBookingController::class, 'voucherPdf']);

        // Phase 3's real Insurance booking flow — hold -> confirm/pay,
        // mirroring the /bus/*, /hotels/* and /cabs/* endpoints above (see
        // InsuranceBookingController). No legacy store()/ticket-tool route
        // for Insurance — it never had one, unlike Bus/Hotel. search() is
        // now public — see the guest-accessible /insurance/search route
        // above, alongside /flights/search.
        Route::post('/insurance/bookings', [InsuranceBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/insurance/bookings/{booking}', [InsuranceBookingController::class, 'show']);
        Route::post('/insurance/bookings/{booking}/confirm', [InsuranceBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/insurance/bookings/{booking}/pay', [InsuranceBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);
        Route::get('/insurance/bookings/{booking}/policy.pdf', [InsuranceBookingController::class, 'policyPdf']);

        // Phase 3's fifth and final real-booking-flow vertical — Cruise —
        // hold -> confirm/pay, mirroring the /bus/*, /hotels/*, /cabs/* and
        // /insurance/* endpoints above (see CruiseBookingController). No
        // legacy store()/ticket-tool route for Cruise — it never had one,
        // unlike Bus/Hotel. search() is now public — see the
        // guest-accessible /cruises/search route above, alongside
        // /flights/search.
        Route::post('/cruises/bookings', [CruiseBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/cruises/bookings/{booking}', [CruiseBookingController::class, 'show']);
        Route::post('/cruises/bookings/{booking}/confirm', [CruiseBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/cruises/bookings/{booking}/pay', [CruiseBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);
        Route::get('/cruises/bookings/{booking}/ticket.pdf', [CruiseBookingController::class, 'ticketPdf']);

        // Phase 3's sixth and final item — Activities — hold -> confirm/pay,
        // mirroring the /bus/*, /hotels/*, /cabs/*, /insurance/* and
        // /cruises/* endpoints above (see ActivityBookingController).
        // Activities had no admin screen or booking flow of any kind before
        // this, unlike every other module above which at least had "Own
        // inventory" management already. search() is now public — see the
        // guest-accessible /activities/search route above, alongside
        // /flights/search.
        Route::post('/activities/bookings', [ActivityBookingController::class, 'hold'])->middleware('hold.limit');
        Route::get('/activities/bookings/{booking}', [ActivityBookingController::class, 'show']);
        Route::post('/activities/bookings/{booking}/confirm', [ActivityBookingController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/activities/bookings/{booking}/pay', [ActivityBookingController::class, 'payGateway'])->middleware(['throttle:payment', 'booking.lock']);
        Route::get('/activities/bookings/{booking}/voucher.pdf', [ActivityBookingController::class, 'voucherPdf']);

        // Holiday Management (DMC) — admin CRM catalog management.
        Route::apiResource('holiday-packages', HolidayPackageController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
        Route::get('/holiday-packages/{holiday_package}/price-history', [HolidayPackageController::class, 'priceHistory']);
        Route::post('/holiday-packages/{holiday_package}/adjust-prices', [HolidayPackageController::class, 'adjustPrices']);
        // CRM holiday enquiries (package details and customisation requests).
        Route::get('/holiday-enquiries', [\App\Http\Controllers\Api\HolidayEnquiryController::class, 'index']);
        Route::patch('/holiday-enquiries/{holidayEnquiry}', [\App\Http\Controllers\Api\HolidayEnquiryController::class, 'update'])->whereNumber('holidayEnquiry');
        // CRM leads from the website (holiday itinerary, visa checklist, visa apply).
        Route::get('/leads', [\App\Http\Controllers\Api\LeadController::class, 'index']);
        Route::get('/leads/export', [\App\Http\Controllers\Api\LeadController::class, 'export']);
        // One lead's details and pipeline, payment requests: routes/crm_staff.php.
        require __DIR__.'/crm_staff.php';
        // Group pricing slabs for every service (Admin → Group pricing).
        Route::post('/group-pricing/preview', [\App\Http\Controllers\Api\GroupPricingController::class, 'preview']);
        Route::get('/group-pricing', [\App\Http\Controllers\Api\GroupPricingController::class, 'index']);
        Route::post('/group-pricing', [\App\Http\Controllers\Api\GroupPricingController::class, 'store']);
        Route::put('/group-pricing/{groupPriceSlab}', [\App\Http\Controllers\Api\GroupPricingController::class, 'update'])->whereNumber('groupPriceSlab');
        Route::delete('/group-pricing/{groupPriceSlab}', [\App\Http\Controllers\Api\GroupPricingController::class, 'destroy'])->whereNumber('groupPriceSlab');
        // Default service charge + GST for a destination (CRM visa form fills it in).
        Route::get('/visa-products/service-fee', [VisaProductController::class, 'serviceFee']);
        Route::apiResource('visa-products', VisaProductController::class)->only(['index', 'store', 'update', 'destroy']);
        // Embassy visa fee per country (CRM → Visa fees by country).
        Route::get('/admin/visa-country-fees', [\App\Http\Controllers\Api\VisaCountryFeeController::class, 'index']);
        Route::put('/admin/visa-country-fees/{cc}', [\App\Http\Controllers\Api\VisaCountryFeeController::class, 'update'])->where('cc', '[A-Za-z]{2}');

        // Holiday Management (DMC) — booking still requires an account
        // (browsing/search/PDF above are public — see backlog: guest checkout
        // to also allow booking without signing up first). Visa product
        // browsing (/visa, /visa/{visaProduct}) is now public too — see
        // that guest-accessible route above, alongside /packages.
        Route::post('/packages/{slug}/bookings', [HolidayBookingController::class, 'store']);
        Route::post('/holiday-bookings/{booking}/confirm', [CatalogBookingPaymentController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/holiday-bookings/{booking}/pay', [CatalogBookingPaymentController::class, 'payGateway'])->middleware('booking.lock');
        Route::post('/visa/{visaProduct}/applications', [VisaApplicationController::class, 'store']);
        Route::post('/visa-bookings/{booking}/confirm', [CatalogBookingPaymentController::class, 'confirm'])->middleware('booking.lock');
        Route::post('/visa-bookings/{booking}/pay', [CatalogBookingPaymentController::class, 'payGateway'])->middleware('booking.lock');
    });
});

/*
| Partner (B2B / Connect) API — see PartnerApiController and
| docs/partner-api.md. Token exchange is open; everything else needs the
| partner bearer token and is checked by AuthenticatePartnerApi.
*/
Route::prefix('partner/v1')->group(function () {
    Route::post('/token', [\App\Http\Controllers\Api\PartnerApiController::class, 'token']);
    Route::get('/openapi.json', [\App\Http\Controllers\Api\PartnerApiController::class, 'openapi']);
    Route::get('/docs', [\App\Http\Controllers\Api\PartnerApiController::class, 'docs']);

    Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
        Route::middleware('partner.api')->group(function () {
            Route::get('/me', [\App\Http\Controllers\Api\PartnerApiController::class, 'me']);
            Route::get('/bookings', [\App\Http\Controllers\Api\PartnerApiController::class, 'index']);
            Route::get('/bookings/{booking}', [\App\Http\Controllers\Api\PartnerApiController::class, 'show'])->whereNumber('booking');
            Route::get('/bookings/{booking}/cancellation-quote', [\App\Http\Controllers\Api\PartnerApiController::class, 'cancellationQuote'])->whereNumber('booking');
            Route::post('/bookings/{booking}/cancel', [\App\Http\Controllers\Api\PartnerApiController::class, 'cancel'])->whereNumber('booking')->middleware(['partner.idempotent', 'booking.lock']);
        });

        foreach (\App\Http\Controllers\Api\PartnerApiController::MODULES as $service => [$module]) {
            Route::middleware("partner.api:{$module}")->group(function () use ($service) {
                Route::post("/{$service}/search", [\App\Http\Controllers\Api\PartnerApiController::class, 'search'])->defaults('service', $service);
                Route::post("/{$service}/bookings", [\App\Http\Controllers\Api\PartnerApiController::class, 'hold'])->defaults('service', $service)->middleware(['partner.idempotent', 'hold.limit']);
                Route::post("/{$service}/bookings/{booking}/confirm", [\App\Http\Controllers\Api\PartnerApiController::class, 'confirm'])->defaults('service', $service)->whereNumber('booking')->middleware(['partner.idempotent', 'booking.lock']);
            });
        }
    });
});
