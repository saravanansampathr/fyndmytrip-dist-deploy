<?php

namespace App\Domains\Payments\Services;

use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The real gateway calls: open an order / checkout session, check a payment
 * really happened, refund it, and verify webhooks. Razorpay (popup) and Stripe
 * (hosted page) are here; PayU, Cashfree and CCAvenue (hosted pages, rupees
 * only) are in Hosted/. Keys come from Admin → Payment gateways; test keys
 * work end to end without moving real money.
 */
class GatewayClient
{
    public const SUPPORTED = ['razorpay', 'stripe', 'payu', 'cashfree', 'ccavenue'];

    /** Gateways whose own page the customer is sent to; they take Indian rupees only. */
    public const HOSTED = [
        'payu' => Hosted\PayU::class,
        'cashfree' => Hosted\Cashfree::class,
        'ccavenue' => Hosted\CcAvenue::class,
    ];

    public static function hosted(string $gateway): ?Hosted\HostedGateway
    {
        return isset(self::HOSTED[$gateway]) ? app(self::HOSTED[$gateway]) : null;
    }

    /** Currencies charged in whole units (no paise/cents). */
    protected const ZERO_DECIMAL = ['JPY', 'KRW', 'VND'];

    protected const THREE_DECIMAL = ['KWD', 'BHD', 'OMR', 'JOD', 'TND'];

    /** The active config with usable keys for this gateway, tenant's own first. */
    /**
     * @param  bool|null  $own  for a partner: true = its own keys, false = ours
     *                          (e.g. own mode but the wallet can't cover this
     *                          booking), null = whatever the partner chose.
     */
    public function configFor(string $gateway, ?Tenant $tenant, ?bool $own = null): ?PaymentGatewayConfig
    {
        if (! in_array($gateway, self::SUPPORTED, true)) {
            return null;
        }

        // A partner (white-label / API partner / agent) uses EITHER its own
        // tested keys OR ours, as chosen in Partner gateways — never a mix,
        // so it is always clear who collected the money.
        $settings = app(PartnerGatewaySettings::class);
        if ($settings->isPartner($tenant)) {
            if ($own ?? $settings->usesOwn($tenant, 'payment')) {
                return $settings->ownPaymentConfigs($tenant)->firstWhere('gateway', $gateway);
            }

            return PaymentGatewayConfig::query()->whereNull('tenant_id')->where('gateway', $gateway)->where('is_active', true)
                ->orderBy('priority')->get()->first(fn ($c) => $this->hasKeys($c));
        }

        $rows = PaymentGatewayConfig::query()->where('gateway', $gateway)->where('is_active', true)
            ->where(fn ($q) => $q->where('tenant_id', $tenant?->id ?? 0)->orWhereNull('tenant_id'))
            ->orderByDesc('tenant_id')->orderBy('priority')->get();

        return $rows->first(fn ($c) => $this->hasKeys($c));
    }

    /**
     * The exact keys that opened this payment (pinned at checkout), so the
     * webhook check, status poll and refund use the same account even if
     * the partner has switched gateways since. Older payments fall back
     * to the current choice.
     */
    public function configForTransaction(PaymentTransaction $txn): ?PaymentGatewayConfig
    {
        if ($txn->gateway_config_id) {
            $config = PaymentGatewayConfig::query()->find($txn->gateway_config_id);
            // The pinned row must belong to the payment's own tenant (or be ours).
            if ($config && ($config->tenant_id === null || (int) $config->tenant_id === (int) $txn->tenant_id) && $this->hasKeys($config)) {
                return $config;
            }

            return null;
        }

        return $txn->gateway ? $this->configFor($txn->gateway, Tenant::find($txn->tenant_id)) : null;
    }

    public function hasKeys(PaymentGatewayConfig $config): bool
    {
        $c = $config->credentials_encrypted ?? [];

        return match ($config->gateway) {
            'razorpay' => str_starts_with((string) ($c['key_id'] ?? ''), 'rzp_') && ! empty($c['key_secret']),
            'stripe' => str_starts_with((string) ($c['secret_key'] ?? ''), 'sk_'),
            default => ($h = self::hosted($config->gateway)) !== null
                && collect($h->requiredKeys())->every(fn ($k) => trim((string) ($c[$k] ?? '')) !== ''),
        };
    }

    public function isLive(PaymentGatewayConfig $config): bool
    {
        $c = $config->credentials_encrypted ?? [];
        if (self::hosted($config->gateway)) {
            return Hosted\PayU::isLiveMode($c);
        }

        return str_starts_with((string) ($c['key_id'] ?? $c['secret_key'] ?? ''), $config->gateway === 'stripe' ? 'sk_live_' : 'rzp_live_');
    }

    public static function minorUnits(float $amount, string $currency): int
    {
        $currency = strtoupper($currency);
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            return (int) round($amount);
        }
        // Kuwaiti dinar, Bahraini dinar, Omani rial: 3 decimals, and Stripe
        // wants the last digit 0 (amount in fils, rounded to 10).
        if (in_array($currency, self::THREE_DECIMAL, true)) {
            return (int) (round($amount * 100) * 10);
        }

        return (int) round($amount * 100);
    }

    /**
     * @return array<string, mixed> what the browser needs to show the gateway's own payment page
     */
    public function openCheckout(PaymentGatewayConfig $config, PaymentTransaction $txn, array $context): array
    {
        $c = $config->credentials_encrypted;
        $amount = (float) ($txn->charge_amount ?? $txn->amount);
        $currency = strtoupper($txn->charge_currency ?? $txn->currency);

        if ($hosted = self::hosted($config->gateway)) {
            if ($currency !== 'INR') {
                throw new PaymentNotVerifiedException('This payment option takes Indian rupees only. Please choose INR or another payment option.');
            }
            $opened = $hosted->open($config, $txn, $context + ['hosted_return_url' => route('payments.hosted.return', ['gateway' => $config->gateway])]);
            $raw = $txn->raw_gateway_response ?? [];
            $raw['hosted'] = ($opened['hosted'] ?? []) + ['return_url' => $context['return_url'] ?? null];
            unset($raw['webhook']);
            $txn->forceFill(['raw_gateway_response' => $raw, 'gateway_order_id' => $opened['order_id']])->save();

            return [
                'mode' => 'hosted',
                'order_id' => $opened['order_id'],
                // Our own page that hands the customer to the gateway (signed, so only this payment can open it).
                'checkout_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute('payments.hosted.start', now()->addHours(2), ['transaction' => $txn->id]),
                'amount' => self::minorUnits($amount, $currency),
                'currency' => $currency,
            ];
        }

        if ($config->gateway === 'razorpay') {
            $res = Http::withBasicAuth($c['key_id'], $c['key_secret'])->acceptJson()->post('https://api.razorpay.com/v1/orders', [
                'amount' => self::minorUnits($amount, $currency),
                'currency' => $currency,
                'receipt' => substr((string) $context['reference'], 0, 40),
                'notes' => ['booking_id' => (string) $txn->booking_id, 'transaction_id' => (string) $txn->id],
            ] + (($offers = \App\Domains\PaymentOffers\Services\PaymentOfferService::razorpayOfferIds($txn->booking_id)) ? ['offers' => $offers] : []));
            $this->ensureOk($res, 'Razorpay');

            return [
                'mode' => 'razorpay',
                'order_id' => $res->json('id'),
                'key_id' => $c['key_id'],
                'amount' => self::minorUnits($amount, $currency),
                'currency' => $currency,
                'name' => $context['brand_name'],
                'description' => $context['description'],
                'prefill' => ['email' => $context['email'] ?? '', 'contact' => $context['phone'] ?? ''],
            ];
        }

        $res = Http::withToken($c['secret_key'])->asForm()->post('https://api.stripe.com/v1/checkout/sessions', [
            'mode' => 'payment',
            'success_url' => $context['return_url'].'?status=success&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $context['return_url'].'?status=cancelled',
            'customer_email' => $context['email'] ?: null,
            'client_reference_id' => (string) $txn->id,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($currency),
                    'unit_amount' => self::minorUnits($amount, $currency),
                    'product_data' => ['name' => $context['description']],
                ],
            ]],
            'metadata' => ['booking_id' => (string) $txn->booking_id, 'transaction_id' => (string) $txn->id],
            'payment_intent_data' => ['metadata' => ['booking_id' => (string) $txn->booking_id, 'transaction_id' => (string) $txn->id]],
        ]);
        $this->ensureOk($res, 'Stripe');

        return [
            'mode' => 'stripe',
            'order_id' => $res->json('id'),
            'checkout_url' => $res->json('url'),
            'publishable_key' => $c['publishable_key'] ?? null,
            'amount' => self::minorUnits($amount, $currency),
            'currency' => $currency,
        ];
    }

    /**
     * Confirms with the gateway that this transaction's order was paid in
     * full. Returns the gateway's payment id.
     *
     * @throws PaymentNotVerifiedException
     */
    public function verify(PaymentGatewayConfig $config, PaymentTransaction $txn, array $input): string
    {
        $c = $config->credentials_encrypted;
        $expected = self::minorUnits((float) ($txn->charge_amount ?? $txn->amount), $txn->charge_currency ?? $txn->currency);
        $webhook = $txn->raw_gateway_response['webhook'] ?? null;

        if ($hosted = self::hosted($config->gateway)) {
            // Asked again from the gateway itself (CCAvenue: what its encrypted reply said on arrival).
            $paymentId = $hosted->paid($config, $txn);
            if (! $paymentId) {
                throw new PaymentNotVerifiedException('The payment has not been completed yet.');
            }

            return $paymentId;
        }

        if ($config->gateway === 'razorpay') {
            $paymentId = (string) ($input['razorpay_payment_id'] ?? '');
            $signature = (string) ($input['razorpay_signature'] ?? '');

            if ($paymentId && $signature) {
                $valid = hash_equals(hash_hmac('sha256', $txn->gateway_order_id.'|'.$paymentId, $c['key_secret']), $signature);
                if (! $valid) {
                    throw new PaymentNotVerifiedException('The payment signature did not match. No booking was made; if money was taken it will be refunded.');
                }
            } elseif (! empty($webhook['payment_id'])) {
                $paymentId = $webhook['payment_id'];
            } else {
                throw new PaymentNotVerifiedException('The payment has not been completed yet.');
            }

            $res = Http::withBasicAuth($c['key_id'], $c['key_secret'])->acceptJson()->get("https://api.razorpay.com/v1/payments/{$paymentId}");
            $this->ensureOk($res, 'Razorpay');
            // Less than the order only when one of our own Razorpay Offers took it off (recorded by
            // AfterPaymentService), and by no more than that offer gives on this amount, plus ₹1 for
            // rounding: a wrongly set offer on Razorpay's side can't let a far smaller payment through.
            $offer = \App\Domains\PaymentOffers\Services\PaymentOfferService::gatewayOffer('razorpay', $res->json('offer_id'));
            $offerCut = $offer !== null
                && $expected - (int) $res->json('amount') <= (int) round($offer->rewardOn($expected / 100) * 100) + 100;
            if ($res->json('order_id') !== $txn->gateway_order_id || ((int) $res->json('amount') < $expected && ! $offerCut)
                || strtoupper((string) $res->json('currency')) !== strtoupper((string) ($txn->charge_currency ?? $txn->currency))
                || ! in_array($res->json('status'), ['captured', 'authorized'], true)) {
                throw new PaymentNotVerifiedException('Razorpay has not confirmed this payment.');
            }
            if ($res->json('status') === 'authorized') {
                // Accounts without auto-capture: capture now so it settles.
                $cap = Http::withBasicAuth($c['key_id'], $c['key_secret'])->acceptJson()->post("https://api.razorpay.com/v1/payments/{$paymentId}/capture", [
                    'amount' => (int) $res->json('amount'), 'currency' => $res->json('currency'),
                ]);
                $this->ensureOk($cap, 'Razorpay');
            }

            return $paymentId;
        }

        $res = Http::withToken($c['secret_key'])->acceptJson()->get("https://api.stripe.com/v1/checkout/sessions/{$txn->gateway_order_id}");
        $this->ensureOk($res, 'Stripe');
        if ($res->json('payment_status') !== 'paid' || (int) $res->json('amount_total') < $expected
            || strtoupper((string) $res->json('currency')) !== strtoupper((string) ($txn->charge_currency ?? $txn->currency))) {
            throw new PaymentNotVerifiedException('Stripe has not confirmed this payment yet.');
        }

        return (string) ($res->json('payment_intent') ?: $txn->gateway_order_id);
    }

    /** Status of a Stripe checkout session (for the popup to poll). */
    public function sessionPaid(PaymentGatewayConfig $config, PaymentTransaction $txn): bool
    {
        if (self::hosted($config->gateway)) {
            // The return page records the verified result; until then ask the gateway (Cashfree, PayU).
            return ! empty($txn->raw_gateway_response['webhook']['payment_id']) || self::hosted($config->gateway)->paid($config, $txn) !== null;
        }
        if ($config->gateway !== 'stripe') {
            return ! empty($txn->raw_gateway_response['webhook']['payment_id']);
        }
        $res = Http::withToken($config->credentials_encrypted['secret_key'])->acceptJson()->get("https://api.stripe.com/v1/checkout/sessions/{$txn->gateway_order_id}");

        return $res->successful() && $res->json('payment_status') === 'paid';
    }

    /**
     * Refunds part or all of a payment, in the currency it was charged in.
     * Returns the gateway's refund id.
     */
    public function refund(PaymentGatewayConfig $config, PaymentTransaction $txn, float $amountInBookingCurrency): string
    {
        $c = $config->credentials_encrypted;
        $rate = (float) ($txn->fx_rate ?: 1);
        $currency = $txn->charge_currency ?? $txn->currency;
        $minor = min(
            self::minorUnits($amountInBookingCurrency * $rate, $currency),
            self::minorUnits((float) ($txn->charge_amount ?? $txn->amount), $currency),
        );

        if ($hosted = self::hosted($config->gateway)) {
            return $hosted->refund($config, $txn, $minor / 100);
        }

        if ($config->gateway === 'razorpay') {
            $res = Http::withBasicAuth($c['key_id'], $c['key_secret'])->acceptJson()
                ->post("https://api.razorpay.com/v1/payments/{$txn->gateway_payment_id}/refund", ['amount' => $minor, 'speed' => 'normal']);
            $this->ensureOk($res, 'Razorpay');

            return (string) $res->json('id');
        }

        $res = Http::withToken($c['secret_key'])->asForm()->post('https://api.stripe.com/v1/refunds', [
            'payment_intent' => $txn->gateway_payment_id,
            'amount' => $minor,
        ]);
        $this->ensureOk($res, 'Stripe');

        return (string) $res->json('id');
    }

    /** Checks a webhook really came from the gateway (signature with the webhook secret). */
    public function verifyWebhook(string $gateway, string $payload, ?string $signatureHeader, string $secret): bool
    {
        if (! $signatureHeader || $secret === '') {
            return false;
        }

        if ($gateway === 'razorpay') {
            return hash_equals(hash_hmac('sha256', $payload, $secret), $signatureHeader);
        }

        // Stripe: "t=timestamp,v1=signature", signed over "timestamp.payload".
        $parts = [];
        foreach (explode(',', $signatureHeader) as $kv) {
            [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, '');
            $parts[$k][] = $v;
        }
        $t = $parts['t'][0] ?? null;
        if (! $t || abs(time() - (int) $t) > 600) {
            return false;
        }
        $expected = hash_hmac('sha256', $t.'.'.$payload, $secret);
        foreach ($parts['v1'] ?? [] as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    protected function ensureOk($response, string $gateway): void
    {
        if ($response->failed()) {
            $msg = $response->json('error.description') ?? $response->json('error.message') ?? mb_substr($response->body(), 0, 300);
            throw new RuntimeException("{$gateway}: {$msg}");
        }
    }
}
