<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentChargeRule;
use App\Domains\Payments\Services\PaymentChargeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Admin → Payment charges (Dec 28 2026): the "customer pays" switches for
 * direct customers and partners, and what each gateway keeps per method.
 * Platform staff can look; only a super admin changes them, because they
 * change what customers pay.
 */
class PaymentChargeAdminController extends Controller
{
    public function index(Request $request)
    {
        $this->guardView($request);

        return response()->json([
            'settings' => app(PaymentChargeService::class)->settings(),
            'data' => PaymentChargeRule::query()->orderBy('audience')->orderBy('payment_method')->orderByRaw('gateway IS NULL DESC')->orderBy('gateway')->get(),
            'options' => [
                'methods' => ['credit_card' => 'Credit card', 'debit_card' => 'Debit card (not RuPay)', 'netbanking' => 'Net banking', 'wallet' => 'Wallets (Paytm, PhonePe, Amazon Pay and others)'],
                'gateways' => ['' => 'Razorpay and Cashfree', 'razorpay' => 'Razorpay', 'cashfree' => 'Cashfree'],
                'audiences' => ['b2c' => 'Direct customers (B2C)', 'b2b' => 'Partners (B2B)'],
                'modules' => CardFeeRuleController::MODULES,
                'never' => ['UPI', 'RuPay debit cards'],
            ],
            'can_edit' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function settings(Request $request)
    {
        $this->guardEdit($request);
        $d = $request->validate([
            'b2c_customer_pays' => ['sometimes', 'boolean'],
            'b2b_customer_pays' => ['sometimes', 'boolean'],
            'label' => ['sometimes', 'string', 'min:3', 'max:40'],
        ]);

        return response()->json(['settings' => app(PaymentChargeService::class)->save($d, $request->user()->id)]);
    }

    public function store(Request $request)
    {
        $this->guardEdit($request);

        return response()->json(['data' => PaymentChargeRule::query()->create($this->validated($request))], 201);
    }

    public function update(Request $request, PaymentChargeRule $paymentChargeRule)
    {
        $this->guardEdit($request);
        $paymentChargeRule->update($this->validated($request));

        return response()->json(['data' => $paymentChargeRule->fresh()]);
    }

    public function destroy(Request $request, PaymentChargeRule $paymentChargeRule)
    {
        $this->guardEdit($request);
        $paymentChargeRule->delete();

        return response()->json(null, 204);
    }

    /** Try it: the charge on an amount, as if "customer pays" were on. */
    public function preview(Request $request)
    {
        $this->guardView($request);
        $d = $request->validate([
            'percent' => ['required', 'numeric', 'min:0', 'max:25'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'amount' => ['required', 'numeric', 'min:1', 'max:100000000'],
        ]);
        $amount = number_format((float) $d['amount'], 2, '.', '');
        $fee = app(PaymentChargeService::class)->gross($amount, (float) $d['percent'], (float) ($d['fixed_amount'] ?? 0));
        $gst = app(PaymentChargeService::class)->settings()['gst_rate'];
        $total = (float) $amount + (float) (string) $fee;
        $kept = round($total * (float) $d['percent'] / 100 + (float) ($d['fixed_amount'] ?? 0), 2);

        return response()->json(['data' => [
            'charge' => (string) $fee,
            'customer_pays' => number_format($total, 2, '.', ''),
            'gateway_keeps' => number_format($kept, 2, '.', ''),
            'gst_on_it' => number_format(round($kept * $gst / 100, 2), 2, '.', ''),
            'you_receive' => number_format(round($total - $kept - $kept * $gst / 100, 2), 2, '.', ''),
        ]]);
    }

    protected function guardView(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only the FyndMyTrip team sees payment charges.');
    }

    protected function guardEdit(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only a super admin changes payment charges, because they change what customers pay.');
    }

    protected function validated(Request $request): array
    {
        $request->merge(['gateway' => $request->input('gateway') ?: null, 'module' => $request->input('module') ?: null]);
        $d = $request->validate([
            'gateway' => ['nullable', 'in:'.implode(',', PaymentChargeRule::GATEWAYS)],
            'payment_method' => ['required', 'in:'.implode(',', PaymentChargeRule::METHODS)],
            'module' => ['nullable', 'in:'.implode(',', CardFeeRuleController::MODULES)],
            'audience' => ['required', 'in:'.implode(',', PaymentChargeRule::AUDIENCES)],
            'percent' => ['required', 'numeric', 'min:0', 'max:10'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'min_fee' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'max_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:190'],
        ]);
        $d['fixed_amount'] ??= 0;
        $d['min_fee'] ??= 0;
        $d['is_active'] ??= true;

        return $d;
    }
}
