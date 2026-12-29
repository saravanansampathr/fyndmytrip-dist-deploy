<?php

namespace App\Http\Controllers\Api;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\GatewayClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The two pages around a hosted gateway's payment page (PayU, Cashfree, CCAvenue):
 *
 *  - start:  opened by the app or website from /payments/checkout's checkout_url (a signed link
 *            for one payment); it hands the customer to the gateway's page.
 *  - return: where the gateway sends the customer back. The reply is checked with the gateway's
 *            own hash, encryption or API before anything is recorded, then the customer is sent
 *            to the site's payment-return page, which closes the window.
 *
 * Nothing is confirmed here: the app or website sees the payment on its status poll and makes
 * the normal pay call, which checks with the gateway once more.
 */
class HostedPaymentController extends Controller
{
    public function __construct(protected GatewayClient $client)
    {
    }

    public function start(Request $request, int $transaction)
    {
        abort_unless($request->hasValidSignature(), 403, 'This payment link has expired. Please go back and choose Pay again.');
        $txn = PaymentTransaction::withoutTenantScope()->findOrFail($transaction);
        abort_unless($txn->status === PaymentTransaction::STATUS_INITIATED && $txn->gateway_order_id, 409, 'This payment is no longer waiting. Please go back to your booking.');
        $config = $this->client->configForTransaction($txn);
        $hosted = $config ? GatewayClient::hosted($config->gateway) : null;
        abort_unless($hosted, 409, 'Online payment is not set up for this option any more.');

        return response($hosted->startPage($config, $txn, route('payments.hosted.return', ['gateway' => $config->gateway])))
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store');
    }

    public function return(Request $request, string $gateway)
    {
        $hosted = GatewayClient::hosted($gateway);
        abort_unless($hosted, 404);

        $orderId = (string) $hosted->returnedOrderId($request);
        $txn = $orderId !== '' ? PaymentTransaction::withoutTenantScope()->where('gateway', $gateway)->where('gateway_order_id', $orderId)->first() : null;
        $config = $txn ? $this->client->configForTransaction($txn) : null;
        if (! $txn || ! $config || $config->gateway !== $gateway) {
            Log::warning("Hosted {$gateway} return for unknown order {$orderId}.");

            return $this->finish(null, false);
        }

        $result = $txn->status === PaymentTransaction::STATUS_SUCCESS
            ? ['paid' => true, 'payment_id' => $txn->gateway_payment_id, 'message' => 'Payment received.']
            : $hosted->readReturn($config, $txn, $request);

        if ($result['paid'] && $result['payment_id']) {
            $raw = $txn->raw_gateway_response ?? [];
            $raw['webhook'] = ['payment_id' => $result['payment_id'], 'gateway' => $gateway, 'event' => 'hosted_return', 'at' => now()->toIso8601String()];
            $txn->forceFill(['raw_gateway_response' => $raw, 'gateway_payment_id' => $txn->gateway_payment_id ?: $result['payment_id']])->save();
        }

        if (! $result['paid']) {
            // Failed or left on the gateway's page: on the booking's activity; the booking stays on hold.
            app(\App\Domains\Payments\Services\PaymentAttemptRecorder::class)->record($txn->fresh(), 'failed');
        }

        return $this->finish($txn, (bool) $result['paid']);
    }

    /** Back to the site the customer paid from (its payment-return page closes the window). */
    protected function finish(?PaymentTransaction $txn, bool $paid)
    {
        $back = (string) ($txn?->raw_gateway_response['hosted']['return_url'] ?? '');
        if ($back === '') {
            $back = rtrim((string) config('app.frontend_url'), '/').'/payment-return.html';
        }

        return redirect()->away($back.(str_contains($back, '?') ? '&' : '?').'status='.($paid ? 'success' : 'cancelled'));
    }
}
