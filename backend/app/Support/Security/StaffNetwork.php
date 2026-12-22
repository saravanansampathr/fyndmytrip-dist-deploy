<?php

namespace App\Support\Security;

use App\Models\User;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Optional office / VPN allow-list for super admin and staff logins
 * (STAFF_IP_ALLOWLIST in .env: addresses or ranges, comma separated, e.g.
 * "203.0.113.10,198.51.100.0/24"). Empty = off, which is the default.
 *
 * Behind Cloudflare, TRUSTED_PROXIES must list Cloudflare's ranges first,
 * otherwise every visitor looks like a Cloudflare address and staff would be
 * refused. Partners, agents and travellers are never affected.
 */
class StaffNetwork
{
    /** @return string[] */
    public static function allowList(): array
    {
        return array_values(array_filter(array_map('trim', (array) config('security.staff_ip_allowlist', []))));
    }

    public static function allows(User $user, ?string $ip): bool
    {
        $list = self::allowList();
        if ($list === [] || ! $user->isPlatformStaff()) {
            return true;
        }

        return $ip !== null && IpUtils::checkIp($ip, $list);
    }
}
