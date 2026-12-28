<?php

namespace App\Domains\PaymentOffers\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An offer listed on the payment page (bank, wallet, UPI or our own code).
 * tenant_id NULL = platform-wide, like Coupon. See PaymentOfferService.
 *
 * kind:
 *   code      our discount code (a coupon with the same code does the money part)
 *   gateway   Razorpay Offers / Cashfree Offers: the gateway checks the card,
 *             bank or wallet and takes the discount off on its own page
 *   cashback  cashback to the FyndMyTrip wallet once the payment is confirmed
 *             and the gateway shows it was paid the way the offer needs
 *   provider  run by the wallet or bank itself (Paytm, PhonePe, Amazon Pay,
 *             a bank): shown for information, no money moves on our side
 */
class PaymentOffer extends Model
{
    public const KINDS = ['code', 'gateway', 'cashback', 'provider'];

    public const METHODS = ['any', 'card', 'credit_card', 'debit_card', 'netbanking', 'wallet', 'upi', 'emi', 'paylater'];

    public const STATUSES = ['draft', 'active', 'paused'];

    protected $fillable = [
        'tenant_id', 'title', 'description', 'terms', 'code', 'kind', 'payment_method', 'provider',
        'card_networks', 'bin_prefixes', 'value_type', 'value', 'max_reward', 'min_amount', 'modules',
        'audience', 'first_booking_only', 'razorpay_offer_id', 'cashfree_offer_code', 'max_uses_total',
        'max_uses_per_user', 'valid_from', 'valid_to', 'priority', 'status',
    ];

    protected $casts = [
        'card_networks' => 'array',
        'bin_prefixes' => 'array',
        'modules' => 'array',
        'value' => 'float',
        'max_reward' => 'float',
        'min_amount' => 'float',
        'first_booking_only' => 'boolean',
        'valid_from' => 'datetime',
        'valid_to' => 'datetime',
        'max_uses_total' => 'integer',
        'max_uses_per_user' => 'integer',
        'priority' => 'integer',
    ];

    public function claims()
    {
        return $this->hasMany(PaymentOfferClaim::class);
    }

    public function isLive(): bool
    {
        return $this->status === 'active'
            && ($this->valid_from === null || $this->valid_from->isPast())
            && ($this->valid_to === null || $this->valid_to->isFuture());
    }

    /** The reward on an amount (discount or cashback), capped. */
    public function rewardOn(float $amount): float
    {
        if ($amount < (float) $this->min_amount) {
            return 0.0;
        }
        $r = $this->value_type === 'percentage' ? $amount * (float) $this->value / 100 : (float) $this->value;
        if ($this->max_reward !== null && (float) $this->max_reward > 0) {
            $r = min($r, (float) $this->max_reward);
        }

        return round(max(0.0, min($r, $amount)), 2);
    }
}
