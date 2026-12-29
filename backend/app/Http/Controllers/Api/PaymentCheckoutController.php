<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Real card/UPI payments. Before a booking's "pay" call, the website asks
 * here to open the gateway's payment page (Razorpay popup or Stripe
 * checkout). After the customer pays, the normal pay call goes through and
 * the payment is checked with the gateway before anything is confirmed.
 * Webhooks record payments even if the customer closes the browser, so
 * staff can see "paid but not booked" cases.
 */
class PaymentCheckoutController extends Controller
{
    public function __construct(protected PaymentGatewayService $payments, protected GatewayClient $client)
    {
    }

    public function create(Request $request)
    {
        $data = $request->validate([
            'booking_id' => ['required', 'integer'],
            'method' => ['required', 'string', 'in:'.implode(',', PaymentMethodRoute::METHODS)],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);
        $user = $request->user();
        $booking = $this->bookingFor($user, (int) $data['booking_id']);

        abort_unless($booking->status === Booking::STATUS_HELD, 409, "Booking must be 'held' to pay; it is currently '{$booking->status}'.");

        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)->latest('id')->first();
        abort_if(! $txn, 409, 'No pending payment was found for this booking. Call confirm first.');

        $brand = TenantMailBranding::resolve($booking->tenant);
        $result = $this->payments->checkout($booking, $txn, $data['method'], $data['currency'] ?? null, [
            'reference' => $booking->booking_code ?? $booking->booking_reference,
            'brand_name' => $brand['brand_name'],
            'description' => ucfirst($booking->module).' booking '.($booking->booking_code ?? $booking->booking_reference),
            'email' => $booking->contact_email ?? $user->email,
            'name' => $this->payerName($booking, $user),
            'phone' => $booking->contact_phone ?? $user->phone,
            'return_url' => $this->returnUrl($request),
        ]);

        return response()->json(['data' => $result + ['transaction_id' => $txn->id]]);
    }

    /**
     * What the customer will pay with this method and currency, shown on
     * the payment step before opening the gateway: the international card
     * markup (when they pick "International card") and the amount in the
     * charge currency. Nothing is saved.
     */
    public function quote(Request $request)
    {
        $data = $request->validate([
            'booking_id' => ['required', 'integer'],
            'method' => ['required', 'string', 'in:'.implode(',', PaymentMethodRoute::METHODS)],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);
        $booking = $this->bookingFor($request->user(), (int) $data['booking_id']);
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)->latest('id')->first();

        return response()->json(['data' => $this->payments->quote($booking, $data['method'], $data['currency'] ?? null, $booking->status === Booking::STATUS_HELD ? $txn : null)]);
    }

    /** For the Stripe popup: has the customer finished paying? */
    public function status(Request $request, int $transaction)
    {
        $txn = PaymentTransaction::withoutTenantScope()->findOrFail($transaction);
        $this->bookingFor($request->user(), (int) $txn->booking_id);
        $config = $txn->gateway ? $this->client->configForTransaction($txn) : null;

        return response()->json(['data' => [
            'paid' => $txn->status === PaymentTransaction::STATUS_SUCCESS || ($config && $txn->gateway_order_id && $this->client->sessionPaid($config, $txn)),
        ]]);
    }

    /**
     * The payment window closed without success (dismissed, or the gateway
     * said it failed): each failed attempt goes on the booking's activity,
     * and the customer gets a plain message. The booking stays on hold.
     */
    public function closed(Request $request, int $transaction)
    {
        $data = $request->validate(['how' => ['nullable', 'in:dismissed,failed']]);
        $txn = PaymentTransaction::withoutTenantScope()->findOrFail($transaction);
        $this->bookingFor($request->user(), (int) $txn->booking_id);

        return response()->json(['data' => app(\App\Domains\Payments\Services\PaymentAttemptRecorder::class)->record($txn, $data['how'] ?? 'dismissed')]);
    }

    public function webhook(Request $request, string $gateway)
    {
        // Hosted gateways report back on their return page (HostedPaymentController), not here.
        abort_unless(in_array($gateway, GatewayClient::SUPPORTED, true) && ! GatewayClient::hosted($gateway), 404);
        $payload = $request->getContent();
        $event = json_decode($payload, true) ?: [];

        if ($gateway === 'razorpay') {
            $entity = $event['payload']['payment']['entity'] ?? [];
            $orderId = $entity['order_id'] ?? ($event['payload']['order']['entity']['id'] ?? null);
            $paymentId = $entity['id'] ?? null;
            $paid = in_array($event['event'] ?? '', ['payment.captured', 'order.paid'], true);
            $signature = $request->header('X-Razorpay-Signature');
        } else {
            $object = $event['data']['object'] ?? [];
            $orderId = $object['id'] ?? null;
            $paymentId = $object['payment_intent'] ?? null;
            $paid = ($event['type'] ?? '') === 'checkout.session.completed' && ($object['payment_status'] ?? '') === 'paid';
            $signature = $request->header('Stripe-Signature');
        }

        $txn = $orderId ? PaymentTransaction::withoutTenantScope()->where('gateway_order_id', $orderId)->first() : null;
        if (! $txn) {
            return response()->json(['received' => true]); // not ours, or a test ping
        }

        // Checked with the webhook secret of the account that opened this
        // order (ours or that partner's own), never another tenant's.
        $config = $txn->gateway === $gateway ? $this->client->configForTransaction($txn) : null;
        $secret = (string) ($config?->credentials_encrypted['webhook_secret'] ?? '');
        if (! $this->client->verifyWebhook($gateway, $payload, $signature, $secret)) {
            Log::warning("Rejected {$gateway} webhook for order {$orderId}: bad or missing signature.");
            \App\Support\Security\SecurityEvents::record('webhook_bad_sig', ['gateway' => $gateway, 'order_id' => $orderId], null, $txn->tenant_id);

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        if ($gateway === 'razorpay' && ($event['event'] ?? '') === 'payment.failed') {
            app(\App\Domains\Payments\Services\PaymentAttemptRecorder::class)->record($txn->fresh());
        }

        if ($paid && $paymentId) {
            $raw = $txn->raw_gateway_response ?? [];
            $raw['webhook'] = ['payment_id' => $paymentId, 'event' => $event['event'] ?? $event['type'] ?? null, 'at' => now()->toIso8601String()];
            $txn->update(['raw_gateway_response' => $raw, 'gateway_payment_id' => $txn->gateway_payment_id ?: $paymentId]);
        }

        return response()->json(['received' => true]);
    }

    protected function bookingFor(User $user, int $bookingId): Booking
    {
        $booking = Booking::query()->with('tenant')->findOrFail($bookingId);
        if ($user->role === User::ROLE_CUSTOMER) {
            abort_unless($booking->created_by_user_id === $user->id, 403, 'That booking is not under your account.');
        }

        return $booking;
    }

    /** The lead traveller's name for the gateway's form (PayU and CCAvenue ask for one). */
    protected function payerName(Booking $booking, User $user): string
    {
        $p = $booking->passengers()->orderBy('id')->first();
        $name = $p ? (trim(($p->first_name ?? '').' '.($p->last_name ?? '')) ?: trim((string) $p->name)) : '';

        return $name !== '' ? $name : (string) ($booking->guest_name ?? $user->name ?? '');
    }

    /** Where Stripe sends the popup back to: the site the customer is on, if it's one of ours. */
    protected function returnUrl(Request $request): string
    {
        $origin = rtrim((string) $request->headers->get('Origin'), '/');
        $host = parse_url($origin, PHP_URL_HOST);
        $allowed = $host && (
            in_array($origin, (array) config('cors.allowed_origins', []), true)
            || $host === parse_url((string) config('app.frontend_url'), PHP_URL_HOST)
            || Tenant::query()->where('custom_domain', $host)->exists()
        );

        return ($allowed ? $origin : rtrim((string) config('app.frontend_url'), '/')).'/payment-return.html';
    }
}
