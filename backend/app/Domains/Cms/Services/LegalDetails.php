<?php

namespace App\Domains\Cms\Services;

use App\Domains\Tenancy\Models\Tenant;

/**
 * Company details that the legal pages (terms, privacy, refund, cookie,
 * disclaimer, grievance) show, kept in one place so an admin fills them once
 * in Admin settings → Pages → Company details, and every page picks them up.
 *
 * A page body holds tokens such as {{legal_name}} or {{grievance_email}};
 * fill() swaps them for the site's own values when the page is shown. Most
 * values are the tenant's company profile columns (legal_name,
 * business_address, business_registration_no = GSTIN, support email and
 * phone); the rest live in Tenant::config['legal'].
 *
 * Which tenant: a white-label partner that has entered its own legal name
 * gets its own details on its own domain; every other site (the main site,
 * and partners that have not set their own) shows the platform's (master).
 * A value nobody has entered yet is shown as a bracketed label, such as
 * "[CIN]", so the gap is visible instead of silently empty.
 */
class LegalDetails
{
    /** Fields kept in Tenant::config['legal']. */
    public const CONFIG_FIELDS = ['cin', 'grievance_name', 'grievance_designation', 'grievance_email', 'grievance_phone', 'privacy_email'];

    /** Token => label shown in the admin and as the placeholder while empty. */
    public const TOKENS = [
        'brand' => 'Brand name',
        'brand_line' => 'Brand line',
        'legal_name' => 'Company legal name',
        'registered_address' => 'Registered address',
        'cin' => 'CIN',
        'gstin' => 'GSTIN',
        'support_email' => 'Support email',
        'support_phone' => 'Support phone',
        'whatsapp' => 'WhatsApp number',
        'privacy_email' => 'Privacy email',
        'grievance_name' => 'Grievance officer name',
        'grievance_designation' => 'Grievance officer designation',
        'grievance_email' => 'Grievance officer email',
        'grievance_phone' => 'Grievance officer phone',
    ];

    /** The tenant whose details a visitor of $site sees. */
    public static function tenantFor(?Tenant $site): ?Tenant
    {
        if ($site && $site->type !== Tenant::TYPE_MASTER && trim((string) $site->legal_name) !== '') {
            return $site;
        }

        return self::master();
    }

    public static function master(): ?Tenant
    {
        return Tenant::query()->where('type', Tenant::TYPE_MASTER)->orderBy('id')->first();
    }

    /** The raw values as an admin edits them (empty strings for blanks). */
    public static function editable(?Tenant $t): array
    {
        $legal = (array) ($t?->config['legal'] ?? []);
        $out = [
            'legal_name' => (string) $t?->legal_name,
            'business_address' => (string) $t?->business_address,
            'business_registration_no' => (string) $t?->business_registration_no,
            'support_email' => (string) $t?->support_email,
            'support_phone' => (string) $t?->support_phone,
        ];
        foreach (self::CONFIG_FIELDS as $f) {
            $out[$f] = (string) ($legal[$f] ?? '');
        }

        return $out;
    }

    /** Token => plain-text value for a tenant ('' where not entered). */
    public static function values(?Tenant $t): array
    {
        $master = $t && $t->type === Tenant::TYPE_MASTER ? $t : self::master();
        $e = self::editable($t);
        // "FyndMyTrip (Master)" is the admin label of the platform row; visitors see "FyndMyTrip".
        $brand = \App\Domains\Seo\Services\SeoService::brand($t?->name);
        $legalName = trim($e['legal_name']);
        $masterLegal = trim((string) $master?->legal_name);
        $isMaster = ! $t || $t->type === Tenant::TYPE_MASTER;
        $owner = $masterLegal !== '' ? $masterLegal : '['.self::TOKENS['legal_name'].']';

        return [
            'brand' => $brand,
            'brand_line' => $isMaster
                ? "{$brand} is a brand of {$owner} and a product of FyndTech, a division of {$owner}."
                : "{$brand} is operated by ".($legalName !== '' ? $legalName : '['.self::TOKENS['legal_name'].']')
                    .". Bookings run on the FyndMyTrip platform, a product of FyndTech, a division of {$owner}.",
            'legal_name' => $legalName,
            'registered_address' => trim(preg_replace('/\s*\R\s*/', ', ', $e['business_address'])),
            'cin' => strtoupper(trim($e['cin'])),
            'gstin' => strtoupper(preg_replace('/\s+/', '', $e['business_registration_no'])),
            'support_email' => trim($e['support_email']),
            'support_phone' => trim($e['support_phone']),
            'whatsapp' => self::phoneForDisplay((string) ($t?->config['social_links']['whatsapp_number'] ?? '')),
            'privacy_email' => trim($e['privacy_email']) ?: trim($e['support_email']),
            'grievance_name' => trim($e['grievance_name']),
            'grievance_designation' => trim($e['grievance_designation']),
            'grievance_email' => trim($e['grievance_email']) ?: trim($e['support_email']),
            'grievance_phone' => trim($e['grievance_phone']) ?: trim($e['support_phone']),
        ];
    }

    /** Replaces every {{token}} in an HTML body with the tenant's value (escaped). */
    public static function fill(string $html, ?Tenant $t): string
    {
        if (! str_contains($html, '{{')) {
            return $html;
        }
        $values = self::values($t);

        return preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($m) use ($values) {
            if (! array_key_exists($m[1], $values)) {
                return $m[0];
            }
            $v = $values[$m[1]];

            return e($v !== '' ? $v : '['.self::TOKENS[$m[1]].']');
        }, $html);
    }

    /** Tokens whose value is still empty for this tenant (for the admin's checklist). */
    public static function missing(?Tenant $t): array
    {
        return collect(self::values($t))->filter(fn ($v) => $v === '')->keys()->values()->all();
    }

    /**
     * The WhatsApp setting is stored as digits only (919840594820) for the chat link.
     * On a page it reads better as +91 98405 94820.
     */
    public static function phoneForDisplay(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '') {
            return '';
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+91 '.substr($digits, 2, 5).' '.substr($digits, 7);
        }

        return '+'.$digits;
    }
}
