<?php

namespace App\Domains\Payments\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\CardFeeRule;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * International card markup. Cards issued outside India are processed by
 * Stripe, whose fees (plus currency conversion) are much higher than for
 * domestic cards and UPI, so when the customer picks "International card"
 * a separate margin is added on top of the card amount.
 *
 * - Rules are set by platform admins per service (module) and per charge
 *   currency (USD, EUR, ...), for everyone, direct customers (b2c) or
 *   partners (b2b). The most specific active rule wins:
 *   service + currency > service > currency > everything.
 * - It is OUR margin, so it follows the GST display rule: a direct
 *   customer sees it inside the Base Fare; a partner sees it inside the
 *   convenience fee with its 18% GST split (see CustomerFare).
 * - It applies only when our gateway takes the payment. A partner paying
 *   through its own gateway (PR #18 "own" mode) keeps its own pricing.
 * - It is stored on the pending PaymentTransaction (card_fee) and on the
 *   booking (metadata.card_fee), and is taken off again if the customer
 *   switches to another payment method before paying.
 *
 * The same mechanics carry the payment gateway charge for every other method
 * (PaymentChargeService, Dec 28 2026): it rides on the transaction's card_fee
 * column too (only one of the two can apply to a payment), but is stored on
 * the booking as metadata.pay_charge and printed on its own "Payment charge"
 * line, never hidden in the fare.
 */
class CardFeeService
{
    public const METHOD = PaymentMethodRoute::METHOD_INTERNATIONAL_CARD;

    /** Where the extra sits on the booking: international card markup (ours) or the gateway charge. */
    public const KIND_CARD = 'card_fee';

    public const KIND_CHARGE = 'pay_charge';

    /** @return Collection<int, CardFeeRule> */
    public function rules(): Collection
    {
        try {
            return CardFeeRule::query()->where('is_active', true)->where('payment_method', self::METHOD)->get();
        } catch (\Throwable) {
            return collect(); // table not migrated yet
        }
    }

    public function ruleFor(string $module, ?string $currency, bool $b2b): ?CardFeeRule
    {
        $currency = $currency ? strtoupper($currency) : null;
        $audience = $b2b ? 'b2b' : 'b2c';

        return $this->rules()
            ->filter(fn (CardFeeRule $r) => ($r->module === null || $r->module === $module)
                && ($r->currency === null || $r->currency === $currency)
                && in_array($r->audience, ['all', $audience], true))
            ->sortByDesc(fn (CardFeeRule $r) => ($r->module ? 4 : 0) + ($r->currency ? 2 : 0) + ($r->audience !== 'all' ? 1 : 0) + $r->id / 1e9)
            ->first();
    }

    /**
     * The markup for paying $cardAmount (base currency, INR) by $method.
     *
     * @return array{fee: string, percent: float, fixed: float, rule_id: int|null}
     */
    public function quote(Booking $booking, string $method, ?string $chargeCurrency, string $cardAmount, bool $ownGateway = false, ?string $gateway = null): array
    {
        $none = ['fee' => '0.00', 'percent' => 0.0, 'fixed' => 0.0, 'rule_id' => null, 'kind' => null, 'label' => null, 'free_reason' => null];
        if ($method !== self::METHOD) {
            // Payment gateway charge (card, netbanking, wallet), when the customer pays it.
            $c = app(PaymentChargeService::class)->quote($booking, $method, $gateway, $cardAmount, $ownGateway);

            return ['fee' => $c['fee'], 'percent' => $c['percent'], 'fixed' => 0.0, 'rule_id' => $c['rule_id'],
                'kind' => (float) $c['fee'] > 0 ? self::KIND_CHARGE : null, 'label' => $c['label'], 'free_reason' => $c['free_reason']];
        }
        if ($ownGateway || BigDecimal::of($cardAmount)->isLessThanOrEqualTo(0)) {
            return $none;
        }
        $b2b = $booking->channel !== null && $booking->channel !== Booking::CHANNEL_DIRECT;
        $rule = $this->ruleFor((string) $booking->module, $chargeCurrency, $b2b);
        if (! $rule) {
            return $none;
        }
        $fee = BigDecimal::of($cardAmount)->multipliedBy((string) $rule->percent)->dividedBy(100, 4, RoundingMode::HALF_UP)
            ->plus((string) $rule->fixed_amount);
        if ($fee->isLessThan((string) $rule->min_fee)) {
            $fee = BigDecimal::of((string) $rule->min_fee);
        }
        if ($rule->max_fee !== null && $rule->max_fee > 0 && $fee->isGreaterThan((string) $rule->max_fee)) {
            $fee = BigDecimal::of((string) $rule->max_fee);
        }

        return ['fee' => (string) $fee->toScale(2, RoundingMode::HALF_UP), 'percent' => (float) $rule->percent, 'fixed' => (float) $rule->fixed_amount, 'rule_id' => $rule->id,
            'kind' => self::KIND_CARD, 'label' => 'International card fee', 'free_reason' => null];
    }

    /**
     * Puts the right markup for $method on the pending transaction and the
     * booking (adding, changing or removing it). Returns the fee applied.
     */
    public function apply(PaymentTransaction $txn, string $method, ?string $chargeCurrency, bool $ownGateway = false, ?string $gateway = null): string
    {
        $booking = Booking::withoutTenantScope()->find($txn->booking_id);
        if (! $booking) {
            return '0.00';
        }
        $previous = BigDecimal::of((string) ($txn->card_fee ?? '0'));
        $cardAmount = BigDecimal::of((string) $txn->amount)->minus($previous);
        $charge = app(CurrencyService::class)->chargeFor((string) $cardAmount, $chargeCurrency);
        $quote = $this->quote($booking, $method, $charge['currency'], (string) $cardAmount, $ownGateway, $gateway);
        $fee = BigDecimal::of($quote['fee']);

        if (! $fee->isEqualTo($previous)) {
            $txn->update(['amount' => (string) $cardAmount->plus($fee)->toScale(2), 'card_fee' => (string) $fee->toScale(2)]);
        }
        $this->setOnBooking($booking, (string) $fee->toScale(2), $quote['rule_id'], $quote['kind'] ?? self::KIND_CARD);

        return (string) $fee->toScale(2);
    }

    /** Takes any markup off a booking (called when it is confirmed again, before a new payment is set up). */
    public function clear(Booking $booking): Booking
    {
        $meta = $booking->metadata ?? [];
        if ((float) ($meta['card_fee'] ?? 0) > 0 || (float) ($meta['pay_charge'] ?? 0) > 0) {
            $this->setOnBooking($booking, '0.00', null);
        }

        return $booking;
    }

    /**
     * The booking total including the markup the payment carries, after
     * the gateway payment went through, and the booking model synced with
     * the stored metadata (the controller's copy was loaded before).
     */
    public function totalWithFee(Booking $booking, string $payable): string
    {
        $stored = Booking::withoutTenantScope()->whereKey($booking->id)->first();
        $meta = $stored?->metadata ?? [];
        $current = $booking->metadata ?? [];
        // $payable was worked out from this (older) copy, which may already
        // hold a markup or charge from opening the payment page: swap them
        // for the stored ones (and any gateway offer discount taken off after payment).
        $total = BigDecimal::of($payable);
        foreach (self::STORED_KEYS as $key => $sign) {
            $total = $total->minus(BigDecimal::of((string) ($current[$key] ?? '0'))->multipliedBy($sign))
                ->plus(BigDecimal::of((string) ($meta[$key] ?? '0'))->multipliedBy($sign));
        }
        foreach (array_merge(array_keys(self::STORED_KEYS), ['card_fee_rule_id', 'pay_charge_rule_id', 'gateway_offer', 'pay_charge_refund']) as $key) {
            $current[$key] = $meta[$key] ?? null;
        }
        $booking->metadata = array_filter($current, fn ($v) => $v !== null);

        return (string) $total->toScale(2, RoundingMode::HALF_UP);
    }

    /** The booking total without any international card markup on it (nothing saved). */
    public static function totalWithoutFee(Booking $booking): string
    {
        return (string) BigDecimal::of($booking->recalculateTotal())->minus((string) self::feeOf($booking))
            ->minus((string) PaymentChargeService::feeOf($booking))->toScale(2, RoundingMode::HALF_UP);
    }

    /** Booking metadata amounts that move the total: +1 added to it, -1 taken off it. */
    public const STORED_KEYS = ['card_fee' => 1, 'pay_charge' => 1, 'gateway_offer_discount' => -1];

    public static function feeOf(Booking $booking): float
    {
        return round((float) (($booking->metadata ?? [])['card_fee'] ?? 0), 2);
    }

    protected function setOnBooking(Booking $booking, string $fee, ?int $ruleId, ?string $kind = self::KIND_CARD): void
    {
        $meta = $booking->metadata ?? [];
        unset($meta['card_fee'], $meta['card_fee_rule_id'], $meta['pay_charge'], $meta['pay_charge_rule_id']);
        if ((float) $fee > 0) {
            $key = $kind === self::KIND_CHARGE ? 'pay_charge' : 'card_fee';
            $meta[$key] = $fee;
            $meta[$key.'_rule_id'] = $ruleId;
        }
        if ($meta === ($booking->metadata ?? [])) {
            return;
        }
        $booking->metadata = $meta;
        $booking->total_amount = $booking->recalculateTotal();
        \App\Domains\Audit\Services\BookingMoneyTrail::saveQuietly($booking); // card fee or payment charge set
    }
}
