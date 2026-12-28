<?php

namespace App\Domains\Payments\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a payment gateway keeps for one payment method (its MDR), for direct
 * customers (b2c) or partners (b2b). Platform-wide. See PaymentChargeService
 * and the create_payment_charges_and_offers migration.
 */
class PaymentChargeRule extends Model
{
    public const AUDIENCES = ['b2c', 'b2b'];

    /** Methods a charge may be set for. UPI and RuPay debit are never charged. */
    public const METHODS = ['credit_card', 'debit_card', 'netbanking', 'wallet'];

    /** Gateways whose payment page we can lock to one method and whose payment we can read back. */
    public const GATEWAYS = ['razorpay', 'cashfree'];

    protected $fillable = [
        'gateway', 'payment_method', 'module', 'audience', 'percent',
        'fixed_amount', 'min_fee', 'max_fee', 'is_active', 'notes',
    ];

    protected $casts = [
        'percent' => 'float',
        'fixed_amount' => 'float',
        'min_fee' => 'float',
        'max_fee' => 'float',
        'is_active' => 'boolean',
    ];
}
