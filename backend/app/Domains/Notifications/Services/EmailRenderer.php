<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Tenancy\Models\Tenant;

/**
 * Turns an admin-editable plain-text message into the branded HTML email
 * (resources/views/emails/layout.blade.php). Admins keep editing plain
 * text in Admin settings → Messages; the layout is applied on send:
 *   - "Label: value" lines become the details table,
 *   - the first link becomes the button ("Book now: https://…" → "Book now"),
 *   - the closing brand-name signature moves into the header,
 *   - marketing messages get an unsubscribe link in the footer.
 * Colours and logo come from the tenant's theme, so white-label partners'
 * customers see the partner's brand.
 */
class EmailRenderer
{
    /** Messages people opt into (consent / newsletter) carry an unsubscribe link. */
    public const MARKETING = ['promotion', 'abandoned_search', 'fare_drop'];

    protected const LOOK = [
        'booking_confirmed' => ['Booking confirmed', ['text' => 'Confirmed', 'bg' => '#ecfdf5', 'fg' => '#047857'], 'View my booking'],
        'booking_cancelled' => ['Booking cancelled', ['text' => 'Cancelled', 'bg' => '#fef2f2', 'fg' => '#b91c1c'], 'View my booking'],
        'refund_completed' => ['Refund completed', ['text' => 'Refunded', 'bg' => '#eff6ff', 'fg' => '#1d4ed8'], 'View my booking'],
        'booking_failed' => ['We could not complete your booking', ['text' => 'Action needed', 'bg' => '#fffbeb', 'fg' => '#b45309'], 'Contact us'],
        'trip_reminder' => ['Your trip is coming up', ['text' => 'Trip reminder', 'bg' => '#eef2ff', 'fg' => '#4338ca'], 'View my trip'],
        'payment_pending' => ['Complete your booking', ['text' => 'Payment pending', 'bg' => '#fffbeb', 'fg' => '#b45309'], 'Pay now'],
        'abandoned_search' => ['Still planning your trip?', null, 'See fares'],
        'promotion' => [null, ['text' => 'Offer', 'bg' => '#fdf2f8', 'fg' => '#be185d'], 'Book now'],
        'fare_drop' => ['Price drop alert', ['text' => 'Fare alert', 'bg' => '#ecfdf5', 'fg' => '#047857'], 'Book now'],
    ];

    public static function brand(?Tenant $tenant, array $base): array
    {
        $theme = (array) data_get($tenant?->config, 'theme', []);
        $ok = fn ($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : null;

        return $base + [
            'logo_url' => $tenant?->logo_url ?: self::masterLogo($tenant),
            'primary_color' => $ok($theme['primary_color'] ?? null) ?? '#1e1c66',
            'accent_color' => $ok($theme['accent_color'] ?? null) ?? '#e11d48',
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

    public function render(string $event, string $subject, string $text, array $vars, array $brand): string
    {
        [$heading, $badge, $ctaLabel] = self::LOOK[$event] ?? [null, null, 'Open'];
        $lines = preg_split('/\R/', trim($text));
        $paras = [];
        $facts = [];
        $cta = null;
        $buf = [];
        $flush = function () use (&$buf, &$paras) {
            if ($buf) {
                $paras[] = implode('<br>', $buf);
                $buf = [];
            }
        };

        foreach ($lines as $raw) {
            $line = trim($raw);
            if ($line === '') {
                $flush();

                continue;
            }
            if (in_array($line, [$brand['brand_name'], '– '.$brand['brand_name'], '- '.$brand['brand_name']], true)) {
                continue; // signature: the brand is in the header
            }
            if (! empty($vars['unsubscribe_url']) && str_contains($line, (string) $vars['unsubscribe_url'])) {
                continue; // shown in the footer instead
            }
            if (! $cta && preg_match('~^(.*?)\s*(https?://\S+)$~u', $line, $m)) {
                $label = trim(rtrim(trim($m[1]), ':'));
                $short = $label !== '' && mb_strlen($label) <= 28;
                $cta = ['url' => $m[2], 'label' => $short ? $label : $ctaLabel];
                if (! $short && $label !== '') {
                    $buf[] = $this->inline($label.'.');
                }

                continue;
            }
            if (preg_match('/^([A-Za-z][A-Za-z \/&().-]{1,28}):\s+(.+)$/u', $line, $m) && ! preg_match('~https?://~', $line)) {
                $flush();
                $facts[] = [$m[1], $m[2]];

                continue;
            }
            $buf[] = $this->inline($line);
        }
        $flush();

        // Paragraphs after the details table read better below the button.
        $before = $paras;
        $after = [];
        if ($facts && count($paras) > 2) {
            $before = array_slice($paras, 0, 2);
            $after = array_slice($paras, 2);
        }

        return view('emails.layout', [
            'subject' => $subject,
            'preheader' => mb_substr(strip_tags(str_replace('<br>', ' ', $paras[1] ?? $paras[0] ?? $subject)), 0, 140),
            'heading' => $heading ?? $subject,
            'badge' => $badge,
            'paragraphs' => $before,
            'facts' => $facts,
            'cta' => $cta,
            'after' => $after,
            'brand' => $brand,
            'unsubscribe' => in_array($event, self::MARKETING, true) ? ($vars['unsubscribe_url'] ?? null) : null,
        ])->render();
    }

    protected function inline(string $line): string
    {
        $e = e($line);

        return (string) preg_replace('~(https?://[^\s<]+)~', '<a href="$1" style="color:inherit;">$1</a>', $e);
    }
}
