<?php

namespace App\Domains\Payments\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use Illuminate\Support\Str;

/**
 * International bookings must never be paid by a direct wallet debit —
 * they route through here instead (see FlightBookingController::confirm()/
 * payGateway()). No real Razorpay/PayU/Cashfree/CCAvenue/Stripe
 * integration exists yet (same "assume success" placeholder pattern
 * WalletController::topup() already uses for the demo wallet top-up), so
 * this simulates the initiate -> pick a method -> webhook-confirms
 * lifecycle a real gateway would drive, against the real
 * PaymentTransaction / PaymentGatewayConfig / PaymentMethodRoute models so
 * swapping in a live gateway later only means replacing settle()'s
 * "assume success" body with a real webhook handler.
 *
 * Which PSP actually processes a payment is decided in two steps: at
 * confirm() time we only know the amount, not yet how the customer will
 * pay, so initiate() opens the transaction with gateway/method still NULL;
 * once the customer picks a method on the gateway step (credit card, UPI,
 * ...), settle() resolves the configured gateway for that specific method
 * — see PaymentMethodRoute / resolveGatewayForMethod() — and pins it on
 * the transaction. This is what "which gateway handles Credit card / UPI /
 * Netbanking / Wallets / International cards" (configured per tenant in
 * PaymentMethodRouteController) actually drives.
 */
class PaymentGatewayService
{
    /**
     * Reuses an existing pending transaction for this booking rather than
     * creating a duplicate if the customer's checkout step calls
     * confirm() more than once (e.g. a re-submitted click) before paying.
     *
     * $amount is what the gateway itself will settle — the *remainder*
     * after any wallet amount the customer chose to apply (see
     * FlightBookingController::confirm()'s wallet_amount handling). When
     * $walletAmount is greater than zero the wallet leg isn't debited here:
     * it's recorded on the transaction and only actually debited once
     * settle() succeeds, inside the same DB transaction — see
     * FlightBookingController::payGateway() — so a customer who never
     * completes the gateway step never has their wallet touched for a
     * booking that didn't go through.
     */
    public function initiate(Booking $booking, string $amount, string $walletAmount = '0.00', ?Wallet $wallet = null): PaymentTransaction
    {
        $existing = PaymentTransaction::query()
            ->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)
            ->first();

        if ($existing && $existing->gateway_order_id && ! $this->sameSplit($existing, $amount, $walletAmount)) {
            // The gateway's payment page was already opened for a different
            // amount. Keep that payment as it was (so a late payment on it
            // still shows up for staff as "paid but not booked") and start
            // a new one, so the old, smaller order can never pay this one.
            $raw = $existing->raw_gateway_response ?? [];
            $raw['superseded'] = ['at' => now()->toIso8601String(), 'new_amount' => $amount, 'new_wallet_amount' => $walletAmount];
            $existing->update(['status' => PaymentTransaction::STATUS_FAILED, 'raw_gateway_response' => $raw]);
            $existing = null;
        }

        if ($existing) {
            $existing->update([
                'amount' => $amount,
                // confirm() took any international card markup off; it is
                // added again when the customer picks that method.
                'card_fee' => '0.00',
                'wallet_amount' => $walletAmount,
                'wallet_id' => $wallet?->id,
            ]);

            return $existing;
        }

        return PaymentTransaction::query()->create([
            'booking_id' => $booking->id,
            'wallet_id' => $wallet?->id,
            'wallet_amount' => $walletAmount,
            'tenant_id' => $booking->tenant_id,
            'gateway' => null,
            'gateway_txn_id' => 'DEMO-'.strtoupper(Str::random(12)),
            'amount' => $amount,
            'currency' => $booking->currency,
            'status' => PaymentTransaction::STATUS_INITIATED,
            'method' => null,
        ]);
    }

    /**
     * Marks the pending transaction successful once a payment method is
     * chosen — the "webhook fired" moment a real integration would drive
     * from the gateway's server-to-server callback. See
     * FlightBookingController::payGateway().
     */
    /**
     * Test-mode gateway keys (rzp_test_..., sk_test_...) accept fake cards.
     * On the live server they must never confirm a booking, or a test card
     * would issue real tickets from our prepaid supplier balance. Allowed
     * only where simulated payments are (demo, local).
     */
    public static function assertLiveKeysAllowed(GatewayClient $client, \App\Domains\Payments\Models\PaymentGatewayConfig $config, PaymentTransaction $transaction): void
    {
        // Demo and test servers never take real money (Dec 29 2026): live keys saved there before the check existed are not used.
        if ($client->isLive($config) && ! config('security.is_live_api')) {
            \App\Support\Security\SecurityEvents::record('live_keys_off_live', ['booking_id' => $transaction->booking_id, 'gateway' => $config->gateway, 'config_id' => $config->id], request()?->user()?->id, $transaction->tenant_id);

            throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('This test site has live payment keys. Payment is stopped so no real money is taken: put test keys in Payment gateways.');
        }
        if ($client->isLive($config) || config('security.allow_simulated_payments') || (! app()->isProduction() && ! config('security.is_live_api'))) {
            return;
        }
        \App\Support\Security\SecurityEvents::record('test_keys_blocked', ['booking_id' => $transaction->booking_id, 'gateway' => $config->gateway, 'config_id' => $config->id], request()?->user()?->id, $transaction->tenant_id);

        throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('Online payment is not available right now. Please try again later or contact support.');
    }

    public function settle(PaymentTransaction $transaction, Tenant $tenant, string $method, ?string $chargeCurrency = null): PaymentTransaction
    {
        // Never settle the same payment twice (double click, replayed request).
        $current = PaymentTransaction::withoutTenantScope()->whereKey($transaction->id)->value('status');
        if ($current !== null && $current !== PaymentTransaction::STATUS_INITIATED) {
            throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('This payment has already been processed.');
        }

        // The payment must still cover what the booking costs now. Add-ons,
        // a coupon or loyalty points changed after the payment was set up
        // (or a payment page opened for a smaller amount) would otherwise
        // confirm the booking for less than its price.
        $this->assertCoversBooking($transaction->fresh() ?? $transaction);

        $client = app(GatewayClient::class);
        $own = null;
        if ($transaction->gateway_order_id && $transaction->gateway) {
            // Opened on the gateway's page already: check with those same keys.
            $gateway = $transaction->gateway;
            $config = $client->configForTransaction($transaction);
        } else {
            // Partner in own mode whose wallet can't cover this booking: ours.
            $own = app(GatewaySettlementService::class)->useOwnGatewayFor($tenant, $this->baseAmount($transaction));
            $gateway = $this->resolveGatewayForMethod($tenant, $method, $own);
            $config = $client->configFor($gateway, $tenant, $own);
        }

        if ($config) {
            // A real gateway is connected for this method: only mark the
            // payment done once the gateway confirms the money arrived.
            // (The browser opens checkout first via /payments/checkout.)
            if (! $transaction->gateway_order_id) {
                throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('Please complete the payment on the payment page first.');
            }
            self::assertLiveKeysAllowed($client, $config, $transaction);
            $paymentId = $client->verify($config, $transaction, request()->all());
            $transaction->update([
                'status' => PaymentTransaction::STATUS_SUCCESS,
                'method' => $method,
                'gateway' => $gateway,
                'gateway_payment_id' => $paymentId,
                'is_live' => $client->isLive($config),
                'gateway_config_id' => $config->id,
                'collected_by' => $this->collectorOf($config),
            ]);
            app(GatewaySettlementService::class)->record($transaction->fresh(), $tenant);
            // Paid the way the charge and offers assumed? (UPI / RuPay debit charge refunded, offer cashback.)
            app(\App\Domains\PaymentOffers\Services\AfterPaymentService::class)->handle($transaction->fresh(), $config, $paymentId);

            return $transaction;
        }

        // No gateway keys entered yet (demo): simulated success. On a live
        // server this would confirm bookings without taking any money, so
        // it is refused unless PAYMENTS_ALLOW_SIMULATED=true (demo only).
        if (! config('security.allow_simulated_payments')) {
            \App\Support\Security\SecurityEvents::record('simulated_pay_block', ['booking_id' => $transaction->booking_id, 'method' => $method], request()?->user()?->id, $transaction->tenant_id);

            throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('Online payment is not set up for this method yet. Please choose another payment method or contact support.');
        }
        // Demo: pretend the partner's own gateway took it when the partner
        // chose its own and its wallet covers the booking (otherwise ours
        // took it), so settlement can be tried without real keys.
        $own ??= app(GatewaySettlementService::class)->useOwnGatewayFor($tenant, $this->baseAmount($transaction));
        $chargeCurrency ??= request()->input('currency');
        // International card markup (or none, for any other method).
        app(CardFeeService::class)->apply($transaction, $method, $chargeCurrency, $own, $gateway);
        $transaction->refresh();
        $charge = app(CurrencyService::class)->chargeFor((string) $transaction->amount, $chargeCurrency);
        $collectedBy = $own ? GatewaySettlementService::BY_PARTNER : GatewaySettlementService::BY_PLATFORM;

        $transaction->update([
            'status' => PaymentTransaction::STATUS_SUCCESS,
            'method' => $method,
            'gateway' => $gateway,
            'charge_currency' => $charge['currency'],
            'charge_amount' => $charge['amount'],
            'fx_rate' => $charge['rate'],
            'collected_by' => $collectedBy,
        ]);
        app(GatewaySettlementService::class)->record($transaction->fresh(), $tenant, simulated: true);
        app(\App\Domains\PaymentOffers\Services\AfterPaymentService::class)->handle($transaction->fresh(), null, null);

        return $transaction;
    }

    /**
     * Opens the gateway's payment page for a pending transaction. Returns
     * ['mode' => 'simulated'] when no real gateway is connected for the
     * chosen method, so the demo keeps working.
     */
    public function checkout(Booking $booking, PaymentTransaction $transaction, string $method, ?string $currency, array $context): array
    {
        $tenant = $booking->tenant;
        // A partner's own gateway is used only while its wallet can pay us
        // the booking price; otherwise this payment goes through ours.
        $own = app(GatewaySettlementService::class)->useOwnGatewayFor($tenant, $this->baseAmount($transaction));
        $gateway = $this->resolveGatewayForMethod($tenant, $method, $own);
        $client = app(GatewayClient::class);
        $config = $client->configFor($gateway, $tenant, $own);
        // International card markup, only when our gateway takes the money
        // (a partner's own gateway keeps the partner's own pricing).
        $ownCollects = $config ? $this->collectorOf($config) === GatewaySettlementService::BY_PARTNER : $own;
        // A code that only works with one payment method (bank, wallet or UPI offer).
        app(\App\Domains\PaymentOffers\Services\PaymentOfferService::class)->assertMethodAllowed($booking, $method);
        $cardFee = app(CardFeeService::class)->apply($transaction, $method, $currency, $ownCollects, $gateway);
        $transaction->refresh();
        if (! $config) {
            if (! config('security.allow_simulated_payments')) {
                \App\Support\Security\SecurityEvents::record('simulated_pay_block', ['booking_id' => $booking->id, 'method' => $method], request()?->user()?->id, $booking->tenant_id);

                throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('Online payment is not set up for this method yet. Please choose another payment method or contact support.');
            }

            return ['mode' => 'simulated', 'gateway' => $gateway] + $this->priceInfo($transaction, $currency, $cardFee);
        }

        self::assertLiveKeysAllowed($client, $config, $transaction);
        // PayU, Cashfree and CCAvenue take rupees only, whatever currency prices are shown in.
        $charge = app(CurrencyService::class)->chargeFor((string) $transaction->amount, GatewayClient::hosted($gateway) ? null : $currency);
        // Razorpay India accounts take INR unless international payments
        // are enabled; Stripe takes the customer's currency.
        $transaction->update([
            'gateway' => $gateway,
            'method' => $method,
            'charge_currency' => $charge['currency'],
            'charge_amount' => $charge['amount'],
            'fx_rate' => $charge['rate'],
            'is_live' => $client->isLive($config),
            'gateway_config_id' => $config->id,
            'collected_by' => $this->collectorOf($config),
        ]);

        $result = $client->openCheckout($config, $transaction->fresh(), $context);
        $transaction->update(['gateway_order_id' => $result['order_id']]);

        // Keep the gateway's page to the method the charge was worked out for (see fmt-pay-offers.js).
        return $result + ['gateway' => $gateway, 'live' => $client->isLive($config), 'lock_method' => \App\Domains\PaymentOffers\Services\AfterPaymentService::lockFor($transaction->fresh(), $method)]
            + $this->priceInfo($transaction->fresh(), $currency, $cardFee);
    }

    /**
     * What the customer will be charged for a pending payment by $method,
     * before opening the gateway: the card amount, the international card
     * markup and the amount in the charge currency. Nothing is saved.
     *
     * @return array<string, mixed>
     */
    public function quote(Booking $booking, string $method, ?string $currency, ?PaymentTransaction $transaction = null): array
    {
        $tenant = $booking->tenant;
        $base = $transaction ? $this->baseAmount($transaction) : CardFeeService::totalWithoutFee($booking);
        $settlement = app(GatewaySettlementService::class);
        $own = $tenant ? $settlement->useOwnGatewayFor($tenant, $base) : false;
        $gateway = $tenant ? $this->resolveGatewayForMethod($tenant, $method, $own) : null;
        $config = $tenant && $gateway ? app(GatewayClient::class)->configFor($gateway, $tenant, $own) : null;
        $ownCollects = $config ? $this->collectorOf($config) === GatewaySettlementService::BY_PARTNER : $own;
        $currencies = app(CurrencyService::class);
        $chargeCurrency = $currencies->chargeFor($base, $currency)['currency'];
        $fee = app(CardFeeService::class)->quote($booking, $method, $chargeCurrency, $base, $ownCollects, $gateway);
        $card = \Brick\Math\BigDecimal::of($base)->plus($fee['fee']);
        $charge = $currencies->chargeFor((string) $card, $currency);
        $walletPart = $transaction ? (string) $transaction->wallet_amount : '0.00';
        $bookingTotal = \Brick\Math\BigDecimal::of(CardFeeService::totalWithoutFee($booking))->plus($fee['fee']);

        return [
            'method' => $method,
            'gateway' => $gateway,
            'test_mode' => $config ? ! app(GatewayClient::class)->isLive($config) : true,
            'base_currency' => $currencies->base(),
            'card_amount' => (string) $card->toScale(2),
            'card_fee' => $fee['fee'],
            'card_fee_percent' => $fee['percent'],
            'card_fee_label' => (float) $fee['fee'] > 0 ? ($fee['label'] ?? 'International card fee') : null,
            'card_fee_kind' => $fee['kind'] ?? null,
            'free_reason' => $fee['free_reason'] ?? null,
            'wallet_amount' => $walletPart,
            'booking_total' => (string) $bookingTotal->toScale(2),
            'charge_currency' => $charge['currency'],
            'charge_amount' => $charge['amount'],
            'fx_rate' => $charge['rate'],
        ];
    }

    /** @return array<string, mixed> */
    protected function priceInfo(PaymentTransaction $transaction, ?string $currency, string $cardFee): array
    {
        $charge = app(CurrencyService::class)->chargeFor((string) $transaction->amount, $currency);

        return [
            'card_fee' => $cardFee,
            'card_amount' => (string) $transaction->amount,
            'charge_currency' => $charge['currency'],
            'charge_amount' => $charge['amount'],
        ];
    }

    /** Same amounts as the pending payment (card part without markup, wallet part)? */
    protected function sameSplit(PaymentTransaction $txn, string $amount, string $walletAmount): bool
    {
        return \Brick\Math\BigDecimal::of($this->baseAmount($txn))->isEqualTo(\Brick\Math\BigDecimal::of($amount)->toScale(2, \Brick\Math\RoundingMode::HALF_UP))
            && \Brick\Math\BigDecimal::of((string) ($txn->wallet_amount ?? '0'))->isEqualTo(\Brick\Math\BigDecimal::of($walletAmount)->toScale(2, \Brick\Math\RoundingMode::HALF_UP));
    }

    /**
     * Refuses to settle a payment whose card + wallet parts no longer add
     * up to the booking's price (international card markup aside).
     *
     * @throws \App\Domains\Payments\Exceptions\PaymentNotVerifiedException
     */
    public function assertCoversBooking(PaymentTransaction $transaction): void
    {
        $booking = Booking::withoutTenantScope()->find($transaction->booking_id);
        if (! $booking) {
            return; // wallet top-up and other payments without a booking
        }
        $due = \Brick\Math\BigDecimal::of(CardFeeService::totalWithoutFee($booking))->minus((string) ($transaction->wallet_amount ?? '0'));
        $paying = \Brick\Math\BigDecimal::of($this->baseAmount($transaction));
        if ($paying->minus($due)->abs()->isGreaterThan('0.01')) {
            \App\Support\Security\SecurityEvents::record('pay_amount_mismatch', ['booking_id' => $booking->id, 'due' => (string) $due, 'paying' => (string) $paying], request()?->user()?->id, $booking->tenant_id);

            throw new \App\Domains\Payments\Exceptions\PaymentNotVerifiedException('The booking price changed after the payment was set up. Please go back to the booking and pay again; if your card was charged for the old amount it will be refunded.');
        }
    }

    /** The pending payment's amount without any international card markup on it. */
    protected function baseAmount(PaymentTransaction $transaction): string
    {
        return (string) \Brick\Math\BigDecimal::of((string) $transaction->amount)->minus((string) ($transaction->card_fee ?? '0'))->toScale(2);
    }

    /**
     * Sends a refund back to the card/UPI the customer paid with, when the
     * booking was paid through a connected gateway. Returns the gateway's
     * refund id, or null when there's nothing to refund automatically.
     */
    public function refundToSource(Booking $booking, float $amount): ?string
    {
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_SUCCESS)->whereNotNull('gateway_payment_id')->latest('id')->first();
        if (! $txn || ! $txn->gateway) {
            return null;
        }
        $client = app(GatewayClient::class);
        $config = $client->configForTransaction($txn);
        if (! $config) {
            return null;
        }
        // Only the card/UPI part; any wallet part is refunded separately.
        $amount = min($amount, (float) $txn->amount);

        $refundId = $client->refund($config, $txn, $amount);
        // The partner's own gateway paid the customer back: give the
        // partner back what it paid us for that part of the booking.
        app(GatewaySettlementService::class)->onGatewayRefund($txn, $amount, $refundId);

        return $refundId;
    }

    /**
     * One {method: label, gateway} row per known payment method, for the
     * frontend's method picker to show which gateway each option will
     * actually route to (falls back to the platform default gateway for
     * any method nobody has configured a route for yet, so the demo works
     * before anyone has touched the CRM).
     *
     * @return array<int, array{method: string, gateway: string}>
     */
    public function availableMethods(Tenant $tenant): array
    {
        return array_map(
            fn (string $method) => ['method' => $method, 'gateway' => $this->resolveGatewayForMethod($tenant, $method)],
            PaymentMethodRoute::METHODS,
        );
    }

    /** @param  bool|null  $own  see GatewayClient::configFor() */
    public function resolveGatewayForMethod(Tenant $tenant, string $method, ?bool $own = null): string
    {
        $settings = app(PartnerGatewaySettings::class);
        if ($settings->isPartner($tenant)) {
            if ($own ?? $settings->usesOwn($tenant, 'payment')) {
                // Own mode: only gateways the partner has tested keys for.
                $ownGateways = $settings->ownPaymentConfigs($tenant)->pluck('gateway')->unique()->values()->all();
                $routed = PaymentMethodRoute::query()->where('tenant_id', $tenant->id)->where('payment_method', $method)
                    ->where('is_active', true)->whereIn('gateway', $ownGateways ?: ['-'])->orderBy('priority')->value('gateway');

                return $routed ?? ($ownGateways[0] ?? config('services.payment_default.gateway', 'razorpay'));
            }

            // Platform mode: our routing and our gateways only.
            $routed = PaymentMethodRoute::query()->whereNull('tenant_id')->where('payment_method', $method)
                ->where('is_active', true)->orderBy('priority')->value('gateway');
            if ($routed) {
                return $routed;
            }
            $default = \App\Domains\Payments\Models\PaymentGatewayConfig::query()->whereNull('tenant_id')->where('is_active', true)->orderBy('priority')->value('gateway');

            return $default ?? config('services.payment_default.gateway', 'razorpay');
        }

        $route = PaymentMethodRoute::query()
            ->where('payment_method', $method)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('tenant_id', $tenant->id)->orWhereNull('tenant_id'))
            ->orderByDesc('tenant_id') // tenant's own routing choice wins over the platform-wide default
            ->orderBy('priority')
            ->first();

        return $route->gateway ?? $this->resolveDefaultGateway($tenant);
    }

    protected function resolveDefaultGateway(Tenant $tenant): string
    {
        $config = \App\Domains\Payments\Models\PaymentGatewayConfig::query()
            ->where(fn ($q) => $q->where('tenant_id', $tenant->id)->orWhereNull('tenant_id'))
            ->where('is_active', true)
            ->orderByDesc('tenant_id')
            ->orderBy('priority')
            ->first();

        return $config->gateway ?? config('services.payment_default.gateway', 'razorpay');
    }

    /** Whose account a set of keys belongs to: ours (platform default / master) or the partner's. */
    protected function collectorOf(\App\Domains\Payments\Models\PaymentGatewayConfig $config): string
    {
        if ($config->tenant_id === null) {
            return GatewaySettlementService::BY_PLATFORM;
        }
        $owner = Tenant::query()->find($config->tenant_id);

        return app(PartnerGatewaySettings::class)->isPartner($owner) ? GatewaySettlementService::BY_PARTNER : GatewaySettlementService::BY_PLATFORM;
    }
}
