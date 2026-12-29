<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\PaymentOffers\Services\PaymentOfferService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\PaymentChargeService;
use Illuminate\Http\Request;

/**
 * The payment page's extras (Dec 28 2026), read by fmt-pay-offers.js and the app:
 *   GET /payments/charges?booking_id=  the payment charge on each method
 *   GET /payments/offers?booking_id=   bank, wallet, UPI and code offers for the booking
 * Nothing is saved.
 */
class PaymentOffersController extends PaymentCheckoutController
{
    public function charges(Request $request)
    {
        $data = $request->validate(['booking_id' => ['required', 'integer']]);
        $booking = $this->bookingFor($request->user(), (int) $data['booking_id']);
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)->latest('id')->first();
        $held = $booking->status === Booking::STATUS_HELD ? $txn : null;
        $charges = app(PaymentChargeService::class);

        $rows = collect($this->payments->availableMethods($booking->tenant))->map(function (array $m) use ($booking, $held) {
            $q = $this->payments->quote($booking, $m['method'], null, $held);
            $fee = (float) $q['card_fee'];

            // live, test (gateway test keys) or simulated (no keys on a test server: it succeeds at once).
            $cfg = $q['gateway'] ? app(\App\Domains\Payments\Services\GatewayClient::class)->configFor($q['gateway'], $booking->tenant) : null;
            $mode = $cfg ? (app(\App\Domains\Payments\Services\GatewayClient::class)->isLive($cfg) ? 'live' : 'test') : (config('security.allow_simulated_payments') ? 'simulated' : 'off');

            return [
                'method' => $m['method'],
                'gateway' => $q['gateway'],
                'mode' => $mode,
                'charge' => $fee > 0 && ($q['card_fee_kind'] ?? null) === 'pay_charge' ? $q['card_fee'] : '0.00',
                'card_fee' => $q['card_fee'],
                'kind' => $q['card_fee_kind'] ?? null,
                'label' => $q['card_fee_label'],
                'card_amount' => $q['card_amount'],
                'booking_total' => $q['booking_total'],
                'note' => $q['free_reason'] ?? ($m['method'] === 'debit_card' && $fee > 0 ? PaymentChargeService::FREE['rupay_debit'].': it is refunded at once if you pay with one.' : null),
            ];
        })->values();

        return response()->json(['data' => [
            'customer_pays' => $charges->customerPays($booking),
            'test_server' => ! config('security.is_live_api'),
            'label' => $charges->settings()['label'],
            'methods' => $rows,
        ]]);
    }

    public function offers(Request $request)
    {
        $data = $request->validate(['booking_id' => ['required', 'integer']]);
        $booking = $this->bookingFor($request->user(), (int) $data['booking_id']);

        return response()->json(['data' => app(PaymentOfferService::class)->cardsFor($booking, $booking->createdBy)]);
    }
}
