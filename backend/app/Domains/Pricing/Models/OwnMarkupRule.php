<?php

namespace App\Domains\Pricing\Models;

use App\Domains\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A partner's OWN markup on their customers: what an agent, sub-agent,
 * white-label or API partner adds on top of the price FyndMyTrip charges
 * them. It is never charged by the platform; it only raises the price on
 * the customer invoice the partner hands to the traveller, and shows as
 * the partner's earning on their partner invoice.
 *
 * user_id set = only that login's bookings (one agent's own markup);
 * empty = every login of the account.
 */
class OwnMarkupRule extends Model
{
    use BelongsToTenant;

    public const TYPE_PERCENTAGE = 'percentage';

    public const TYPE_FIXED_PER_BOOKING = 'fixed_per_booking';

    public const TYPE_FIXED_PER_PAX = 'fixed_per_pax';

    public const TYPES = [self::TYPE_PERCENTAGE, self::TYPE_FIXED_PER_BOOKING, self::TYPE_FIXED_PER_PAX];

    protected $fillable = [
        'tenant_id', 'user_id', 'name', 'module', 'product_codes', 'rule_type', 'value',
        'valid_from', 'valid_until', 'is_active',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'is_active' => 'boolean',
        'valid_from' => 'datetime:Y-m-d H:i:s', // local (IST) time: a rule from 1 Dec must not read as 30 Nov
        'valid_until' => 'datetime:Y-m-d H:i:s',
    ];
}
