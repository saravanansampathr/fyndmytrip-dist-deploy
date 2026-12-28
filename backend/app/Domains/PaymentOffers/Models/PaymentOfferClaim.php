<?php

namespace App\Domains\PaymentOffers\Models;

use Illuminate\Database\Eloquent\Model;

/** What a payment offer gave on one booking (or why it gave nothing). */
class PaymentOfferClaim extends Model
{
    protected $fillable = [
        'payment_offer_id', 'booking_id', 'user_id', 'payment_transaction_id', 'amount', 'status', 'note', 'wallet_entry_id', 'paid_with',
    ];

    protected $casts = ['amount' => 'float', 'paid_with' => 'array'];

    public function offer()
    {
        return $this->belongsTo(PaymentOffer::class, 'payment_offer_id');
    }
}
