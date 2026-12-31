<?php

namespace App\Domains\Settings\Services;

use App\Domains\Settings\Models\AppSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Business settings that admins change from the panel instead of asking
 * for a code release: tax rates, invoice numbering, login security,
 * alert recipients. Each group has defaults here; whatever an admin saves
 * is merged on top (so a new setting added in a later release simply
 * shows its default until someone changes it).
 */
class SettingsService
{
    protected const CACHE_PREFIX = 'fyndmytrip:settings:';

    /** @return array<string, array> */
    public static function defaults(): array
    {
        $services = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'insurance', 'visa', 'cruise', 'activity'];

        return [
            // Booking accounts (Dec 26): supplier contacts for cancellation
            // and refund emails, gateway charges for the profit figures,
            // and when a supplier refund counts as late.
            'booking_accounts' => [
                // Supplier code => email of the supplier's operations / refunds desk.
                'supplier_emails' => [],
                // Gateway => charge in % of the amount taken (MDR). Empty = not set, shown as "not set".
                'gateway_charge_percent' => [],
                // GST on the gateway's charge, in %.
                'gateway_charge_gst' => 18,
                // Days after a cancellation by which the supplier's refund is expected.
                'supplier_refund_days' => 7,
                // Email the supplier when a booking is cancelled with them, and again when their refund is late.
                'email_supplier_on_cancel' => true,
                'remind_supplier_when_late' => true,
                // Email the staff alert list when money moves on a booking (refund started / done, supplier refund in).
                'email_staff_on_money_steps' => true,
            ],
            // Partner finance: alert levels for the balances screen.
            'finance' => [
                'low_supplier_balance' => 50000,
                'low_wallet_balance' => 5000,
                // GST on partner commission ("Claim GST", gaps-1): off until the CA confirms.
                'commission_gst_claim' => ['enabled' => false, 'rate' => 18],
                // Monthly credit statement emails to partners that owe credit (1st of the month).
                'credit_statement_emails' => false,
                // Labels of FyndMyTrip's own bank accounts offered on the deposit form (e.g. "HDFC 1234 current").
                'our_bank_accounts' => [],
            ],
            'tax' => [
                // State code of the platform's own GST registration, used
                // when the company GSTIN hasn't been entered yet.
                'home_state' => (string) config('booking.gst_home_state', '33'),
                // GST charged on the platform's service fee (the margin),
                // per service. The margin shown to customers already
                // includes this tax.
                'gst_rates' => array_fill_keys($services, 18),
                'sac_codes' => [
                    'flight' => '998551', 'bus' => '998551', 'cab' => '998551', 'cruise' => '998551',
                    'hotel' => '998552', 'holiday' => '998555', 'insurance' => '998559',
                    'visa' => '998559', 'activity' => '998559',
                ],
                'invoice_prefix' => 'FMT',
                'credit_note_prefix' => 'FCN',
                // GST on holiday packages, added on top of the package
                // price like the suppliers do ("+ 5% GST"): 5% on the whole
                // package (tour operator rate, no input credit).
                'holiday_gst' => [
                    'enabled' => true,
                    'rate' => 5,
                ],
                // Tax collected at source on overseas tour packages, on the
                // total including GST: a flat 2% from 1 April 2026 (Finance
                // Act 2026 removed the ₹10 lakh threshold and the 5%/20% slabs).
                // TDS deducted from commission paid to agents
                // (Income Tax Act s.194H). Off until the CA confirms.
                'tds' => [
                    'enabled' => false,
                    'rate' => 2,
                    // Without a PAN on the agent's account (s.206AA).
                    'rate_no_pan' => 20,
                    // Commission per agent per financial year below which
                    // nothing is deducted.
                    'threshold' => 20000,
                ],
                'tcs' => [
                    'enabled' => true,
                    'threshold' => 0,
                    'rate_below' => 2,
                    'rate_above' => 2,
                    'require_pan' => true,
                ],
            ],
            // Staff mailbox (Dec 31 2026): the company webmail server, so staff only type their address and password.
            // allowed_hosts: when set, mailboxes may use only these servers.
            'mailbox' => [
                'enabled' => true,
                'imap_host' => '',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'smtp_host' => '',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'allowed_hosts' => [],
            ],
            'security' => [
                'login_max_attempts' => 5,
                'login_lockout_minutes' => 15,
                // How long a login stays valid before signing in again.
                'staff_session_hours' => 12,
                'customer_session_days' => 30,
                // Agents and partner logins in the phone app only (Dec 30).
                'app_partner_session_days' => 30,
                // Roles whose login renews itself while they keep using the
                // app or website (Dec 30): signed out only after a full
                // session length without use. Staff and agents stay on a fixed
                // session until the super admin adds them here.
                'renew_session_roles' => [\App\Models\User::ROLE_CUSTOMER],
                // Roles that must set up two-factor login.
                'require_2fa_roles' => [],
                // Roles that also enter a 6-digit code sent to their email after
                // the password (Dec 28 2026), unless they use the authenticator app.
                'email_code_roles' => [],
                // Coupons, points and cashback may take a booking below what
                // the supplier charges (a promotion we pay for). Off = never
                // below cost (Booking::promotionAllowance()).
                'promotions_below_cost' => false,
                // Money moves (refunds to wallets, credit limits, deposits,
                // points, settlements, cashback/commission/margin rules) by
                // super admins only; staff keep bookings, tickets and support.
                'money_actions_super_admin_only' => false,
                // The whole back office for super admins only (staff logins
                // can only sign in and see their own profile).
                'back_office_super_admin_only' => false,
                // On (the default, Dec 23): a staff login's deposit approvals, credit limits, loyalty
                // points, refunds and settlement payouts wait for a check by a
                // login with the money.check right, then a super admin's approval.
                'two_step_money_approval' => true,
                // A partner admin adding a login confirms it with a code sent to its own email (gaps-4).
                'partner_user_add_code' => true,
            ],
            // Values that used to be .env-only; applyPlatformConfig() puts
            // whatever is saved here over the config defaults at boot.
            'platform' => [
                'home_country' => (string) config('booking.home_country', 'IN'),
                'search_cache_seconds' => (int) config('suppliers.search_cache_ttl_seconds', 240),
                'supplier_failure_threshold' => (int) config('suppliers.circuit_breaker.failure_threshold', 3),
                'supplier_cooldown_seconds' => (int) config('suppliers.circuit_breaker.cooldown_seconds', 60),
                // Unpaid held bookings are cancelled (and seats released)
                // after this long. 0 = never.
                'hold_expiry_minutes' => 60,
                // Staff are alerted when a confirmed booking is still not
                // ticketed this long before departure / check-in.
                'ticketing_alert_hours' => 24,
                'maintenance' => [
                    'enabled' => false,
                    'message' => 'We are upgrading the site and will be back shortly. Existing bookings are safe.',
                ],
            ],
            // Inventory sharing (Accounts & inventory): what an account
            // gets for an inventory nobody has switched on or off for it.
            // 'all' = every inventory the master has (how the platform
            // always worked); 'none' = nothing until an admin assigns it.
            'inventory' => [
                'default_access' => 'all',
            ],
            'currency' => [
                // Currencies customers can choose. The pricing currency
                // (INR) is always available.
                'enabled' => \App\Domains\Payments\Services\CurrencyService::SUPPORTED,
                // Added on top of the market rate when charging in another
                // currency, to cover card FX costs.
                'fx_margin_percent' => 0,
                // Fixed rates (1 INR = x) used instead of the live rate.
                'fixed_rates' => [],
                // Country → currency picks that differ from the built-in map.
                'country_currency' => [],
            ],
            // Roles whose rights an admin has edited (the deploy seeder
            // leaves those alone).
            'roles' => ['customised' => []],
            'loyalty' => [
                // Customers (B2C, on our site, a white-label site or the app)
                // earn points after their trip and use them at checkout. Off
                // until the business switches it on. See LoyaltyService.
                'enabled' => false,
                // Money value of one point, in the base currency (INR).
                'point_value' => 0.25,
                'min_redeem_points' => 200,
                'expiry_months' => 12,
                // 'trip_completed': points arrive earn_delay_days after the
                // trip ends (daily job). 'booking_confirmed': as soon as the
                // booking is ticketed / confirmed.
                'earn_when' => 'trip_completed',
                'earn_delay_days' => 1,
                // Use points to pay part of a booking (capped per service).
                'redeem_at_checkout' => true,
                // Also let customers move points into their wallet.
                'wallet_transfer' => false,
                // Per service: earn_percent = % of the amount paid given back
                // as points (0.25 % = 1 point per ₹100 at ₹0.25 a point);
                // max_redeem_percent = most of a booking points may pay.
                'services' => array_combine($services, array_map(fn ($s) => [
                    'enabled' => true,
                    'earn_percent' => in_array($s, ['hotel', 'holiday'], true) ? 0.5 : 0.25,
                    'max_redeem_percent' => 20,
                ], $services)),
                // Bonus campaigns, e.g. 2x points on holidays for a sale:
                // [{name, multiplier, services: [] (empty = all), starts_on, ends_on, enabled}]
                'campaigns' => [],
                // White-label partners may run their own programme (their
                // settings, their customers) instead of FyndMyTrip's.
                'partners_may_run_own' => true,
                'referral' => [
                    'enabled' => false,
                    'referrer_points' => 500,
                    'referee_points' => 250,
                    'min_booking_amount' => 2000,
                ],
            ],
            'reviews' => [
                // Verified reviews after a trip; held for moderation unless auto_approve.
                'enabled' => true,
                'auto_approve' => false,
                'request_emails' => true,
                'request_after_days' => 1,
                // Wishlist: email when a saved package gets at least this % cheaper.
                'wishlist_drop_pct' => 3,
            ],
            'trip_tools' => [
                // My trips → Manage trip: change requests travellers may raise online.
                'change_requests_enabled' => true,
                // Per-airline overrides of config/airlines.php, keyed by IATA code.
                'airlines' => [],
            ],
            'fare_alerts' => [
                'enabled' => true,
                'max_per_user' => 10,
                'min_drop_percent' => 5,
            ],
            'fraud' => [
                // Paid bookings are scored; at or above review_score staff
                // are alerted and the booking appears under Fraud checks.
                'enabled' => true,
                'review_score' => 50,
                'high_value_amount' => 100000,
                'new_account_hours' => 24,
                'max_bookings_per_contact_day' => 5,
                'max_failed_payments_day' => 3,
                'max_bookings_per_traveller_day' => 3,
                'blocked_email_domains' => ['mailinator.com', 'guerrillamail.com', 'tempmail.com', '10minutemail.com', 'yopmail.com', 'trashmail.com'],
            ],
            // AI & automation (Admin → AI & automation). Everything here
            // runs on this server with no paid service.
            'automation' => [
                'auto_ticketing' => [
                    // Paid bookings the supplier refused, or that are not
                    // ticketed yet, are retried with the supplier.
                    'enabled' => true,
                    'max_attempts' => 4,
                    // Wait before attempt 1, 2, 3, 4 (minutes).
                    'retry_minutes' => [2, 5, 15, 30],
                    // A confirmed booking counts as stuck after this long.
                    'stuck_after_minutes' => 10,
                    // After the last attempt: 'alert' (staff decide on the
                    // Failed bookings page) or 'refund' (refund the customer
                    // automatically to where they paid from).
                    'give_up_action' => 'alert',
                ],
                'workflows_enabled' => true,
                // Results list: add a "Recommended" score to every flight.
                'smart_ranking' => true,
                // Morning email to the alert list: what happened, what is
                // unusual, what to do.
                'daily_briefing' => ['enabled' => false, 'hour' => 8],
            ],
            // Customer journeys (Admin → Customer journeys): emails after
            // sign-up and to quiet accounts, plus announcements. Offers only
            // go to people who agreed to them; every email can be stopped
            // with one click. See EngagementService.
            'engagement' => [
                'enabled' => true,
                // Journey emails go out only in this window (local time).
                'timezone' => 'Asia/Kolkata',
                'send_from_hour' => 9,
                'send_until_hour' => 20,
                // Most offer emails one person gets in 7 days (all kinds together).
                'max_marketing_per_week' => 3,
                // A booking this many days after a click counts as a conversion.
                'attribution_days' => 7,
                // Most journey emails sent per run (every 15 minutes).
                'batch_size' => 300,
                // A new coupon is announced to the people it applies to.
                'auto_announce_coupons' => true,
                // Let the optional AI model (AI & automation) write the
                // personal "can we help you book?" paragraph.
                'use_ai' => true,
                'partners_may_run_own' => true,
                'agent_signup' => [
                    // 'instant': the agent account is created at sign-up and
                    // documents are checked after; 'approval': staff approve first.
                    'mode' => 'instant',
                    // Until documents are verified, instant agents can look
                    // around but not book (unless this is on).
                    'book_before_verification' => false,
                ],
                'steps' => \App\Domains\Engagement\Services\EngagementService::defaultSteps(),
            ],
            // Travel assistant (website chat, phone app, WhatsApp, voice calls).
            // See docs/assistant/README.md. Secrets are stored encrypted.
            'assistant' => [
                'enabled' => true,
                'channels' => ['web' => true, 'app' => true, 'whatsapp' => false, 'voice' => false],
                'keep_days' => 180,           // conversations are deleted after this many days
                'voice' => [
                    'provider' => 'none',     // none | hosted (Bolna, Vapi, Retell…) | plivo
                    'tool_secret' => '',      // shared secret the hosted voice agent signs tool calls with
                    'plivo_auth_token' => '', // to check Plivo's X-Plivo-Signature-V3
                    'transfer_number' => '',  // staff number calls are passed to (E.164, e.g. +9180…)
                    'language' => 'en-IN',    // first language the call starts in
                ],
            ],
            // Optional: an AI model of your own for nicer wording. Nothing
            // needs it; without it every feature uses its built-in rules.
            'ai' => [
                // none | gemini | openai (any OpenAI-style API: OpenAI,
                // Groq, OpenRouter, Together, or a self-hosted Ollama /
                // LM Studio / vLLM) | anthropic
                'provider' => 'none',
                'base_url' => '',
                'model' => '',
                'api_key' => '', // stored encrypted, never sent back
                'use_for_chat' => true,
                'use_for_insights' => true,
            ],
            'monitoring' => [
                // Who gets emailed about failed bookings, failed payments
                // and backup problems.
                'alert_emails' => [],
                'backup_keep_days' => 14,
            ],
        ];
    }

    /** Saved Platform values over the config defaults (called at boot). */
    public function applyPlatformConfig(): void
    {
        try {
            $saved = Cache::remember(self::CACHE_PREFIX.'platform:raw', now()->addHour(), function () {
                if (! Schema::hasTable('app_settings')) {
                    return [];
                }

                return AppSetting::query()->where('key', 'platform')->value('value') ?? [];
            });
        } catch (\Throwable) {
            return;
        }
        $map = [
            'home_country' => 'booking.home_country',
            'search_cache_seconds' => 'suppliers.search_cache_ttl_seconds',
            'supplier_failure_threshold' => 'suppliers.circuit_breaker.failure_threshold',
            'supplier_cooldown_seconds' => 'suppliers.circuit_breaker.cooldown_seconds',
        ];
        foreach ($map as $key => $path) {
            if (is_array($saved) && array_key_exists($key, $saved) && $saved[$key] !== null && $saved[$key] !== '') {
                config([$path => $saved[$key]]);
            }
        }
    }

    public function get(string $group): array
    {
        $defaults = self::defaults()[$group] ?? [];

        $saved = Cache::remember(self::CACHE_PREFIX.$group, now()->addHour(), function () use ($group) {
            if (! Schema::hasTable('app_settings')) {
                return [];
            }

            return AppSetting::query()->where('key', $group)->value('value') ?? [];
        });

        // Saved lists replace the default list whole (not index by index).
        return $this->mergeKeepingLists($defaults, is_array($saved) ? $saved : []);
    }

    public function value(string $group, string $path, mixed $default = null): mixed
    {
        return data_get($this->get($group), $path, $default);
    }

    public function put(string $group, array $values, ?int $userId = null): array
    {
        if (! array_key_exists($group, self::defaults())) {
            throw ValidationException::withMessages(['group' => ["Unknown settings group '{$group}'."]]);
        }

        // Lists replace rather than merge (array_replace_recursive would
        // keep stale entries of a shortened list).
        $current = AppSetting::query()->where('key', $group)->value('value') ?? [];
        $merged = $this->mergeKeepingLists(is_array($current) ? $current : [], $values);

        AppSetting::query()->updateOrCreate(['key' => $group], ['value' => $merged, 'updated_by' => $userId]);
        Cache::forget(self::CACHE_PREFIX.$group);
        Cache::forget(self::CACHE_PREFIX.$group.':raw');
        if ($group === 'platform') {
            $this->applyPlatformConfig();
        }

        return $this->get($group);
    }

    protected function mergeKeepingLists(array $base, array $patch): array
    {
        foreach ($patch as $k => $v) {
            if (is_array($v) && ! array_is_list($v) && is_array($base[$k] ?? null)) {
                $base[$k] = $this->mergeKeepingLists($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }

        return $base;
    }
}
