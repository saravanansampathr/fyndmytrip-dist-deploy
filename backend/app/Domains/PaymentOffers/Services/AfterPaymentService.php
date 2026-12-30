<?php

namespace App\Domains\PaymentOffers\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Payments\Services\Hosted\PayU;
use App\Domains\Payments\Services\PaymentChargeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * After a gateway confirms a payment (PaymentGatewayService::settle), read
 * back from the gateway how it was actually paid and put things right:
 *
 * - The payment charge was worked out for the method the customer picked on
 *   our page. If the gateway shows a cheaper (or free) method was used, such
 *   as UPI or a RuPay debit card, which must never carry a charge, the
 *   difference is refunded to the card / UPI at once and the booking's
 *   charge line is corrected.
 * - A discount taken by the gateway's own offer (Razorpay Offers / Cashfree
 *   Offers) is recorded on the booking as "Bank / wallet offer".
 * - What was used (method, card network and type, bank, wallet app) is kept
 *   on the payment, for cashback offers and the accounts team.
 *
 * Never stops a paid booking: anything that fails here is logged and left
 * on the booking's activity for staff.
 */
class AfterPaymentService
{
    /** Razorpay checkout "method" switches for each of our methods (fmt-pay-offers.js passes them on). */
    protected const RAZORPAY_METHOD = [
        'credit_card' => ['card' => true], 'debit_card' => ['card' => true], 'netbanking' => ['netbanking' => true],
        'wallet' => ['wallet' => true], 'upi' => ['upi' => true],
    ];

    /** Cashfree order_meta.payment_methods codes. */
    protected const CASHFREE_METHOD = ['credit_card' => 'cc', 'debit_card' => 'dc', 'netbanking' => 'nb', 'wallet' => 'app', 'upi' => 'upi'];

    public function handle(PaymentTransaction $txn, ?PaymentGatewayConfig $config, ?string $paymentId): void
    {
        try {
            $booking = $txn->booking_id ? Booking::withoutTenantScope()->find($txn->booking_id) : null;
            if (! $booking) {
                return;
            }
            $paidWith = $config && $paymentId ? $this->paidWith($config, $txn, $paymentId) : ['method' => $txn->method, 'source' => 'simulated'];
            $raw = $txn->raw_gateway_response ?? [];
            $raw['paid_with'] = $paidWith;
            $txn->forceFill(['raw_gateway_response' => $raw])->save();

            $this->recordGatewayOffer($booking, $txn, $paidWith);
            $this->correctCharge($booking, $txn->fresh(), $config, $paidWith);
        } catch (\Throwable $e) {
            Log::warning('after-payment check failed', ['transaction_id' => $txn->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * How the gateway says it was paid.
     *
     * @return array{method: string|null, network?: string|null, card_type?: string|null, bank?: string|null, provider?: string|null, iin?: string|null, offer_id?: string|null, amount_paid?: float|null, source: string}
     */
    public function paidWith(PaymentGatewayConfig $config, PaymentTransaction $txn, string $paymentId): array
    {
        $c = $config->credentials_encrypted ?? [];
        try {
            if ($config->gateway === 'razorpay') {
                $p = Http::timeout(15)->withBasicAuth($c['key_id'], $c['key_secret'])->acceptJson()->get("https://api.razorpay.com/v1/payments/{$paymentId}", ['expand' => ['card']]);
                if ($p->failed()) {
                    return ['method' => $txn->method, 'source' => 'razorpay', 'unread' => true];
                }
                $card = $p->json('card') ?: [];
                $method = match ($p->json('method')) {
                    'card' => (($card['type'] ?? '') === 'debit' ? 'debit_card' : 'credit_card'),
                    'netbanking' => 'netbanking', 'wallet' => 'wallet', 'upi' => 'upi', 'emi' => 'emi', 'paylater' => 'paylater',
                    default => $p->json('method'),
                };

                return [
                    'method' => $method, 'network' => $card['network'] ?? null, 'card_type' => $card['type'] ?? null,
                    'bank' => $card['issuer'] ?? $p->json('bank'), 'provider' => $p->json('wallet'), 'iin' => $card['iin'] ?? null,
                    'offer_id' => $p->json('offer_id'), 'amount_paid' => round(((int) $p->json('amount')) / 100, 2), 'source' => 'razorpay',
                ];
            }
            if ($config->gateway === 'cashfree') {
                $res = Http::timeout(15)->acceptJson()->withHeaders(['x-client-id' => $c['app_id'] ?? '', 'x-client-secret' => $c['secret_key'] ?? '', 'x-api-version' => '2023-08-01'])
                    ->baseUrl(PayU::isLiveMode($c) ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg')
                    ->get('/orders/'.$txn->gateway_order_id.'/payments');
                $ok = collect($res->json() ?: [])->firstWhere('payment_status', 'SUCCESS') ?: [];
                $pm = $ok['payment_method'] ?? [];
                $card = $pm['card'] ?? [];
                $group = (string) ($ok['payment_group'] ?? '');
                $method = match (true) {
                    str_contains($group, 'credit_card') => 'credit_card', str_contains($group, 'debit_card') => 'debit_card',
                    str_contains($group, 'upi') => 'upi', str_contains($group, 'net_banking') => 'netbanking',
                    str_contains($group, 'wallet') || isset($pm['app']) => 'wallet', str_contains($group, 'emi') => 'emi',
                    str_contains($group, 'pay_later') => 'paylater', default => $txn->method,
                };
                $offers = $ok['payment_offers'] ?? [];

                return [
                    'method' => $method, 'network' => $card['card_network'] ?? null,
                    'card_type' => isset($card['card_type']) ? str_replace('_card', '', (string) $card['card_type']) : null,
                    'bank' => $card['card_bank_name'] ?? ($pm['netbanking']['netbanking_bank_name'] ?? null), 'provider' => $pm['app']['provider'] ?? null,
                    'iin' => null, 'offer_id' => $offers[0]['offer_id'] ?? ($offers[0]['offer_code'] ?? null),
                    'amount_paid' => isset($ok['payment_amount']) ? round((float) $ok['payment_amount'], 2) : null, 'source' => 'cashfree',
                ];
            }
        } catch (\Throwable $e) {
            Log::info('could not read payment details', ['gateway' => $config->gateway, 'error' => $e->getMessage()]);
        }

        return ['method' => $txn->method, 'source' => $config->gateway, 'unread' => true];
    }

    /** Our charge key for what was used: RuPay debit and UPI are always free. */
    public static function chargeMethod(array $paidWith): ?string
    {
        $m = $paidWith['method'] ?? null;
        if ($m === 'debit_card' && strtolower((string) ($paidWith['network'] ?? '')) === 'rupay') {
            return 'rupay_debit';
        }

        return $m;
    }

    protected function correctCharge(Booking $booking, PaymentTransaction $txn, ?PaymentGatewayConfig $config, array $paidWith): void
    {
        $applied = PaymentChargeService::feeOf($booking);
        if ($applied <= 0 || ! empty($paidWith['unread'])) {
            return;
        }
        $actual = self::chargeMethod($paidWith);
        if ($actual === null || $actual === $txn->method) {
            return;
        }
        $base = number_format((float) $txn->amount - (float) $txn->card_fee, 2, '.', '');
        $should = (float) app(PaymentChargeService::class)->quote($booking, $actual, $txn->gateway, $base)['fee'];
        $over = round($applied - $should, 2);
        if ($over <= 0) {
            return;
        }

        $refundId = null;
        $error = null;
        if ($config) {
            try {
                $refundId = app(GatewayClient::class)->refund($config, $txn, $over);
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
        $meta = $booking->metadata ?? [];
        $meta['pay_charge'] = $should > 0 ? number_format($should, 2, '.', '') : null;
        $meta['pay_charge_refund'] = ['amount' => $over, 'paid_with' => $actual, 'refund_id' => $refundId, 'error' => $error, 'at' => now()->toIso8601String()];
        $booking->metadata = array_filter($meta, fn ($v) => $v !== null);
        $booking->total_amount = $booking->recalculateTotal();
        \App\Domains\Audit\Services\BookingMoneyTrail::saveQuietly($booking); // charge refunded: total changes

        $label = PaymentOfferService::METHOD_LABELS[$actual] ?? ($actual === 'rupay_debit' ? 'RuPay debit card' : $actual);
        BookingEvent::log($booking->id, $error ? BookingEvent::TYPE_REFUND_FAILED : BookingEvent::TYPE_REFUND_INITIATED,
            $error
                ? "Paid by {$label}, which has no payment charge: refund of ₹".number_format($over, 2).' could not be sent automatically ('.$error.'). Accounts to refund it.'
                : "Paid by {$label}, which has no payment charge: ₹".number_format($over, 2).' charge refunded to the card / UPI'.($refundId ? " (refund {$refundId})" : '').'.',
            null, ['pay_charge_refund' => $over, 'paid_with' => $actual]);
    }

    protected function recordGatewayOffer(Booking $booking, PaymentTransaction $txn, array $paidWith): void
    {
        $offer = PaymentOfferService::gatewayOffer((string) ($paidWith['source'] ?? ''), $paidWith['offer_id'] ?? null);
        $paid = $paidWith['amount_paid'] ?? null;
        $expected = (float) ($txn->charge_amount ?? $txn->amount);
        if (! $offer || $paid === null || $paid >= $expected - 0.009 || (float) ($txn->fx_rate ?: 1) != 1.0) {
            return;
        }
        $discount = round($expected - $paid, 2);
        $meta = $booking->metadata ?? [];
        $meta['gateway_offer_discount'] = number_format($discount, 2, '.', '');
        $meta['gateway_offer'] = ['offer_id' => $paidWith['offer_id'], 'payment_offer_id' => $offer->id, 'title' => $offer->title];
        $booking->metadata = $meta;
        $booking->total_amount = $booking->recalculateTotal();
        \App\Domains\Audit\Services\BookingMoneyTrail::saveQuietly($booking); // gateway offer: total changes
        \App\Domains\PaymentOffers\Models\PaymentOfferClaim::query()->firstOrCreate(
            ['payment_offer_id' => $offer->id, 'booking_id' => $booking->id],
            ['user_id' => $booking->created_by_user_id, 'payment_transaction_id' => $txn->id, 'amount' => $discount, 'status' => 'discounted', 'paid_with' => $paidWith],
        );
        BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, "Gateway offer \"{$offer->title}\" took ₹".number_format($discount, 2).' off on the payment page.', null, ['gateway_offer' => $paidWith['offer_id']]);
    }

    /**
     * What the gateway's page should be kept to, when the price depends on
     * the method (a payment charge) or a code only works with one method.
     *
     * @return array{method: string, razorpay: array<string, bool>}|null
     */
    public static function lockFor(PaymentTransaction $txn, string $method): ?array
    {
        if (! isset(self::RAZORPAY_METHOD[$method])) {
            return null;
        }
        $booking = $txn->booking_id ? Booking::withoutTenantScope()->find($txn->booking_id) : null;
        $locked = (float) $txn->card_fee > 0 || ($booking && self::couponLocked($booking));
        if (! $locked) {
            return null;
        }
        $off = ['card' => false, 'netbanking' => false, 'wallet' => false, 'upi' => false, 'emi' => false, 'paylater' => false, 'cardless_emi' => false];

        return ['method' => $method, 'razorpay' => array_merge($off, self::RAZORPAY_METHOD[$method])];
    }

    /** Cashfree: keep its page to the method picked when the price depends on it. */
    public static function cashfreeMethods(PaymentTransaction $txn): ?string
    {
        return $txn->method && isset(self::CASHFREE_METHOD[$txn->method]) && self::lockFor($txn, (string) $txn->method)
            ? self::CASHFREE_METHOD[$txn->method] : null;
    }

    protected static function couponLocked(Booking $booking): bool
    {
        try {
            $code = $booking->coupon_code;

            return $code && ! empty(\App\Domains\Coupons\Models\Coupon::query()->where('code', $code)->value('payment_methods'));
        } catch (\Throwable) {
            return false;
        }
    }
}
