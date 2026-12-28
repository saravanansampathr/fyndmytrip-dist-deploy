<?php

namespace App\Support\Security;

use App\Domains\Tenancy\Models\Tenant;

/**
 * Which web addresses a partner may claim as their own site.
 *
 * A partner's custom domain decides which account a visitor of that address
 * lands in (ResolveTenant matches custom domains first). So a partner must
 * never be able to claim FyndMyTrip's own addresses (fyndmytrip.com, the API,
 * demo, www...) or another partner's *.fyndmytrip.com subdomain; that would
 * move every visitor, sign-up and guest payment of that site to them.
 */
class PartnerDomain
{
    /** Lower-case, no scheme, path, port or trailing dot. */
    public static function normalise(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $host = strtolower(trim($value));
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = preg_replace('#[/?\#].*$#', '', $host);
        $host = preg_replace('/:\d+$/', '', $host);

        return rtrim($host, '.') ?: null;
    }

    /** A real host name: labels of letters, digits and inner hyphens, at least one dot. */
    public static function isValidHost(string $host): bool
    {
        return strlen($host) <= 253
            && (bool) preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host);
    }

    /** FyndMyTrip's own domains: config tenancy.platform_domains plus the API and website hosts. */
    public static function platformDomains(): array
    {
        $list = (array) config('tenancy.platform_domains', []);
        foreach ([config('app.url'), config('app.frontend_url')] as $url) {
            $h = $url ? strtolower((string) parse_url((string) $url, PHP_URL_HOST)) : '';
            if ($h !== '' && $h !== 'localhost') {
                $list[] = preg_replace('/^(www|api|api-demo|demo)\./', '', $h);
            }
        }
        $suffix = ltrim((string) config('tenancy.default_hosting_suffix'), '.');
        if ($suffix !== '') {
            $list[] = $suffix;
        }

        return array_values(array_unique(array_filter(array_map(fn ($d) => strtolower(trim((string) $d, " .")), $list))));
    }

    /** True for a platform domain itself or any address under it. */
    public static function isPlatformHost(string $host): bool
    {
        foreach (self::platformDomains() as $d) {
            if ($host === $d || str_ends_with($host, '.'.$d)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validation rule for a custom domain. Use with the 'unique' rule as well.
     * Returns a closure for Laravel's validator.
     */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($value === null || $value === '') {
                return;
            }
            $host = self::normalise((string) $value);
            if ($host === null || ! self::isValidHost($host)) {
                $fail('Enter the web address only, for example travel.example.com.');

                return;
            }
            if (self::isPlatformHost($host)) {
                $fail('This address belongs to FyndMyTrip. Use your own domain, or choose a subdomain instead.');
            }
        };
    }

    /** True when a tenant's saved custom domain may be used to pick the site (guards old bad rows too). */
    public static function canResolve(?string $host): bool
    {
        return $host !== null && $host !== '' && ! self::isPlatformHost($host);
    }

    /** Tenants whose saved custom domain is a platform address (for security:check). */
    public static function offendingTenants(): array
    {
        return Tenant::query()->withoutGlobalScopes()->whereNotNull('custom_domain')->get(['id', 'name', 'custom_domain'])
            ->filter(fn ($t) => self::isPlatformHost(strtolower((string) $t->custom_domain)))
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'custom_domain' => $t->custom_domain])->values()->all();
    }
}
