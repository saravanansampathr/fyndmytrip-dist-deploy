<?php

namespace App\Domains\Payments\Services\Hosted;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentTransaction;
use Illuminate\Http\Request;

/**
 * A gateway whose own payment page the customer is sent to (PayU, Cashfree,
 * CCAvenue). The flow, the same for all three:
 *
 *  1. open()   prepares the order (and its id) when the customer picks Pay.
 *  2. The app or website opens our start page (HostedPaymentController::start),
 *     which hands the customer to the gateway's page (startPage()).
 *  3. The gateway sends the customer back to our return address with the result;
 *     readReturn() checks it really came from the gateway (hash, encryption or
 *     the gateway's own API) and the payment is recorded on the transaction.
 *  4. The app or website asks /payments/checkout/{id}/status until it is paid, then
 *     the normal pay call confirms the booking after verify() checks once more.
 *
 * All three take Indian rupees only. Test or live comes from the "Mode" field
 * saved with the keys (test unless it says live).
 */
interface HostedGateway
{
    /** @return list<string> the credential keys that must be filled in */
    public function requiredKeys(): array;

    /** @return array{order_id: string, hosted?: array<string, mixed>} prepared order; 'hosted' is kept on the transaction */
    public function open(PaymentGatewayConfig $config, PaymentTransaction $txn, array $context): array;

    /** The HTML page that hands the customer to the gateway. */
    public function startPage(PaymentGatewayConfig $config, PaymentTransaction $txn, string $returnUrl): string;

    /** The gateway's order id in what the gateway sent back, before anything is trusted. */
    public function returnedOrderId(Request $request): ?string;

    /**
     * Checks what the gateway sent back for this transaction.
     *
     * @return array{paid: bool, payment_id: ?string, message: string}
     */
    public function readReturn(PaymentGatewayConfig $config, PaymentTransaction $txn, Request $request): array;

    /** Whether the gateway confirms the order is paid in full (status poll and final check). */
    public function paid(PaymentGatewayConfig $config, PaymentTransaction $txn): ?string;

    /** Refunds an amount in rupees; returns the gateway's refund reference. */
    public function refund(PaymentGatewayConfig $config, PaymentTransaction $txn, float $rupees): string;

    /** @return array{ok: bool, message: string, live: ?bool} a harmless call that proves the keys work */
    public function test(array $credentials): array;
}
