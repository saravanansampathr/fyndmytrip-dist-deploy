<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Tenancy\Models\Tenant;
use App\Support\TenantMailBranding;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends a built-in email (visa checklist, holiday details, sign-up and
 * password codes, wallet, group bookings, partner and staff notices,
 * scheduled reports...) in the branded layout, with the plain text alongside.
 *
 * Replaces the old Mail::raw() calls, which sent plain text only. The
 * message is still written as plain text by the caller; EmailRenderer turns
 * it into the HTML (headings, lists, details table, button, code box) and
 * adds the tenant's logo, signature, social icons and company line.
 *
 *   BrandedMail::send($email, 'Russia visa: your document checklist', $text, $tenant, [
 *       'event' => 'visa_checklist',          // look: badge, button label, signature team (EmailRenderer::LOOK)
 *       'code' => '482913', 'code_note' => 'Expires in 10 minutes.',
 *       'heading' => '…', 'cta' => ['label' => 'Apply now', 'url' => 'https://…'],
 *       'reply_to' => 'care@…', 'cc' => [...], 'attachments' => [['data' => $bytes, 'name' => 'x.pdf', 'mime' => 'application/pdf']],
 *   ]);
 *
 * Uses the server's mail settings (.env MAIL_*), the same transport the old
 * Mail::raw() calls used. Errors are thrown to the caller, as before.
 */
class BrandedMail
{
    /** @param  string|list<string>  $to */
    public static function send(string|array $to, string $subject, string $text, ?Tenant $tenant, array $opts = []): void
    {
        $branding = TenantMailBranding::resolve($tenant);
        $html = self::html($subject, $text, $tenant, $opts, $branding);
        $text = self::plainText($text, $branding, $opts + ['tenant' => $tenant]);

        Mail::send([], [], function (Message $m) use ($to, $subject, $text, $html, $branding, $opts) {
            $m->to($to)->subject($subject)->text($text);
            if ($html) {
                $m->html($html);
            }
            $m->from($branding['from_address'] ?: config('mail.from.address'), $opts['from_name'] ?? $branding['from_name']);
            $replyTo = $opts['reply_to'] ?? $branding['support_email'] ?? null;
            if ($replyTo) {
                $m->replyTo($replyTo);
            }
            if (! empty($opts['cc'])) {
                $m->cc($opts['cc']);
            }
            foreach ((array) ($opts['attachments'] ?? []) as $f) {
                $m->attachData($f['data'], $f['name'], ['mime' => $f['mime'] ?? 'application/octet-stream']);
            }
        });
    }

    /**
     * The plain-text part: the caller's text with its closing sign-off
     * ("— FyndMyTrip") replaced by the same signature the HTML shows.
     */
    public static function plainText(string $text, array $branding, array $opts = []): string
    {
        $name = (string) ($branding['brand_name'] ?? 'FyndMyTrip');
        $lines = preg_split('/\R/', rtrim($text));
        while ($lines && in_array(trim((string) end($lines)), ['', $name, '— '.$name, '– '.$name, '- '.$name, 'Thank you.', 'Thanks,', 'Regards,'], true)) {
            array_pop($lines);
        }
        $team = $opts['team'] ?? (EmailRenderer::teamFor($opts['event'] ?? null));
        // Website and email only: help goes to the website (contact page with the chat open), not a phone number.
        $site = self::siteUrl($opts['tenant'] ?? null);
        $contact = array_filter([preg_replace('#^https?://(www\.)?#', '', $site), $branding['support_email'] ?? null]);

        return implode("\n", $lines)."\n\nWarm regards,\n".($team ? $name.' '.$team : 'Team '.$name)
            .($contact ? "\n".implode(' | ', $contact) : '')
            ."\nChat with us or get help: {$site}/contact-us?chat=1\n";
    }

    /** The website a tenant's customers use (a partner's own domain, else the main site). */
    public static function siteUrl(?Tenant $tenant): string
    {
        $url = $tenant && $tenant->type !== Tenant::TYPE_MASTER ? \App\Support\PdfBranding::siteUrl($tenant) : null;

        return rtrim((string) ($url ?: (config('services.platform.site_url') ?: config('app.frontend_url'))), '/');
    }

    /** The HTML version alone (previews, tests). Null if the layout fails: the plain text still goes. */
    public static function html(string $subject, string $text, ?Tenant $tenant, array $opts = [], ?array $branding = null): ?string
    {
        try {
            $brand = EmailRenderer::brand($tenant, $branding ?? TenantMailBranding::resolve($tenant));

            return app(EmailRenderer::class)->render($opts['event'] ?? 'general', $subject, $text, $opts['vars'] ?? [], $brand, $opts);
        } catch (Throwable $e) {
            Log::warning('Email layout failed, sending plain text: '.$e->getMessage(), ['subject' => $subject]);

            return null;
        }
    }
}
