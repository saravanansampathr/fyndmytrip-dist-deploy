<?php

namespace App\Domains\Payments\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentChargeRule;
use App\Domains\Settings\Models\AppSetting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Payment gateway charge passed on to the customer (Saravanan, 2026-12-28):
 * "whatever the exact ticket price, we need to get it". When "customer pays"
 * is on for the booking's audience (B2C direct customers, B2B partners), the
 * final payment page adds a "Payment charge" line for the chosen method so
 * that, after the gateway keeps its percentage and the 18% GST on it, we
 * still receive the fare. Switch it off later and we absorb the charge again.
 *
 *   total = (fare + fixed x 1.18) / (1 - percent x 1.18)
 *   e.g. 2% + GST on a Rs 10,000 fare: Rs 10,241.70, so Rs 241.70 is the charge.
 *
 * Never charged, whatever a rule says:
 * - UPI (no charge on UPI payments up to Rs 2,000 by the 14 Sep 2026
 *   notification under s.10A of the Payment and Settlement Systems Act, and
 *   NPCI does not let merchants pass the UPI MDR to customers above that);
 * - RuPay debit cards (same notification). A debit card charge is checked
 *   again after payment and refunded at once if the card was RuPay (see
 *   AfterPaymentService);
 * - payments through a partner's own gateway (the partner prices those);
 * - gateways whose page we cannot lock to the chosen method and whose
 *   payment we cannot read back (anything but Razorpay and Cashfree).
 * International cards keep their own markup (CardFeeService).
 */
class PaymentChargeService
{
    public const KEY = 'payment_charges';

    public const DEFAULTS = [
        'b2c_customer_pays' => false,
        'b2b_customer_pays' => false,
        'gst_rate' => 18,
        'label' => 'Payment charge',
    ];

    /** Methods that are never charged, with the reason shown to the customer. */
    public const FREE = [
        'upi' => 'No charge on UPI',
        'rupay_debit' => 'No charge on RuPay debit cards',
    ];

    /** @return array{b2c_customer_pays: bool, b2b_customer_pays: bool, gst_rate: float, label: string} */
    public function settings(): array
    {
        $saved = Cache::remember('fyndmytrip:settings:'.self::KEY, now()->addHour(), function () {
            if (! Schema::hasTable('app_settings')) {
                return [];
            }

            return AppSetting::query()->where('key', self::KEY)->value('value') ?? [];
        });
        $s = array_merge(self::DEFAULTS, is_array($saved) ? $saved : []);

        return [
            'b2c_customer_pays' => (bool) $s['b2c_customer_pays'],
            'b2b_customer_pays' => (bool) $s['b2b_customer_pays'],
            'gst_rate' => (float) $s['gst_rate'],
            'label' => trim((string) $s['label']) ?: self::DEFAULTS['label'],
        ];
    }

    public function save(array $values, ?int $userId = null): array
    {
        $current = AppSetting::query()->where('key', self::KEY)->value('value') ?? [];
        $merged = array_merge(is_array($current) ? $current : [], array_intersect_key($values, self::DEFAULTS));
        AppSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => $merged, 'updated_by' => $userId]);
        Cache::forget('fyndmytrip:settings:'.self::KEY);

        return $this->settings();
    }

    public static function isB2B(Booking $booking): bool
    {
        return $booking->channel !== null && $booking->channel !== Booking::CHANNEL_DIRECT;
    }

    public function customerPays(Booking $booking): bool
    {
        $s = $this->settings();

        return self::isB2B($booking) ? $s['b2b_customer_pays'] : $s['b2c_customer_pays'];
    }

    public function ruleFor(string $method, ?string $gateway, string $module, bool $b2b): ?PaymentChargeRule
    {
        try {
            $rules = PaymentChargeRule::query()->where('is_active', true)->where('payment_method', $method)
                ->where('audience', $b2b ? 'b2b' : 'b2c')->get();
        } catch (\Throwable) {
            return null; // table not migrated yet
        }

        return $rules
            ->filter(fn (PaymentChargeRule $r) => ($r->gateway === null || $r->gateway === $gateway) && ($r->module === null || $r->module === $module))
            ->sortByDesc(fn (PaymentChargeRule $r) => ($r->gateway ? 2 : 0) + ($r->module ? 4 : 0) + $r->id / 1e9)
            ->first();
    }

    /**
     * The charge for paying $amount (INR) by $method through $gateway.
     *
     * @return array{fee: string, percent: float, rule_id: int|null, label: string|null, free_reason: string|null}
     */
    public function quote(Booking $booking, string $method, ?string $gateway, string $amount, bool $ownGateway = false): array
    {
        $none = ['fee' => '0.00', 'percent' => 0.0, 'rule_id' => null, 'label' => null, 'free_reason' => self::FREE[$method] ?? null];
        if (isset(self::FREE[$method]) || $ownGateway || ! in_array($method, PaymentChargeRule::METHODS, true)
            || ! in_array($gateway, PaymentChargeRule::GATEWAYS, true) || BigDecimal::of($amount)->isLessThanOrEqualTo(0)
            || ! $this->customerPays($booking)) {
            return $none;
        }
        $rule = $this->ruleFor($method, $gateway, (string) $booking->module, self::isB2B($booking));
        if (! $rule || ($rule->percent <= 0 && $rule->fixed_amount <= 0)) {
            return $none;
        }

        $fee = $this->gross($amount, (float) $rule->percent, (float) $rule->fixed_amount);
        if ($fee->isLessThan((string) $rule->min_fee)) {
            $fee = BigDecimal::of((string) $rule->min_fee);
        }
        if ($rule->max_fee !== null && $rule->max_fee > 0 && $fee->isGreaterThan((string) $rule->max_fee)) {
            $fee = BigDecimal::of((string) $rule->max_fee);
        }
        $fee = $fee->toScale(2, RoundingMode::UP);

        return [
            'fee' => (string) $fee,
            'percent' => round((float) (string) $fee->multipliedBy(100)->dividedBy($amount, 4, RoundingMode::HALF_UP), 2),
            'rule_id' => $rule->id,
            'label' => $this->settings()['label'],
            'free_reason' => null,
        ];
    }

    /** The extra amount so that, after percent% + fixed and GST on both, $amount is left. */
    public function gross(string $amount, float $percent, float $fixed): BigDecimal
    {
        $gst = 1 + $this->settings()['gst_rate'] / 100;
        $keep = BigDecimal::of('1')->minus(BigDecimal::of((string) $percent)->dividedBy(100, 8, RoundingMode::HALF_UP)->multipliedBy((string) $gst));
        if ($keep->isLessThanOrEqualTo('0.5')) {
            return BigDecimal::zero()->toScale(2); // nonsense rule (50%+): charge nothing rather than something absurd
        }
        $total = BigDecimal::of($amount)->plus(BigDecimal::of((string) $fixed)->multipliedBy((string) $gst))->dividedBy($keep, 4, RoundingMode::UP);

        return $total->minus($amount)->toScale(2, RoundingMode::UP);
    }

    /** The charge on a booking (stored by CardFeeService when the method is picked). */
    public static function feeOf(Booking $booking): float
    {
        return round((float) (($booking->metadata ?? [])['pay_charge'] ?? 0), 2);
    }
}
