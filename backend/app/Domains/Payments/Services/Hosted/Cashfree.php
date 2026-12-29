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
 * Cashfree Payments hosted checkout: an order is created with Cashfree's API, the
 * customer pays on Cashfree's page (opened with Cashfree's own script), and the
 * order's status is read back from Cashfree's API before anything is trusted.
 */
class Cashfree implements HostedGateway
{
    use Support;

    protected const VERSION = '2023-08-01';

    public function requiredKeys(): array
    {
        return ['app_id', 'secret_key'];
    }

    protected function api(array $c)
    {
        return Http::timeout(20)->acceptJson()->withHeaders([
            'x-client-id' => $c['app_id'], 'x-client-secret' => $c['secret_key'], 'x-api-version' => self::VERSION,
        ])->baseUrl(self::isLiveMode($c) ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg');
    }

    public function open(PaymentGatewayConfig $config, PaymentTransaction $txn, array $context): array
    {
        $c = $this->creds($config);
        $phone = substr(preg_replace('/\D/', '', (string) ($context['phone'] ?? '')), -10);
        if (strlen($phone) !== 10) {
            throw new PaymentNotVerifiedException('Please add a 10-digit mobile number to the booking to pay with Cashfree, or choose another payment option.');
        }
        $orderId = $this->orderId($txn);
        $res = $this->api($c)->post('/orders', [
            'order_id' => $orderId,
            'order_amount' => (float) $this->rupees($txn),
            'order_currency' => 'INR',
            'customer_details' => array_filter([
                'customer_id' => 'C'.($txn->booking_id ?: $txn->id), 'customer_phone' => $phone,
                'customer_email' => $context['email'] ?? null, 'customer_name' => $context['name'] ?? null,
            ]),
            'order_note' => mb_substr((string) $context['description'], 0, 200),
            'order_meta' => array_filter([
                'return_url' => $context['hosted_return_url'].'?order_id={order_id}',
                // Kept to the method picked on our page when the price depends on it (payment charge, method-only code).
                'payment_methods' => \App\Domains\PaymentOffers\Services\AfterPaymentService::cashfreeMethods($txn),
            ]),
        ]);
        if ($res->failed()) {
            throw new RuntimeException('Cashfree: '.($res->json('message') ?? 'could not open the payment'));
        }

        return ['order_id' => $orderId, 'hosted' => ['session' => $res->json('payment_session_id')]];
    }

    public function startPage(PaymentGatewayConfig $config, PaymentTransaction $txn, string $returnUrl): string
    {
        $c = $this->creds($config);
        $session = json_encode((string) ($txn->raw_gateway_response['hosted']['session'] ?? ''));
        $mode = json_encode(self::isLiveMode($c) ? 'production' : 'sandbox');

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Opening the payment page</title>'
            .'<script src="https://sdk.cashfree.com/js/v3/cashfree.js"></script>'
            .'<style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:90vh;color:#1e1c66}</style></head>'
            .'<body><p>Opening the secure payment page…</p>'
            .'<script>Cashfree({mode:'.$mode.'}).checkout({paymentSessionId:'.$session.',redirectTarget:"_self"});</script></body></html>';
    }

    public function returnedOrderId(Request $request): ?string
    {
        return $request->input('order_id');
    }

    public function readReturn(PaymentGatewayConfig $config, PaymentTransaction $txn, Request $request): array
    {
        $id = $this->paid($config, $txn);

        return $id ? ['paid' => true, 'payment_id' => $id, 'message' => 'Payment received.'] : ['paid' => false, 'payment_id' => null, 'message' => 'The payment was not completed.'];
    }

    public function paid(PaymentGatewayConfig $config, PaymentTransaction $txn): ?string
    {
        $c = $this->creds($config);
        try {
            $order = $this->api($c)->get('/orders/'.$txn->gateway_order_id);
            if ($order->failed() || $order->json('order_status') !== 'PAID' || (float) $order->json('order_amount') + 0.005 < (float) $this->rupees($txn)
                || $order->json('order_currency') !== 'INR') {
                return null;
            }
            $payments = $this->api($c)->get('/orders/'.$txn->gateway_order_id.'/payments');
            $ok = collect($payments->json() ?: [])->firstWhere('payment_status', 'SUCCESS');

            return (string) ($ok['cf_payment_id'] ?? '') ?: (string) $order->json('cf_order_id');
        } catch (Throwable) {
            return null;
        }
    }

    public function refund(PaymentGatewayConfig $config, PaymentTransaction $txn, float $rupees): string
    {
        $c = $this->creds($config);
        $refundId = 'R'.$txn->id.'T'.time();
        $res = $this->api($c)->post('/orders/'.$txn->gateway_order_id.'/refunds', ['refund_amount' => round($rupees, 2), 'refund_id' => $refundId]);
        if ($res->failed()) {
            throw new RuntimeException('Cashfree: '.($res->json('message') ?? 'refund was not accepted'));
        }

        return (string) ($res->json('cf_refund_id') ?? $refundId);
    }

    public function test(array $c): array
    {
        if (empty($c['app_id']) || empty($c['secret_key'])) {
            return ['ok' => false, 'message' => 'Enter the Cashfree App ID and Secret key.', 'live' => null];
        }
        try {
            // An order id that does not exist: 404 means the keys were accepted, 401 means they were not.
            $res = $this->api($c)->get('/orders/FMTKEYCHECK'.time());
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'Could not reach Cashfree. Try again in a minute.', 'live' => null];
        }
        if (in_array($res->status(), [200, 404], true)) {
            $live = self::isLiveMode($c);

            return ['ok' => true, 'message' => 'Cashfree connected'.($live ? '.' : ' (test mode: no real money moves). Set Mode to live for real payments.'), 'live' => $live];
        }

        return ['ok' => false, 'message' => 'Cashfree refused these keys. Check them, and that Mode matches the keys (test or live).', 'live' => null];
    }
}
