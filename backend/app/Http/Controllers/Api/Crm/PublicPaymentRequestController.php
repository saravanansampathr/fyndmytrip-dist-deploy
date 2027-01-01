<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domains\Crm\Models\PaymentRequest;
use App\Domains\Crm\Services\PaymentRequestService;
use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Support\TenantMailBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The customer's payment page for a payment request (no sign-in; the 40-character
 * link is the key). Shows what is being paid, opens the gateway and confirms.
 * Nothing here shows our costs or margins, only the customer's own price lines.
 */
class PublicPaymentRequestController extends Controller
{
    public function __construct(protected PaymentRequestService $requests)
    {
    }

    public function show(string $token)
    {
        $pr = $this->find($token);
        if ($pr->isOpen()) {
            $this->requests->markViewed($pr);
        }

        return response()->json(['data' => $this->view($pr->fresh())]);
    }

    public function checkout(Request $request, string $token)
    {
        $pr = $this->find($token);
        $d = $request->validate(['method' => ['required', 'string', 'in:'.implode(',', PaymentMethodRoute::METHODS)]]);
        try {
            $result = $this->requests->checkout($pr, $d['method'], $this->returnUrl($request));
        } catch (PaymentNotVerifiedException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $result]);
    }

    /** After the gateway: checks the payment and confirms the booking. */
    public function complete(Request $request, string $token)
    {
        $pr = $this->find($token);
        $d = $request->validate(['method' => ['nullable', 'string', 'in:'.implode(',', PaymentMethodRoute::METHODS)]]);
        try {
            $pr = $this->requests->complete($pr, $d['method'] ?? null);
        } catch (PaymentNotVerifiedException $e) {
            return response()->json(['message' => $e->getMessage()], 402);
        }

        return response()->json(['data' => $this->view($pr), 'message' => 'Payment received. Thank you!']);
    }

    /** For a gateway page opened in a window: has the money arrived? Confirms it when it has. */
    public function status(string $token)
    {
        $pr = $this->find($token);
        if ($pr->status !== PaymentRequest::STATUS_PAID && $this->requests->paymentArrived($pr)) {
            try {
                $pr = $this->requests->complete($pr);
            } catch (PaymentNotVerifiedException $e) {
                Log::info("Payment request {$pr->code}: not confirmed yet ({$e->getMessage()})");
            }
        }

        return response()->json(['data' => ['paid' => $pr->status === PaymentRequest::STATUS_PAID, 'status' => $this->view($pr)['status']]]);
    }

    protected function view(PaymentRequest $pr): array
    {
        $brand = TenantMailBranding::resolve($pr->tenant);
        $status = $pr->status === PaymentRequest::STATUS_PAID ? 'paid' : ($pr->isOpen() ? 'open' : ($pr->status === PaymentRequest::STATUS_CANCELLED ? 'cancelled' : 'expired'));

        return [
            'code' => $pr->code, 'title' => $pr->title, 'description' => $pr->description, 'customer_name' => $pr->customer_name,
            'travel_date' => $pr->travel_date?->toDateString(), 'travellers' => $pr->travellers, 'currency' => $pr->currency,
            'lines' => $this->requests->lines($pr), 'total_amount' => $pr->total_amount, 'status' => $status,
            'expires_at' => $pr->expires_at?->toIso8601String(), 'paid_at' => $pr->paid_at?->toIso8601String(),
            'booking_code' => $status === 'paid' ? $pr->booking?->booking_code : null,
            'brand_name' => $brand['brand_name'] ?? 'FyndMyTrip', 'support_email' => $brand['support_email'] ?? null,
            'methods' => $status === 'open' && $pr->tenant ? array_column(app(PaymentGatewayService::class)->availableMethods($pr->tenant), 'method') : [],
        ];
    }

    protected function find(string $token): PaymentRequest
    {
        return PaymentRequest::query()->with('tenant', 'booking')->where('token', $token)->firstOrFail();
    }

    /** Where a gateway page opened in a window comes back to: the site the customer is on, if it is one of ours. */
    protected function returnUrl(Request $request): string
    {
        $origin = rtrim((string) $request->headers->get('Origin'), '/');
        $host = parse_url($origin, PHP_URL_HOST);
        $allowed = $host && (
            in_array($origin, (array) config('cors.allowed_origins', []), true)
            || $host === parse_url((string) config('app.frontend_url'), PHP_URL_HOST)
            || Tenant::query()->withCheckedDomain($host)->exists()
        );

        return ($allowed ? $origin : rtrim((string) config('app.frontend_url'), '/')).'/payment-return.html';
    }
}
