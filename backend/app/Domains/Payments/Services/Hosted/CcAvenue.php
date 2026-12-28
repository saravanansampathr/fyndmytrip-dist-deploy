<?php

namespace App\Domains\Payments\Services\Hosted;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * CCAvenue hosted checkout: the order is encrypted with the working key and
 * posted to CCAvenue; CCAvenue posts the encrypted result back, which only the
 * working key can open. Refunds use CCAvenue's encrypted API.
 */
class CcAvenue implements HostedGateway
{
    use Support;

    public function requiredKeys(): array
    {
        return ['merchant_id', 'access_code', 'working_key'];
    }

    protected function payUrl(array $c): string
    {
        return (self::isLiveMode($c) ? 'https://secure.ccavenue.com' : 'https://test.ccavenue.com').'/transaction/transaction.do?command=initiateTransaction';
    }

    protected function apiUrl(array $c): string
    {
        return self::isLiveMode($c) ? 'https://api.ccavenue.com/apis/servlet/DoWebTrans' : 'https://apitest.ccavenue.com/apis/servlet/DoWebTrans';
    }

    /** CCAvenue's encryption: AES-128-CBC, key = MD5 of the working key, fixed IV 0..15, hex text. */
    public static function encrypt(string $plain, string $workingKey): string
    {
        return bin2hex((string) openssl_encrypt($plain, 'AES-128-CBC', md5($workingKey, true), OPENSSL_RAW_DATA, self::iv()));
    }

    public static function decrypt(string $hex, string $workingKey): string
    {
        $bin = @hex2bin(trim($hex));

        return $bin === false ? '' : (string) openssl_decrypt($bin, 'AES-128-CBC', md5($workingKey, true), OPENSSL_RAW_DATA, self::iv());
    }

    protected static function iv(): string
    {
        return implode('', array_map('chr', range(0, 15)));
    }

    public function open(PaymentGatewayConfig $config, PaymentTransaction $txn, array $context): array
    {
        return ['order_id' => $this->orderId($txn), 'hosted' => [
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
        $plain = http_build_query([
            'merchant_id' => $c['merchant_id'], 'order_id' => $txn->gateway_order_id, 'amount' => $this->rupees($txn), 'currency' => 'INR',
            'redirect_url' => $returnUrl, 'cancel_url' => $returnUrl, 'language' => 'EN',
            'billing_name' => $h['name'] ?? '', 'billing_email' => $h['email'] ?? '', 'billing_tel' => $h['phone'] ?? '',
            'merchant_param1' => (string) $txn->id,
        ]);

        return $this->autoPost($this->payUrl($c), ['encRequest' => self::encrypt($plain, $c['working_key']), 'access_code' => $c['access_code']], $h['brand'] ?? '');
    }

    /** The order id can only be read after opening the reply with the working key, so the controller tries each config. */
    public function returnedOrderId(Request $request): ?string
    {
        return $request->input('orderNo') ?: null;
    }

    public function readReturn(PaymentGatewayConfig $config, PaymentTransaction $txn, Request $request): array
    {
        $c = $this->creds($config);
        parse_str(self::decrypt((string) $request->input('encResp'), $c['working_key']), $r);
        if (($r['order_id'] ?? null) !== $txn->gateway_order_id) {
            return ['paid' => false, 'payment_id' => null, 'message' => 'The payment reply did not match. No booking was made.'];
        }
        if (($r['order_status'] ?? '') !== 'Success') {
            return ['paid' => false, 'payment_id' => null, 'message' => 'The payment was not completed.'];
        }

        // The reply is encrypted but not signed (AES-CBC can be altered without
        // the key), so "Success" in it is only a hint. CCAvenue's own order
        // status API decides, the same way PayU and Cashfree are checked.
        $paymentId = $this->confirmedPayment($c, $txn, (string) ($r['tracking_id'] ?? ''));
        if ($paymentId === null) {
            return ['paid' => false, 'payment_id' => null, 'message' => 'We could not confirm this payment with CCAvenue yet. If money was taken, it will be confirmed or returned automatically.'];
        }

        return ['paid' => true, 'payment_id' => $paymentId, 'message' => 'Payment received.'];
    }

    /** Asks CCAvenue again every time; a recorded reply alone never marks a booking paid. */
    public function paid(PaymentGatewayConfig $config, PaymentTransaction $txn): ?string
    {
        $w = $txn->raw_gateway_response['webhook'] ?? [];
        $tracking = ($w['gateway'] ?? null) === 'ccavenue' ? (string) ($w['payment_id'] ?? '') : '';

        return $this->confirmedPayment($this->creds($config), $txn, $tracking);
    }

    /**
     * CCAvenue's orderStatusTracker: the order must be Successful (or Shipped),
     * for at least the amount due, in rupees, and (when we have one) for the
     * same tracking id. Returns the tracking id, or null when not confirmed.
     */
    protected function confirmedPayment(array $c, PaymentTransaction $txn, string $tracking): ?string
    {
        try {
            $body = json_encode(array_filter(['order_no' => $txn->gateway_order_id, 'reference_no' => $tracking ?: null]));
            $res = Http::timeout(20)->withOptions(['allow_redirects' => false])->asForm()->post($this->apiUrl($c), [
                'enc_request' => self::encrypt((string) $body, $c['working_key']), 'access_code' => $c['access_code'],
                'command' => 'orderStatusTracker', 'request_type' => 'JSON', 'response_type' => 'JSON', 'version' => '1.2',
            ]);
            parse_str((string) $res->body(), $out);
            if ($res->failed() || (string) ($out['status'] ?? '1') !== '0') {
                return null;
            }
            $reply = json_decode(self::decrypt((string) ($out['enc_response'] ?? ''), $c['working_key']), true) ?: [];
            $o = $reply['Order_Status_Result'] ?? $reply;
            $status = strtolower((string) ($o['order_status'] ?? ''));
            $amount = (float) ($o['order_amt'] ?? $o['order_gross_amt'] ?? 0);
            $currency = strtoupper((string) ($o['order_currncy'] ?? $o['order_currency'] ?? 'INR'));
            $ref = (string) ($o['reference_no'] ?? '');
            if ((string) ($o['order_no'] ?? '') !== (string) $txn->gateway_order_id
                || ! in_array($status, ['successful', 'shipped'], true)
                || $amount + 0.005 < (float) $this->rupees($txn)
                || $currency !== 'INR'
                || ($tracking !== '' && $ref !== '' && $ref !== $tracking)) {
                return null;
            }

            return $ref !== '' ? $ref : ($tracking !== '' ? $tracking : null);
        } catch (Throwable) {
            return null;
        }
    }

    public function refund(PaymentGatewayConfig $config, PaymentTransaction $txn, float $rupees): string
    {
        $c = $this->creds($config);
        $ref = 'R'.$txn->id.'T'.time();
        $body = json_encode(['reference_no' => $txn->gateway_payment_id, 'refund_amount' => number_format($rupees, 2, '.', ''), 'refund_ref_no' => $ref]);
        $res = Http::timeout(20)->asForm()->post($this->apiUrl($c), [
            'enc_request' => self::encrypt($body, $c['working_key']), 'access_code' => $c['access_code'],
            'command' => 'refundOrder', 'request_type' => 'JSON', 'response_type' => 'JSON', 'version' => '1.1',
        ]);
        parse_str((string) $res->body(), $out);
        $reply = json_decode(self::decrypt((string) ($out['enc_response'] ?? ''), $c['working_key']), true) ?: [];
        $r = $reply['Refund_Order_Result'] ?? $reply;
        if ($res->failed() || (string) ($out['status'] ?? '1') !== '0' || (string) ($r['refund_status'] ?? '1') !== '0') {
            throw new RuntimeException('CCAvenue: '.($r['reason'] ?? $out['enc_response'] ?? 'refund was not accepted'));
        }

        return $ref;
    }

    public function test(array $c): array
    {
        foreach ($this->requiredKeys() as $k) {
            if (empty($c[$k])) {
                return ['ok' => false, 'message' => 'Enter the CCAvenue merchant ID, access code and working key.', 'live' => null];
            }
        }
        if (! preg_match('/^\d+$/', (string) $c['merchant_id']) || strlen((string) $c['working_key']) < 16) {
            return ['ok' => false, 'message' => 'The merchant ID is digits only and the working key is 32 characters. Copy them again from the CCAvenue dashboard.', 'live' => null];
        }
        $live = self::isLiveMode($c);

        // CCAvenue has no harmless key check; the first payment confirms the keys.
        return ['ok' => true, 'message' => 'CCAvenue details saved'.($live ? '' : ' (test mode: no real money moves)').'. CCAvenue has no key check, so the first payment confirms them.', 'live' => $live];
    }
}
