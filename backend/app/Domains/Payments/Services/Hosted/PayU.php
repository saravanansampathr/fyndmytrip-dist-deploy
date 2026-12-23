<?php

namespace App\Domains\Payments\Services\Hosted;

use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * PayU India hosted checkout: a form posted to PayU with a SHA-512 hash of the
 * order and the salt; PayU posts the result back with a reverse hash, and the
 * "verify_payment" API confirms it before a booking is made.
 */
class PayU implements HostedGateway
{
    use Support;

    public function requiredKeys(): array
    {
        return ['merchant_key', 'salt'];
    }

    protected function payUrl(array $c): string
    {
        return self::isLiveMode($c) ? 'https://secure.payu.in/_payment' : 'https://test.payu.in/_payment';
    }

    protected function apiUrl(array $c): string
    {
        return self::isLiveMode($c) ? 'https://info.payu.in/merchant/postservice.php?form=2' : 'https://test.payu.in/merchant/postservice.php?form=2';
    }

    public function open(PaymentGatewayConfig $config, PaymentTransaction $txn, array $context): array
    {
        return ['order_id' => $this->orderId($txn), 'hosted' => [
            'product' => mb_substr((string) $context['description'], 0, 100),
            'name' => mb_substr(trim((string) ($context['name'] ?? '')) ?: 'Customer', 0, 60),
            'email' => (string) ($context['email'] ?? ''),
            'phone' => preg_replace('/\D/', '', (string) ($context['phone'] ?? '')),
            'brand' => (string) ($context['brand_name'] ?? ''),
        ]];
    }

    public function startPage(PaymentGatewayConfig $config, PaymentTransaction $txn, string $returnUrl): string
    {
        $c = $this->creds($config);
        $h = $txn->raw_gateway_response['hosted'] ?? [];
        $f = [
            'key' => $c['merchant_key'], 'txnid' => $txn->gateway_order_id, 'amount' => $this->rupees($txn),
            'productinfo' => $h['product'] ?? 'Booking', 'firstname' => $h['name'] ?? 'Customer', 'email' => $h['email'] ?? '',
            'phone' => $h['phone'] ?? '', 'udf1' => (string) $txn->id,
        ];
        // sha512(key|txnid|amount|productinfo|firstname|email|udf1|udf2|udf3|udf4|udf5||||||salt)
        $f['hash'] = hash('sha512', implode('|', [$f['key'], $f['txnid'], $f['amount'], $f['productinfo'], $f['firstname'], $f['email'], $f['udf1'], '', '', '', '', '', '', '', '', '', $c['salt']]));
        $f['surl'] = $returnUrl;
        $f['furl'] = $returnUrl;

        return $this->autoPost($this->payUrl($c), $f, $h['brand'] ?? '');
    }

    public function returnedOrderId(Request $request): ?string
    {
        return $request->input('txnid');
    }

    public function readReturn(PaymentGatewayConfig $config, PaymentTransaction $txn, Request $request): array
    {
        $c = $this->creds($config);
        $r = $request->all();
        $parts = [$c['salt'], $r['status'] ?? '', '', '', '', '', '', $r['udf5'] ?? '', $r['udf4'] ?? '', $r['udf3'] ?? '', $r['udf2'] ?? '', $r['udf1'] ?? '',
            $r['email'] ?? '', $r['firstname'] ?? '', $r['productinfo'] ?? '', $r['amount'] ?? '', $r['txnid'] ?? '', $c['merchant_key']];
        $expected = hash('sha512', (isset($r['additionalCharges']) ? $r['additionalCharges'].'|' : '').implode('|', $parts));
        if (! hash_equals($expected, strtolower((string) ($r['hash'] ?? '')))) {
            return ['paid' => false, 'payment_id' => null, 'message' => 'The payment reply did not match. No booking was made.'];
        }
        if (($r['status'] ?? '') !== 'success') {
            return ['paid' => false, 'payment_id' => null, 'message' => 'The payment was not completed.'];
        }
        $id = $this->paid($config, $txn);

        return $id ? ['paid' => true, 'payment_id' => $id, 'message' => 'Payment received.'] : ['paid' => false, 'payment_id' => null, 'message' => 'PayU has not confirmed this payment yet.'];
    }

    public function paid(PaymentGatewayConfig $config, PaymentTransaction $txn): ?string
    {
        $c = $this->creds($config);
        try {
            $res = Http::timeout(20)->asForm()->post($this->apiUrl($c), [
                'key' => $c['merchant_key'], 'command' => 'verify_payment', 'var1' => $txn->gateway_order_id,
                'hash' => hash('sha512', $c['merchant_key'].'|verify_payment|'.$txn->gateway_order_id.'|'.$c['salt']),
            ]);
        } catch (Throwable) {
            return null;
        }
        $d = $res->json('transaction_details.'.$txn->gateway_order_id) ?? [];
        if (($d['status'] ?? '') !== 'success' || (float) ($d['amt'] ?? $d['transaction_amount'] ?? 0) + 0.005 < (float) $this->rupees($txn)) {
            return null;
        }

        return (string) ($d['mihpayid'] ?? '') ?: null;
    }

    public function refund(PaymentGatewayConfig $config, PaymentTransaction $txn, float $rupees): string
    {
        $c = $this->creds($config);
        $token = 'R'.$txn->id.'T'.time();
        $res = Http::timeout(20)->asForm()->post($this->apiUrl($c), [
            'key' => $c['merchant_key'], 'command' => 'cancel_refund_transaction', 'var1' => $txn->gateway_payment_id, 'var2' => $token,
            'var3' => number_format($rupees, 2, '.', ''),
            'hash' => hash('sha512', $c['merchant_key'].'|cancel_refund_transaction|'.$txn->gateway_payment_id.'|'.$c['salt']),
        ]);
        if ($res->failed() || (int) $res->json('status') !== 1) {
            throw new RuntimeException('PayU: '.($res->json('msg') ?? 'refund was not accepted'));
        }

        return (string) ($res->json('request_id') ?? $token);
    }

    public function test(array $c): array
    {
        if (empty($c['merchant_key']) || empty($c['salt'])) {
            return ['ok' => false, 'message' => 'Enter the PayU merchant key and salt.', 'live' => null];
        }
        try {
            // Looking up an order that does not exist: PayU answers only when the key and salt are right.
            $res = Http::timeout(15)->asForm()->post($this->apiUrl($c), [
                'key' => $c['merchant_key'], 'command' => 'verify_payment', 'var1' => 'FMTKEYCHECK',
                'hash' => hash('sha512', $c['merchant_key'].'|verify_payment|FMTKEYCHECK|'.$c['salt']),
            ]);
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Could not reach PayU. Try again in a minute.', 'live' => null];
        }
        if ($res->successful() && $res->json('status') !== null && ! str_contains(strtolower((string) $res->json('msg')), 'hash')) {
            $live = self::isLiveMode($c);

            return ['ok' => true, 'message' => 'PayU connected'.($live ? '.' : ' (test mode: no real money moves). Set Mode to live for real payments.'), 'live' => $live];
        }

        return ['ok' => false, 'message' => 'PayU refused this key and salt. Check them, and that Mode matches the keys (test or live).', 'live' => null];
    }
}
