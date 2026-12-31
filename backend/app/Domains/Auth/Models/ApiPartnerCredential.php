<?php

namespace App\Domains\Auth\Models;

use App\Domains\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * OAuth2-style client-credential clients for the "FyndMyTrip Connect API"
 * (Master Brief §2, business model layer 3). Database Design Document §8.4.
 * client_secret_hash is hashed at write time by the issuing service, never
 * stored or logged in plaintext.
 */
class ApiPartnerCredential extends Model
{
    use BelongsToTenant;

    /** A test key works only on the demo API, a live key only on the live API (config/partner_api.php). */
    public const ENV_TEST = 'test';

    public const ENV_LIVE = 'live';

    public const ENVIRONMENTS = [self::ENV_TEST, self::ENV_LIVE];

    /** Most server addresses a partner may list for one key. */
    public const MAX_IPS = 20;

    protected $fillable = [
        'tenant_id',
        'label',
        'client_id',
        'client_secret_hash',
        'allowed_domain',
        'environment',
        'allowed_ips',
        'allowed_scopes',
        'rate_limit_per_min',
        'is_active',
    ];

    protected $hidden = [
        'client_secret_hash',
    ];

    protected $casts = [
        'allowed_scopes' => 'array',
        'allowed_ips' => 'array',
        'rate_limit_per_min' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $credential) {
            if (empty($credential->client_id)) {
                $credential->client_id = (string) \Illuminate\Support\Str::uuid();
            }

            if (empty($credential->rate_limit_per_min)) {
                $credential->rate_limit_per_min = 60;
            }

            if (empty($credential->environment)) {
                $credential->environment = self::ENV_LIVE;
            }
        });
    }

    /** True when this server (config partner_api.environment) accepts this key. */
    public function worksOnThisServer(): bool
    {
        return ($this->environment ?: self::ENV_LIVE) === config('partner_api.environment', self::ENV_LIVE);
    }

    /**
     * True when the key has no server address list, or $ip is in it. The
     * list takes single addresses and CIDR ranges, IPv4 or IPv6.
     */
    public function ipAllowed(?string $ip): bool
    {
        $list = array_values(array_filter((array) ($this->allowed_ips ?? [])));
        if ($list === []) {
            return true;
        }

        return $ip !== null && $ip !== '' && \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $list);
    }

    /**
     * Ends every partner API token issued with this key. Called when the key
     * is switched off, deleted, its secret replaced or its limits changed, so
     * a token issued before does not keep working until it expires.
     */
    public function revokeTokens(): int
    {
        return \Laravel\Sanctum\PersonalAccessToken::query()
            ->where('name', 'like', 'partner-api:%')
            ->get(['id', 'abilities'])
            ->filter(fn ($t) => in_array('partner-credential:'.$this->id, (array) $t->abilities, true))
            ->each->delete()
            ->count();
    }
}
