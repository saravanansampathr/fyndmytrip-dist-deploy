<?php

namespace App\Support\Security;

use Illuminate\Validation\ValidationException;

/**
 * Stops server-side request forgery (SSRF): URLs that users type in
 * (partner webhooks, logo and package image links) may only point at the
 * public internet. Checked when the URL is saved AND again just before
 * each request, because a domain's DNS can be changed afterwards to point
 * at 127.0.0.1, the cloud metadata service (169.254.169.254) or the
 * database server on the private network.
 */
class UrlGuard
{
    /** True when the URL is http(s) and every address it resolves to is public. */
    public static function isPublic(string $url, bool $requireHttps = false): bool
    {
        return self::problem($url, $requireHttps) === null;
    }

    /** Throws a validation error (field $field) when the URL is not public. */
    public static function assertPublic(string $url, string $field = 'url', bool $requireHttps = false): void
    {
        if ($problem = self::problem($url, $requireHttps)) {
            throw ValidationException::withMessages([$field => [$problem]]);
        }
    }

    public static function problem(string $url, bool $requireHttps = false): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, $requireHttps ? ['https'] : ['http', 'https'], true)) {
            return $requireHttps ? 'The address must start with https://.' : 'The address must start with http:// or https://.';
        }
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return 'Enter a full web address, without a user name or password in it.';
        }
        if (isset($parts['port']) && ! in_array((int) $parts['port'], [80, 443, 8080, 8443], true)) {
            return 'Only the standard web ports (80, 443, 8080, 8443) can be used.';
        }
        if (config('security.ssrf.allow_private')) {
            return null;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return 'This address points inside our own network and cannot be used.';
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            return 'This address could not be found.';
        }
        foreach ($ips as $ip) {
            if (! self::ipIsPublic($ip)) {
                return 'This address points inside our own network and cannot be used.';
            }
        }

        return null;
    }

    /**
     * Guzzle options for a request to $url that connect only to the address
     * that was just checked (CURLOPT_RESOLVE), with redirects off. This closes
     * the gap where DNS answers "public" to the check and "127.0.0.1" to the
     * request a moment later (DNS rebinding). Throws when the URL is refused.
     */
    public static function pinnedOptions(string $url, bool $requireHttps = false): array
    {
        if ($problem = self::problem($url, $requireHttps)) {
            throw new \RuntimeException('Blocked: '.$problem);
        }
        $options = ['allow_redirects' => false];
        if (config('security.ssrf.allow_private')) {
            return $options;
        }
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $options;
        }
        $port = (int) ($parts['port'] ?? (strtolower((string) $parts['scheme']) === 'https' ? 443 : 80));
        $ips = array_values(array_filter(self::resolve($host), fn ($ip) => self::ipIsPublic($ip)));
        if ($ips === []) {
            throw new \RuntimeException('Blocked: This address could not be found.');
        }
        $ip = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];
        if (defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]];
        }

        return $options;
    }

    public static function ipIsPublic(string $ip): bool
    {
        // IPv6 forms that carry or reach an IPv4 address (NAT64, 6to4, Teredo)
        // and IPv6 site-local are refused outright.
        $lower = strtolower($ip);
        foreach (['64:ff9b:', '2002:', '2001:0:', '2001:0000:', 'fec', 'fed', 'fee', 'fef'] as $prefix) {
            if (str_contains($ip, ':') && str_starts_with($lower, $prefix)) {
                return false;
            }
        }
        // IPv4-mapped IPv6 (::ffff:127.0.0.1) is checked as the IPv4 it wraps.
        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Ranges PHP's flags miss: carrier-grade NAT, benchmark, multicast.
        foreach (['100.64.0.0/10', '198.18.0.0/15', '224.0.0.0/4', '0.0.0.0/8'] as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    protected static function resolve(string $host): array
    {
        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        $ips = array_values(array_filter($ips));
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            $ips = $v4 ?: [];
        }

        return $ips;
    }

    protected static function inCidr(string $ip, string $cidr): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        [$net, $bits] = explode('/', $cidr);
        $mask = -1 << (32 - (int) $bits);

        return (ip2long($ip) & $mask) === (ip2long($net) & $mask);
    }
}
