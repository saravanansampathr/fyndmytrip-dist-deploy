<?php

namespace App\Support\Security;

/**
 * A partner's own mail gateway (Amazon SES region, SMTP host and port) is
 * typed by the partner admin. These values decide where our server connects,
 * so they are checked on save and again before each send: an SES region must
 * look like "ap-south-1" (so it cannot turn the address into another host),
 * and an SMTP host must be a public name on a mail port.
 */
class MailEndpoint
{
    public const SMTP_PORTS = [25, 465, 587, 2525];

    /** Why these credentials are refused for this provider, or null. Only SES and SMTP carry a place to connect to. */
    public static function problem(string $provider, array $c): ?string
    {
        if ($provider === 'ses') {
            $region = (string) ($c['region'] ?? 'ap-south-1');

            return preg_match('/^[a-z]{2}(-gov)?-[a-z]+-\d$/', $region) ? null : 'Enter an AWS region such as ap-south-1.';
        }
        if ($provider === 'smtp') {
            $host = strtolower(trim((string) ($c['host'] ?? '')));
            $port = (int) ($c['port'] ?? 587);
            if ($host === '' || ! preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)) {
                return 'Enter the SMTP host name, for example smtp.gmail.com.';
            }
            if (! in_array($port, self::SMTP_PORTS, true)) {
                return 'Use SMTP port 465, 587, 2525 or 25.';
            }

            return UrlGuard::problem("https://{$host}");
        }

        return null;
    }
}
