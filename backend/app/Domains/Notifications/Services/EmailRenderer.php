<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Cms\Services\LegalDetails;
use App\Domains\Tenancy\Models\Tenant;
use App\Support\PdfBranding;
use Throwable;

/**
 * Turns a plain-text message into the branded HTML email
 * (resources/views/emails/layout.blade.php). Every email the platform sends
 * goes through here: the admin-editable messages (NotificationService) and
 * the built-in ones (BrandedMail: visa checklist, holiday details, codes,
 * password reset, wallet, group bookings, reports...). Admins keep editing
 * plain text in Admin settings → Messages; the layout is applied on send:
 *
 *   - "Label: value" lines become a details table,
 *   - a short line ending in ":" ("Must-have documents:") becomes a heading,
 *   - lines starting with "-", "*", "•" or "+" become a list ("+" = included, with a tick),
 *   - the first link becomes the button ("Book now: https://…" → "Book now"),
 *   - a closing brand-name sign-off ("— FyndMyTrip") is replaced by the signature block,
 *   - a one-time code ($opts['code'] or the {{otp}} value) is shown large in its own box,
 *   - marketing messages get an unsubscribe link in the footer.
 *
 * Logo, colours, contacts, social links, company name and address come from the
 * sending tenant, so a white-label partner's customers see the partner's brand.
 * The plain-text version is always sent alongside the HTML.
 */
class EmailRenderer
{
    /** Messages people opt into (consent / newsletter) carry an unsubscribe link. */
    public const MARKETING = ['promotion', 'abandoned_search', 'fare_drop'];

    /** Badge colours (light background, dark text: readable in light and dark mail apps). */
    public const TONES = [
        'success' => ['bg' => '#ecfdf5', 'fg' => '#047857'],
        'danger' => ['bg' => '#fef2f2', 'fg' => '#b91c1c'],
        'info' => ['bg' => '#eff6ff', 'fg' => '#1d4ed8'],
        'warning' => ['bg' => '#fffbeb', 'fg' => '#b45309'],
        'brand' => ['bg' => '#eef2ff', 'fg' => '#4338ca'],
        'offer' => ['bg' => '#fdf2f8', 'fg' => '#be185d'],
        'neutral' => ['bg' => '#f1f5f9', 'fg' => '#334155'],
    ];

    /**
     * event => [heading (null = the subject), badge [text, tone] or null, button label, signature team].
     * Events not listed use the subject as heading, no badge, "Open" and the plain team name.
     */
    protected const LOOK = [
        // Sign-in and account
        'login_otp' => ['Your sign-in code', ['Sign-in code', 'brand'], 'Open', null],
        'password_reset' => ['Reset your password', ['Security', 'brand'], 'Open', null],
        'signup_code' => ['Confirm your email', ['Verification code', 'brand'], 'Open', null],
        'login_changed' => ['Your login was changed', ['Security', 'warning'], 'Open', null],
        // Bookings
        'booking_confirmed' => ['Booking confirmed', ['Confirmed', 'success'], 'View my booking', null],
        'booking_cancelled' => ['Booking cancelled', ['Cancelled', 'danger'], 'View my booking', null],
        'refund_completed' => ['Refund completed', ['Refunded', 'info'], 'View my booking', null],
        'refund_initiated' => ['Your refund has started', ['Refund started', 'info'], 'View my booking', null],
        'booking_failed' => ['We could not complete your booking', ['Action needed', 'warning'], 'Contact us', null],
        'trip_reminder' => ['Your trip is coming up', ['Trip reminder', 'brand'], 'View my trip', null],
        'payment_pending' => ['Complete your booking', ['Payment pending', 'warning'], 'Pay now', null],
        'manage_booking_link' => ['Manage your booking', ['Your booking', 'brand'], 'Manage booking', null],
        'manage_booking_sign_in' => ['Manage your booking', ['Your booking', 'brand'], 'Open My Trips', null],
        'review_request' => [null, ['Your feedback', 'brand'], 'Write a review', null],
        'wishlist_price_drop' => ['Price drop on your wishlist', ['Price drop', 'success'], 'See the price', null],
        'quote_shared' => [null, ['Travel quote', 'brand'], 'View my quote', null],
        'quote_response' => [null, ['Quote update', 'info'], 'Open the quote', null],
        // Visa and holidays
        'visa_checklist' => [null, ['Visa checklist', 'brand'], 'Apply now', 'Visa desk'],
        'holiday_details' => [null, ['Holiday package', 'offer'], 'View the package', 'Holiday desk'],
        'holiday_customise' => ['We have your request', ['Custom quote', 'brand'], 'Open', 'Holiday desk'],
        'group_booking' => [null, ['Group booking', 'brand'], 'Open', 'Groups desk'],
        // Money
        'wallet' => [null, ['Wallet', 'brand'], 'Open my wallet', 'Accounts team'],
        'wallet_credit' => [null, ['Credit terms', 'brand'], 'Open my wallet', 'Accounts team'],
        'offline_payment' => [null, ['Payment not approved', 'warning'], 'Open', 'Accounts team'],
        // Partners and staff
        'agent_application' => [null, ['Partner application', 'brand'], 'Open', 'Partner team'],
        'kyc_reminder' => [null, ['Action needed', 'warning'], 'Open', 'Partner team'],
        'corporate' => [null, ['Corporate travel', 'brand'], 'Open', null],
        'report' => [null, ['Report', 'neutral'], 'Open', null],
        'briefing' => [null, ['Morning briefing', 'neutral'], 'Open', null],
        'supplier_cancellation' => [null, ['Refund request', 'warning'], 'Open', 'Accounts team'],
        'supplier_refund_reminder' => [null, ['Reminder', 'warning'], 'Open', 'Accounts team'],
        'amendment_received' => ['We have your request', ['Change request', 'info'], 'Track my request', 'Amendments desk'],
        'amendment_quote' => ['Charges for your request', ['Your answer needed', 'warning'], 'Accept or decline', 'Amendments desk'],
        'amendment_completed' => ['Your change is done', ['Done', 'success'], 'View my booking', 'Amendments desk'],
        'amendment_rejected' => ['We could not make this change', ['Not possible', 'warning'], 'View my booking', 'Amendments desk'],
        'amendment_supplier_request' => [null, ['Amendment request', 'warning'], 'Open', 'Amendments desk'],
        'amendment_supplier_reminder' => [null, ['Reminder', 'warning'], 'Open', 'Amendments desk'],
        'amendment_staff_alert' => [null, ['Action needed', 'warning'], 'Open', null],
        'staff_money_step' => [null, ['Staff alert', 'neutral'], 'Open', null],
        'staff_booking_attention' => [null, ['Action needed', 'warning'], 'Open', null],
        'staff_alert' => [null, ['Action needed', 'warning'], 'Open', null],
        // Offers
        'abandoned_search' => ['Still planning your trip?', null, 'See fares', null],
        'promotion' => [null, ['Offer', 'offer'], 'Book now', null],
        'fare_drop' => ['Price drop alert', ['Fare alert', 'success'], 'Book now', null],
        // Customer journeys
        'engage_welcome_customer' => [null, ['Welcome', 'success'], 'Start exploring', null],
        'engage_welcome_agent' => [null, ['Partner account', 'brand'], 'Open my account', null],
        'engage_services_customer' => [null, ['Getting started', 'brand'], 'Explore', null],
        'engage_services_agent' => [null, ['Partner tools', 'brand'], 'Go to dashboard', null],
        'engage_agent_verify' => [null, ['Action needed', 'warning'], 'Upload documents', null],
        'engage_first_offer' => [null, ['Offer', 'offer'], 'Book now', null],
        'engage_need_help' => [null, ['We are here to help', 'info'], 'Get help', null],
        'engage_checkin' => [null, ['Just for you', 'success'], 'Plan my trip', null],
        'engage_win_back' => [null, ['Offer', 'offer'], 'See fares', null],
        'engage_digest' => [null, ['Deals', 'offer'], 'See all deals', null],
        'engage_announcement' => [null, ['New', 'offer'], 'Book now', null],
    ];

    /** Journey emails that are account tips, not offers (footer wording). */
    public const SERVICE_TIPS = ['engage_welcome_customer', 'engage_welcome_agent', 'engage_services_customer', 'engage_services_agent', 'engage_agent_verify', 'engage_need_help'];

    /** Social networks shown in the footer, in this order, when the tenant has saved a link. */
    public const SOCIAL = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'twitter' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube'];

    /** Messages written to staff or partners' offices: no "never share your OTP" consumer line. */
    protected const INTERNAL = ['staff_money_step', 'staff_booking_attention', 'staff_alert', 'supplier_cancellation', 'supplier_refund_reminder', 'report', 'briefing',
        'amendment_supplier_request', 'amendment_supplier_reminder', 'amendment_staff_alert'];

    /**
     * Everything the layout shows about the sender: $base is TenantMailBranding::resolve()
     * (brand_name, legal_name, support_email, support_phone, from_*).
     */
    public static function brand(?Tenant $tenant, array $base): array
    {
        $theme = (array) data_get($tenant?->config, 'theme', []);
        $ok = fn ($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : null;
        $isMaster = ! $tenant || $tenant->type === Tenant::TYPE_MASTER;

        $legal = [];
        try {
            // A partner's own registered office only (never the platform's under a partner's brand).
            $owner = LegalDetails::tenantFor($tenant);
            if ($isMaster || ($owner && $tenant && $owner->id === $tenant->id)) {
                $legal = LegalDetails::values($owner);
            }
        } catch (Throwable) {
            // No database (rendering a preview) or no master row yet: footer without the company line.
        }

        $site = $isMaster ? (config('services.platform.site_url') ?: config('app.frontend_url')) : (PdfBranding::siteUrl($tenant) ?: config('app.frontend_url'));
        $site = $site ? rtrim((string) $site, '/') : null;

        // Social links the tenant saved (Admin settings → Platform / White-label), https only.
        $links = (array) data_get($tenant?->config, 'social_links', []);
        if (! $tenant) {
            try {
                $links = (array) data_get(LegalDetails::master()?->config, 'social_links', []);
            } catch (Throwable) {
                $links = [];
            }
        }
        $assets = rtrim((string) (config('services.platform.site_url') ?: config('app.frontend_url')), '/');
        $social = [];
        foreach (self::SOCIAL as $key => $label) {
            $url = $links[$key] ?? null;
            if (is_string($url) && preg_match('#^https://[^\s"<>]+$#', $url)) {
                $social[] = ['label' => $label, 'url' => $url, 'icon' => $assets.'/email/social/'.($key === 'twitter' ? 'x' : $key).'.png'];
            }
        }
        $wa = preg_replace('/\D+/', '', (string) ($links['whatsapp_number'] ?? ''));
        if (strlen($wa) >= 10) {
            $social[] = ['label' => 'WhatsApp', 'url' => 'https://wa.me/'.$wa, 'icon' => $assets.'/email/social/whatsapp.png'];
        }

        return $base + [
            'logo_url' => $tenant?->logo_url ?: self::masterLogo($tenant),
            // The FyndMyTrip wordmark is the white version, made for the navy header; a
            // partner's own logo sits on a white panel so any colours stay readable.
            'logo_on_panel' => (bool) $tenant?->logo_url,
            'primary_color' => $ok($theme['primary_color'] ?? null) ?? '#1e1c66',
            'accent_color' => $ok($theme['accent_color'] ?? null) ?? '#ff234f',
            'site_url' => $site,
            'site_label' => $site ? preg_replace('#^https?://(www\.)?#', '', $site) : null,
            'social' => $social,
            // Registered office (Admin settings → Pages → Company details), under the company name.
            'address' => (string) ($legal['registered_address'] ?? ''),
        ];
    }

    /**
     * FyndMyTrip's own emails use the one FyndMyTrip wordmark (brand/, the
     * white-on-navy copy served as /logo-light.png on the website), so the
     * logo is the same in emails, on the website and in the app.
     */
    protected static function masterLogo(?Tenant $tenant): ?string
    {
        if ($tenant && $tenant->type !== Tenant::TYPE_MASTER) {
            return null;
        }
        $site = config('services.platform.site_url') ?: config('app.frontend_url');

        return $site ? rtrim($site, '/').'/logo-light.png' : null;
    }

    /**
     * @param  array  $opts  heading, badge [text, tone], code, code_note, team, cta [label, url], internal (bool)
     */
    public function render(string $event, string $subject, string $text, array $vars, array $brand, array $opts = []): string
    {
        [$heading, $badge, $ctaLabel, $team] = self::LOOK[$event] ?? [null, null, 'Open', null];
        $heading = $opts['heading'] ?? $heading;
        $badge = array_key_exists('badge', $opts) ? $opts['badge'] : $badge;
        $team = $opts['team'] ?? $team;
        $code = (string) ($opts['code'] ?? ($event === 'login_otp' ? ($vars['otp'] ?? '') : ''));
        $brandName = (string) ($brand['brand_name'] ?? 'FyndMyTrip');

        $blocks = [];
        $list = null;
        $para = [];
        $cta = isset($opts['cta']['url']) ? ['label' => $opts['cta']['label'] ?? $ctaLabel, 'url' => $opts['cta']['url']] : null;
        $flushPara = function () use (&$para, &$blocks) {
            if ($para) {
                $blocks[] = ['type' => 'p', 'html' => implode('<br>', $para)];
                $para = [];
            }
        };
        $flushList = function () use (&$list, &$blocks) {
            if ($list) {
                $blocks[] = $list;
                $list = null;
            }
        };
        $signoffs = [$brandName, '– '.$brandName, '- '.$brandName, '— '.$brandName, 'Team '.$brandName, '— Team '.$brandName, 'Regards, '.$brandName];

        foreach (preg_split('/\R/', trim($text)) as $raw) {
            $line = trim($raw);
            if ($line === '') {
                $flushPara();
                $flushList();

                continue;
            }
            if (in_array($line, $signoffs, true) || in_array($line, ['Thank you.', 'Thanks,', 'Regards,', 'Warm regards,'], true)) {
                continue; // the signature block says this
            }
            if (! empty($vars['unsubscribe_url']) && str_contains($line, (string) $vars['unsubscribe_url'])) {
                continue; // shown in the footer instead
            }
            if ($code !== '' && mb_strlen($line) < 90 && preg_match('/\b(code|otp)\b.*'.preg_quote($code, '/').'\.?$/i', $line)) {
                continue; // the code has its own box
            }

            // List items: "- x", "* x", "• x", "+ x" (included), "✓ x".
            if (preg_match('/^([-*•+✓✔])\s+(.+)$/u', $line, $m)) {
                $flushPara();
                $kind = in_array($m[1], ['+', '✓', '✔'], true) ? 'tick' : 'dot';
                if (! $list || $list['kind'] !== $kind) {
                    $flushList();
                    $list = ['type' => 'list', 'kind' => $kind, 'items' => []];
                }
                $list['items'][] = $this->item($m[2]);

                continue;
            }
            $flushList();

            // A short line ending in ":" is a heading ("Must-have documents:", "Inclusions:").
            if (mb_strlen($line) <= 60 && preg_match('/^[^:]{2,58}:$/u', $line) && ! preg_match('~https?://~', $line)) {
                $flushPara();
                $blocks[] = ['type' => 'h', 'text' => rtrim($line, ':')];

                continue;
            }

            // The first link becomes the button.
            if (! $cta && preg_match('~^(.*?)\s*(https?://\S+)$~u', $line, $m)) {
                $label = trim(rtrim(trim($m[1]), ':'));
                $short = $label !== '' && mb_strlen($label) <= 28;
                $cta = ['url' => $m[2], 'label' => $short ? $label : $ctaLabel];
                if (! $short && $label !== '') {
                    $para[] = $this->inline($label.'.');
                }
                $flushPara();
                $blocks[] = ['type' => 'cta'];

                continue;
            }

            // "Label: value" lines become a details table; a long sentence after
            // a short label ("Tip: save your travellers …") stays a sentence.
            if (preg_match('/^([A-Za-z][A-Za-z \/&().-]{1,28}):\s+(.+)$/u', $line, $m) && ! preg_match('~https?://~', $line)) {
                $flushPara();
                if (mb_strlen($m[2]) > 48) {
                    $blocks[] = ['type' => 'p', 'html' => '<strong>'.e($m[1]).':</strong> '.$this->inline($m[2])];
                } else {
                    $last = count($blocks) - 1;
                    if ($last >= 0 && $blocks[$last]['type'] === 'facts') {
                        $blocks[$last]['rows'][] = [$m[1], $m[2]];
                    } else {
                        $blocks[] = ['type' => 'facts', 'rows' => [[$m[1], $m[2]]]];
                    }
                }

                continue;
            }
            $para[] = $this->inline($line);
        }
        $flushPara();
        $flushList();

        // A button given in $opts (or found nowhere in the text) goes after the
        // details table, or at the end.
        if ($cta && ! collect($blocks)->contains(fn ($b) => $b['type'] === 'cta')) {
            $at = collect($blocks)->search(fn ($b) => $b['type'] === 'facts');
            $at = $at === false ? count($blocks) : $at + 1;
            array_splice($blocks, $at, 0, [['type' => 'cta']]);
        }

        // The greeting ("Hi Asha,") stays first, before the code box.
        $greeting = null;
        if ($blocks && $blocks[0]['type'] === 'p' && preg_match('/^(Hi|Hello|Dear|Hey)\b[^<]{0,60},$/u', $blocks[0]['html'])) {
            $greeting = array_shift($blocks)['html'];
        }

        $firstText = collect($blocks)->firstWhere('type', 'p')['html'] ?? $subject;
        $preheader = $opts['preheader'] ?? ($code !== '' ? $code.' is your code. '.strip_tags(str_replace('<br>', ' ', $firstText)) : strip_tags(str_replace('<br>', ' ', $firstText)));

        $tone = $badge ? (self::TONES[$badge[1] ?? 'brand'] ?? self::TONES['brand']) : null;
        $internal = (bool) ($opts['internal'] ?? in_array($event, self::INTERNAL, true));

        return view('emails.layout', [
            'subject' => $subject,
            'preheader' => mb_substr(html_entity_decode($preheader, ENT_QUOTES), 0, 140),
            'heading' => $heading ?? $subject,
            'badge' => $badge ? ['text' => $badge[0], 'bg' => $tone['bg'], 'fg' => $tone['fg']] : null,
            'greeting' => $greeting,
            'code' => $code !== '' ? $code : null,
            // The admin's text usually says how long the code lasts; the box repeats it only when it doesn't.
        'code_note' => $opts['code_note'] ?? (! empty($vars['minutes']) && $code !== '' && ! str_contains($text, 'expires') ? 'It works once and expires in '.$vars['minutes'].' minutes.' : null),
            'blocks' => $blocks,
            'cta' => $cta,
            'team' => $team,
            'internal' => $internal,
            'brand' => $brand + ['brand_name' => $brandName, 'social' => [], 'support_email' => null, 'support_phone' => null],
            'unsubscribe' => in_array($event, self::MARKETING, true) || str_starts_with($event, 'engage_') ? ($vars['unsubscribe_url'] ?? null) : null,
            'unsubscribe_note' => in_array($event, self::SERVICE_TIPS, true) ? 'You are receiving tips about your '.$brandName.' account.' : null,
            'pixel' => $vars['open_pixel_url'] ?? null,
        ])->render();
    }

    /** The signature's team for an event ("Visa desk"), or null for the plain team name. */
    public static function teamFor(?string $event): ?string
    {
        return $event ? (self::LOOK[$event][3] ?? null) : null;
    }

    /** "Photograph: the photo must be…" → bold label, then the note. */
    protected function item(string $text): string
    {
        if (preg_match('/^([^:]{2,40}):\s+(.+)$/u', $text, $m) && ! preg_match('~https?://~', $m[1])) {
            return '<strong>'.e($m[1]).'</strong> &ndash; '.$this->inline($m[2]);
        }

        return $this->inline($text);
    }

    protected function inline(string $line): string
    {
        $e = e($line);
        $e = (string) preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:inherit;text-decoration:underline;">$1</a>', $e);

        // Email addresses become mail links (the visa desk's address, support).
        return (string) preg_replace('~(?<![/\w.@-])([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})(?![\w-])~', '<a href="mailto:$1" style="color:inherit;text-decoration:underline;">$1</a>', $e);
    }
}
