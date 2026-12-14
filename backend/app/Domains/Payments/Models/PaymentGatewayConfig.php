<?php

namespace App\Domains\Payments\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * "Bring Your Own Gateway": tenant_id NULL = platform-wide default gateway
 * (Master's own Razorpay/PayU/Cashfree/CCAvenue/Stripe keys); every White-
 * Label/Agent tenant may configure its own. Database Design Document §6.1.
 * Deliberately NOT scoped with BelongsToTenant since a NULL tenant_id row
 * (the platform default) must remain visible to every tenant's resolution
 * logic rather than being filtered out by the standard tenant scope.
 */
class PaymentGatewayConfig extends Model
{
    public const GATEWAYS = ['razorpay', 'payu', 'cashfree', 'ccavenue', 'stripe'];

    protected $fillable = [
        'tenant_id',
        'gateway',
        'credentials_encrypted',
        'is_active',
        'priority',
        'verified_at',
        'last_tested_at',
        'last_test_status',
        'last_test_message',
    ];

    /** Decrypted keys never go out in an API response or log dump. */
    protected $hidden = ['credentials_encrypted'];

    protected $casts = [
        'credentials_encrypted' => 'encrypted:array',
        'is_active' => 'boolean',
        'verified_at' => 'datetime',
        'last_tested_at' => 'datetime',
        'priority' => 'integer',
    ];

    /**
     * New or changed keys must pass a test call again before a partner can
     * switch to its own account (see PartnerGatewaySettings).
     */
    protected static function booted(): void
    {
        static::saving(function (self $config) {
            if ($config->exists && $config->isDirty(['credentials_encrypted', 'gateway']) && ! $config->isDirty('verified_at')) {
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
