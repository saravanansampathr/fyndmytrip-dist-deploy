<?php

namespace App\Domains\Payments\Services;

use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Payments\Models\PaymentTransaction;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Failed and abandoned payment attempts (Dec 29 2026).
 *
 * A gateway payment page can be tried several times for one order (a card
 * declined, then UPI, then closed). The money record only changes on
 * success, so each attempt is read back from the gateway and written on the
 * transaction (raw_gateway_response.attempts) and once on the booking's
 * activity: "Payment attempt failed (UPI): reason" or "closed the payment
 * page without paying". The booking stays on hold, so the customer can pay
 * again until the hold ends; nothing else moves.
 *
 * Called when the payment window closes without success (POST
 * /payments/checkout/{transaction}/closed), on Razorpay's payment.failed
 * webhook and on a hosted gateway's return page.
 */
class PaymentAttemptRecorder
{
    public function __construct(protected GatewayClient $client) {}

    /**
     * @param  string|null  $closed  how the customer left: dismissed (closed the window), failed (the gateway said so), returned
     * @return array{paid: bool, attempts: array<int, array<string, mixed>>, message: string}
     */
    public function record(PaymentTransaction $txn, ?string $closed = null): array
    {
        if ($txn->status === PaymentTransaction::STATUS_SUCCESS) {
            return ['paid' => true, 'attempts' => array_values($txn->raw_gateway_response['attempts'] ?? []), 'message' => 'Payment received.'];
        }
        $config = $txn->gateway ? $this->client->configForTransaction($txn) : null;
        $seen = $txn->raw_gateway_response['attempts'] ?? [];
        $fresh = $config && $txn->gateway_order_id ? $this->fetch($config, $txn) : [];

        $raw = $txn->raw_gateway_response ?? [];
        $logged = 0;
        foreach ($fresh as $id => $a) {
            $wasFailed = ($seen[$id]['status'] ?? null) === 'failed';
            $seen[$id] = $a;
            if ($a['status'] === 'failed' && ! $wasFailed) {
                $logged++;
                BookingEvent::log((int) $txn->booking_id, BookingEvent::TYPE_PAYMENT_FAILED,
                    'Payment attempt failed ('.$this->methodName($a['method']).'): '.($a['reason'] ?: 'declined').'. The booking is still on hold, so the customer can pay again.',
                    null, ['payment_transaction_id' => $txn->id, 'gateway' => $txn->gateway, 'attempt' => $id]);
            }
        }
        $raw['attempts'] = $seen;

        // Closed with no new failure and nothing paid: say so once a minute at most.
        $last = (string) ($raw['closed_at'] ?? '');
        if ($closed && $logged === 0 && ! collect($fresh)->contains(fn ($a) => in_array($a['status'], ['success', 'pending'], true))
            && ($last === '' || now()->diffInSeconds(\Illuminate\Support\Carbon::parse($last), true) > 60)) {
            BookingEvent::log((int) $txn->booking_id, BookingEvent::TYPE_MANUAL_NOTE,
                $closed === 'failed' ? 'The payment did not go through on the payment page. The booking is still on hold.' : 'The customer closed the payment page without paying. The booking is still on hold.',
                null, ['payment_transaction_id' => $txn->id, 'gateway' => $txn->gateway, 'closed' => $closed]);
            $raw['closed_at'] = now()->toIso8601String();
        }
        $txn->forceFill(['raw_gateway_response' => $raw])->save();

        $failed = collect($seen)->where('status', 'failed')->last();
        $pending = collect($seen)->contains(fn ($a) => $a['status'] === 'pending');

        return [
            'paid' => false,
            'attempts' => array_values($seen),
            'message' => $pending
                ? 'Your bank has not confirmed the payment yet. If money left your account, it is added to this booking or returned by the bank automatically. Your booking is still on hold.'
                : ($failed ? 'The payment did not go through'.($failed['reason'] ? ': '.$failed['reason'] : '').'. No money was taken. Your booking is still on hold, so you can try again.'
                    : 'Payment was not completed. Your booking is still on hold, so you can pay again.'),
        ];
    }

    /** @return array<string, array{id: string, method: ?string, status: string, reason: ?string, at: ?string}> */
    protected function fetch(\App\Domains\Payments\Models\PaymentGatewayConfig $config, PaymentTransaction $txn): array
    {
        $c = $config->credentials_encrypted ?? [];
        $out = [];
        try {
            if ($config->gateway === 'razorpay') {
                $res = Http::timeout(15)->withBasicAuth($c['key_id'] ?? '', $c['key_secret'] ?? '')->acceptJson()
                    ->get("https://api.razorpay.com/v1/orders/{$txn->gateway_order_id}/payments");
                foreach ((array) $res->json('items', []) as $p) {
                    $status = match ($p['status'] ?? '') { 'captured', 'authorized' => 'success', 'failed' => 'failed', default => 'pending' };
                    $out[(string) $p['id']] = ['id' => (string) $p['id'], 'method' => $p['method'] ?? null, 'status' => $status,
                        'reason' => $p['error_description'] ?? null, 'at' => isset($p['created_at']) ? date('c', (int) $p['created_at']) : null];
                }
            } elseif ($config->gateway === 'cashfree') {
                $live = in_array(strtolower(trim((string) ($c['mode'] ?? ''))), ['live', 'production', 'prod'], true);
                $res = Http::timeout(15)->acceptJson()->withHeaders(['x-client-id' => $c['app_id'] ?? '', 'x-client-secret' => $c['secret_key'] ?? '', 'x-api-version' => '2023-08-01'])
                    ->get(($live ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg')."/orders/{$txn->gateway_order_id}/payments");
                foreach ((array) $res->json() as $p) {
                    if (! is_array($p) || empty($p['cf_payment_id'])) {
                        continue;
                    }
                    $s = strtoupper((string) ($p['payment_status'] ?? ''));
                    $status = $s === 'SUCCESS' ? 'success' : (in_array($s, ['PENDING', 'NOT_ATTEMPTED'], true) ? 'pending' : 'failed');
                    $reason = $s === 'USER_DROPPED' ? 'left the payment page' : ($p['payment_message'] ?? ($p['error_details']['error_description'] ?? null));
                    $out[(string) $p['cf_payment_id']] = ['id' => (string) $p['cf_payment_id'], 'method' => $p['payment_group'] ?? null, 'status' => $status,
                        'reason' => $reason, 'at' => $p['payment_time'] ?? null];
                }
            }
        } catch (Throwable) {
            // The gateway could not be asked now; the next close or webhook tries again.
        }

        return $out;
    }

    protected function methodName(?string $m): string
    {
        return match (strtolower((string) $m)) {
            'card', 'credit_card', 'debit_card' => 'card',
            'upi' => 'UPI',
            'netbanking', 'net_banking' => 'net banking',
            'wallet' => 'wallet',
            'emi', 'cardless_emi' => 'EMI',
            'paylater', 'pay_later' => 'pay later',
            '' => 'payment page',
            default => strtolower((string) $m),
        };
    }
}
