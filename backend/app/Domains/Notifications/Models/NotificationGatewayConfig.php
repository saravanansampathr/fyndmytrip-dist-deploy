<?php

namespace App\Domains\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Database Design Document §9.1. tenant_id NULL = platform-default channel
 * account (MSG91/Gupshup/etc. keys owned by Afynd Pvt Ltd) — not scoped
 * with BelongsToTenant for the same reason as PaymentGatewayConfig.
 */
class NotificationGatewayConfig extends Model
{
    public const CHANNEL_SMS = 'sms';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNEL_EMAIL = 'email';

    public const CHANNELS = [self::CHANNEL_SMS, self::CHANNEL_WHATSAPP, self::CHANNEL_EMAIL];

    protected $fillable = [
        'tenant_id',
        'channel',
        'provider',
        'credentials_encrypted',
        'sender_id',
        'dlt_template_ids',
        'is_active',
        'verified_at',
        'last_tested_at',
        'last_test_status',
        'last_test_message',
    ];

    /** Decrypted keys never go out in an API response or log dump. */
    protected $hidden = ['credentials_encrypted'];

    protected $casts = [
        'credentials_encrypted' => 'encrypted:array',
        'dlt_template_ids' => 'array',
        'is_active' => 'boolean',
        'verified_at' => 'datetime',
        'last_tested_at' => 'datetime',
    ];

    /**
     * New or changed keys must pass a test call again before a partner can
     * switch to its own account (see PartnerGatewaySettings).
     */
    protected static function booted(): void
    {
        static::saving(function (self $config) {
            if ($config->exists && $config->isDirty(['credentials_encrypted', 'provider', 'channel']) && ! $config->isDirty('verified_at')) {
                $config->verified_at = null;
                $config->last_test_status = null;
                $config->last_test_message = 'Keys changed: test again.';
            }
        });
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
