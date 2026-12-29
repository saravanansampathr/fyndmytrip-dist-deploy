<?php

namespace App\Http\Controllers\Api;

use App\Domains\Coupons\Models\Coupon;
use App\Domains\PaymentOffers\Models\PaymentOffer;
use App\Domains\PaymentOffers\Models\PaymentOfferClaim;
use App\Domains\PaymentOffers\Services\PaymentOfferService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Admin → Payment offers (Dec 28 2026): the bank, wallet, UPI and code offers
 * listed on the payment page, plus the extra conditions on discount codes
 * (first booking only, cap, payment method lock, title and terms). Platform
 * staff manage them; offers that give money (code, cashback, gateway) need
 * a super admin to switch on.
 */
class PaymentOfferAdminController extends Controller
{
    public function index(Request $request)
    {
        $this->guard($request);
        $offers = PaymentOffer::query()->whereNull('tenant_id')->orderBy('priority')->orderByDesc('id')->get();
        $used = PaymentOfferClaim::query()->selectRaw('payment_offer_id, status, count(*) as n, sum(amount) as total')->groupBy('payment_offer_id', 'status')->get()->groupBy('payment_offer_id');

        return response()->json([
            'data' => $offers->map(fn (PaymentOffer $o) => $o->toArray() + [
                'value_text' => app(PaymentOfferService::class)->valueText($o),
                'uses' => ($used[$o->id] ?? collect())->mapWithKeys(fn ($r) => [$r->status => ['count' => (int) $r->n, 'total' => round((float) $r->total, 2)]]),
            ]),
            'coupons' => Coupon::query()->whereNull('tenant_id')->orderByDesc('id')->limit(200)
                ->get(['id', 'code', 'discount_type', 'value', 'status', 'valid_to', 'title', 'terms', 'first_booking_only', 'max_discount', 'payment_methods']),
            'options' => [
                'kinds' => [
                    'code' => 'Our discount code (the discount code with the same code does the money part)',
                    'gateway' => 'Razorpay / Cashfree offer (the gateway checks the card or wallet and takes it off)',
                    'cashback' => 'Cashback to the FyndMyTrip wallet after a verified payment',
                    'provider' => 'Run by the wallet or bank (shown for information)',
                ],
                'methods' => PaymentOfferService::METHOD_LABELS,
                'providers' => PaymentOfferService::PROVIDERS,
                'modules' => CardFeeRuleController::MODULES,
                'audiences' => ['b2c' => 'Direct customers', 'b2b' => 'Partners', 'all' => 'Everyone'],
                'networks' => ['Visa', 'MasterCard', 'RuPay', 'Amex', 'Diners'],
            ],
            'can_switch_on_money' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);

        return response()->json(['data' => PaymentOffer::query()->create($this->validated($request))], 201);
    }

    public function update(Request $request, PaymentOffer $paymentOffer)
    {
        $this->guard($request);
        $paymentOffer->update($this->validated($request, $paymentOffer));

        return response()->json(['data' => $paymentOffer->fresh()]);
    }

    public function destroy(Request $request, PaymentOffer $paymentOffer)
    {
        $this->guard($request);
        abort_if($paymentOffer->claims()->whereIn('status', ['credited', 'discounted'])->exists(), 409, 'This offer has been used: pause it instead, so its records stay.');
        $paymentOffer->delete();

        return response()->json(null, 204);
    }

    /** The extra conditions on a platform discount code. */
    public function couponExtras(Request $request, Coupon $coupon)
    {
        $this->guard($request);
        abort_unless($coupon->tenant_id === null, 403, 'Partner codes are managed by the partner.');
        $d = $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
            'terms' => ['nullable', 'string', 'max:3000'],
            'first_booking_only' => ['nullable', 'boolean'],
            'max_discount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'payment_methods' => ['nullable', 'array'],
            'payment_methods.*' => ['in:credit_card,debit_card,netbanking,wallet,upi'],
        ]);
        $d['payment_methods'] = ! empty($d['payment_methods']) ? array_values(array_unique($d['payment_methods'])) : null;
        $d['first_booking_only'] = (bool) ($d['first_booking_only'] ?? false);
        $coupon->update($d);

        return response()->json(['data' => $coupon->fresh()]);
    }

    protected function guard(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only the FyndMyTrip team manages payment offers.');
    }

    protected function validated(Request $request, ?PaymentOffer $current = null): array
    {
        foreach (['provider', 'code', 'razorpay_offer_id', 'cashfree_offer_code', 'valid_from', 'valid_to', 'max_reward', 'max_uses_total', 'max_uses_per_user'] as $k) {
            if ($request->has($k) && $request->input($k) === '') {
                $request->merge([$k => null]);
            }
        }
        $d = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'terms' => ['nullable', 'string', 'max:3000'],
            'code' => ['nullable', 'string', 'max:45', 'regex:/^[A-Za-z0-9_-]+$/', 'required_if:kind,code'],
            'kind' => ['required', 'in:'.implode(',', PaymentOffer::KINDS)],
            'payment_method' => ['required', 'in:'.implode(',', PaymentOffer::METHODS)],
            'provider' => ['nullable', 'string', 'max:60'],
            'card_networks' => ['nullable', 'array'],
            'card_networks.*' => ['string', 'max:20'],
            'bin_prefixes' => ['nullable', 'array'],
            'bin_prefixes.*' => ['digits_between:4,8'],
            'value_type' => ['required', 'in:flat,percentage'],
            'value' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'max_reward' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'min_amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'modules' => ['nullable', 'array'],
            'modules.*' => ['in:'.implode(',', CardFeeRuleController::MODULES)],
            'audience' => ['required', 'in:all,b2c,b2b'],
            'first_booking_only' => ['nullable', 'boolean'],
            'razorpay_offer_id' => ['nullable', 'string', 'max:60', 'regex:/^offer_[A-Za-z0-9]+$/'],
            'cashfree_offer_code' => ['nullable', 'string', 'max:60'],
            'max_uses_total' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_user' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:999'],
            'status' => ['required', 'in:'.implode(',', PaymentOffer::STATUSES)],
        ]);
        if ($d['kind'] === 'gateway' && empty($d['razorpay_offer_id']) && empty($d['cashfree_offer_code'])) {
            abort(422, 'A gateway offer needs the Razorpay offer id or the Cashfree offer code you created on that gateway.');
        }
        if ($d['kind'] === 'code' && ! Coupon::query()->whereNull('tenant_id')->where('code', $d['code'])->exists()) {
            abort(422, 'Create the discount code '.$d['code'].' first (Coupons), then list it here.');
        }
        $givesMoney = $d['kind'] !== 'provider';
        if ($givesMoney && $d['status'] === 'active' && ($current?->status !== 'active') && ! $request->user()->isSuperAdmin()) {
            abort(403, 'Only a super admin switches on an offer that gives money. Save it as a draft.');
        }
        $d['code'] = isset($d['code']) ? strtoupper($d['code']) : null;
        $d['first_booking_only'] = (bool) ($d['first_booking_only'] ?? false);
        $d['min_amount'] ??= 0;
        $d['priority'] ??= 10;
        $d['card_networks'] = ! empty($d['card_networks']) ? array_values($d['card_networks']) : null;
        $d['bin_prefixes'] = ! empty($d['bin_prefixes']) ? array_values($d['bin_prefixes']) : null;
        $d['modules'] = ! empty($d['modules']) ? array_values($d['modules']) : null;

        return $d;
    }
}
