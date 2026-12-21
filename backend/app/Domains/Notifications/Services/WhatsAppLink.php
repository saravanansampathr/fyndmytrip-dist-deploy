<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Tenancy\Models\Tenant;

/**
 * Buttons in a WhatsApp template must start with one fixed address, but a
 * white-label partner's customers have to land on the partner's own site.
 * So every button points at https://<api host>/api/wa/<code>, and the code
 * (signed, so it can't be edited to point elsewhere) says which site and
 * page to open.
 */
class WhatsAppLink
{
    public static function base(): string
    {
        return rtrim((string) (config('whatsapp_templates.link_base') ?: rtrim((string) config('app.url'), '/').'/api/wa'), '/');
    }

    public static function code(?int $tenantId, string $path): string
    {
        $path = self::cleanPath($path);
        $payload = rtrim(strtr(base64_encode(($tenantId ?: 0).'|'.$path), '+/', '-_'), '=');

        return $payload.'.'.self::sig($payload);
    }

    /** @return array{0: ?Tenant, 1: string}|null */
    public static function resolve(string $code): ?array
    {
        if (! preg_match('/^([A-Za-z0-9_-]{2,400})\.([a-f0-9]{16})$/', $code, $m) || ! hash_equals(self::sig($m[1]), $m[2])) {
            return null;
        }
        $raw = base64_decode(strtr($m[1], '-_', '+/'), true);
        if ($raw === false || ! str_contains($raw, '|')) {
            return null;
        }
        [$tid, $path] = explode('|', $raw, 2);
        $tenant = (int) $tid ? Tenant::query()->find((int) $tid) : null;

        return [$tenant, self::cleanPath($path)];
    }

    /** Site address for this tenant: its own domain, else the main site. */
    public static function site(?Tenant $tenant): string
    {
        return rtrim($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : (string) config('app.frontend_url'), '/');
    }

    /** A path on the site only: never another host. */
    protected static function cleanPath(string $path): string
    {
        $path = trim($path);
        if (preg_match('#^/{2,}|^\\\\#', $path)) {
            return 'my-trips'; // //other-host or \\other-host
        }
        $path = ltrim($path, '/');
        if ($path === '' || preg_match('#^[a-z]+:|//|\\\\#i', $path) || ! preg_match('~^[A-Za-z0-9/_\-.?=&%#]*$~', $path)) {
            return 'my-trips';
        }

        return mb_substr($path, 0, 200);
    }

    protected static function sig(string $payload): string
    {
        return substr(hash_hmac('sha256', 'wa-link|'.$payload, (string) config('app.key')), 0, 16);
    }
}
