<?php

namespace App\Support\Security;

/**
 * A supplier's API base URL (typed by a partner admin in Suppliers) may only
 * point at that supplier's own servers: config('suppliers.allowed_hosts').
 * It must also resolve to the public internet (UrlGuard), checked on save
 * and again before each call.
 */
class SupplierEndpoint
{
    /** Why this base URL is refused for this supplier, or null when it is fine. */
    public static function problem(string $url, string $supplierCode): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = (array) config('suppliers.allowed_hosts.'.strtoupper($supplierCode), []);
        $ok = false;
        foreach ($allowed as $domain) {
            $domain = strtolower(trim((string) $domain, " ."));
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            return $allowed
                ? 'This supplier\'s API address must be on '.implode(' or ', $allowed).'.'
                : 'Leave the API address empty; it is set by FyndMyTrip for this supplier.';
        }

        return UrlGuard::problem($url);
    }
}
