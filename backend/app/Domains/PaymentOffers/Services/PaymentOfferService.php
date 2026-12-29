<?php

namespace App\Domains\PaymentOffers\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Coupons\Models\CouponRedemption;
use App\Domains\PaymentOffers\Models\PaymentOffer;
use App\Domains\PaymentOffers\Models\PaymentOfferClaim;
use App\Domains\Payments\Exceptions\PaymentNotVerifiedException;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Offers on the payment page (Saravanan, 2026-12-28): "how other competitors
 * show wallet offers in the final booking page". EaseMyTrip, Cleartrip and
 * Yatra list each bank, wallet and UPI offer as a card with the provider's
 * logo, a code, what it gives and its terms; the code is applied in the
 * price summary as a "Discount" line. Here an admin keeps those cards in
 * Admin → Payment offers, and this service decides which ones a booking can
 * see and what each gives:
 *
 *   code      our own discount: the coupon with the same code does the money
 *             part (first booking only, cap, payment method lock: see the
 *             coupon's extra conditions)
 *   gateway   Razorpay Offers / Cashfree Offers check the card, bank or wallet
 *             on their page and take the discount off there; we accept the
 *             lower amount only for those offers (AfterPaymentService)
 *   cashback  cashback to the FyndMyTrip wallet once the booking is paid,
 *             only if the gateway shows it was paid the way the offer needs
 *   provider  run by Paytm, PhonePe, Amazon Pay or a bank in their own app:
 *             shown for information, nothing moves on our side
 */
class PaymentOfferService
{
    public const PROVIDERS = [
        'paytm' => 'Paytm', 'phonepe' => 'PhonePe', 'amazonpay' => 'Amazon Pay', 'mobikwik' => 'MobiKwik',
        'freecharge' => 'Freecharge', 'airtelmoney' => 'Airtel Payments Bank', 'jiomoney' => 'JioMoney', 'gpay' => 'Google Pay', 'cred' => 'CRED',
    ];

    public const METHOD_LABELS = [
        'any' => 'Any payment method', 'card' => 'Credit or debit card', 'credit_card' => 'Credit card', 'debit_card' => 'Debit card',
        'netbanking' => 'Net banking', 'wallet' => 'Wallet', 'upi' => 'UPI', 'emi' => 'Card EMI', 'paylater' => 'Pay later',
    ];

    /** Our payment page method for an offer's method (wallet offers are paid with "wallet", and so on). */
    public const PAGE_METHOD = [
        'credit_card' => ['credit_card'], 'debit_card' => ['debit_card'], 'card' => ['credit_card', 'debit_card'],
        'netbanking' => ['netbanking'], 'wallet' => ['wallet'], 'upi' => ['upi'], 'emi' => ['credit_card'], 'paylater' => ['wallet'],
    ];

    /** @return Collection<int, PaymentOffer> */
    public function liveFor(Booking $booking, ?User $user = null): Collection
    {
        try {
            $offers = PaymentOffer::query()->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $booking->tenant_id))
                ->orderBy('priority')->orderBy('id')->get();
        } catch (\Throwable) {
            return collect(); // table not migrated yet
        }
        $b2b = $booking->channel !== null && $booking->channel !== Booking::CHANNEL_DIRECT;
        $amount = (float) $booking->total_amount;
        $first = null;

        return $offers->filter(function (PaymentOffer $o) use ($booking, $user, $b2b, $amount, &$first) {
            if (! $o->isLive() || ! in_array($o->audience, ['all', $b2b ? 'b2b' : 'b2c'], true)) {
                return false;
            }
            if ($o->modules && ! in_array($booking->module, $o->modules, true)) {
                return false;
            }
            if ($amount < (float) $o->min_amount) {
                return false;
            }
            if ($o->first_booking_only) {
                $first ??= $user ? ! self::hasPaidBooking($user, $booking->id) : true;
                if (! $first) {
                    return false;
                }
            }
            if ($o->max_uses_total !== null && $o->claims()->whereIn('status', ['credited', 'discounted'])->count() >= $o->max_uses_total) {
                return false;
            }
            if ($user && $o->max_uses_per_user !== null
                && $o->claims()->where('user_id', $user->id)->whereIn('status', ['credited', 'discounted'])->count() >= $o->max_uses_per_user) {
                return false;
            }

            return true;
        })->values();
    }

    /** The cards for the payment page. */
    public function cardsFor(Booking $booking, ?User $user = null): array
    {
        $amount = (float) $booking->total_amount;

        return $this->liveFor($booking, $user)->map(fn (PaymentOffer $o) => [
            'id' => $o->id,
            'title' => $o->title,
            'description' => $o->description,
            'terms' => $o->terms,
            'code' => $o->code,
            'kind' => $o->kind,
            'payment_method' => $o->payment_method,
            'page_methods' => self::PAGE_METHOD[$o->payment_method] ?? [],
            'method_label' => self::METHOD_LABELS[$o->payment_method] ?? $o->payment_method,
            'provider' => $o->provider,
            'provider_label' => self::PROVIDERS[strtolower((string) $o->provider)] ?? $o->provider,
            'reward' => $o->kind === 'provider' ? null : $o->rewardOn($amount),
            'value_text' => $this->valueText($o),
            'how' => match ($o->kind) {
                'code' => 'Use code '.$o->code.' for an instant discount.',
                'gateway' => 'The discount comes off on the payment page when you pay with '.$this->payWith($o).'.',
                'cashback' => 'Cashback goes to your '.config('app.name', 'FyndMyTrip').' wallet after you pay with '.$this->payWith($o).'.',
                default => 'Given by '.(self::PROVIDERS[strtolower((string) $o->provider)] ?? ($o->provider ?: 'the provider')).' in their own app after you pay with '.$this->payWith($o).'.',
            },
            'valid_to' => $o->valid_to?->toDateString(),
        ])->all();
    }

    public function valueText(PaymentOffer $o): string
    {
        $v = $o->value_type === 'percentage'
            ? rtrim(rtrim(number_format((float) $o->value, 2), '0'), '.').'%'
            : '₹'.number_format((float) $o->value, 0);
        $cap = $o->value_type === 'percentage' && $o->max_reward ? ' up to ₹'.number_format((float) $o->max_reward, 0) : '';
        $what = in_array($o->kind, ['cashback', 'provider'], true) ? 'cashback' : 'off';

        return $v.' '.$what.$cap;
    }

    protected function payWith(PaymentOffer $o): string
    {
        $p = self::PROVIDERS[strtolower((string) $o->provider)] ?? $o->provider;
        $m = strtolower(self::METHOD_LABELS[$o->payment_method] ?? $o->payment_method);

        return trim(($p ? $p.' ' : '').($o->payment_method === 'any' ? 'any method' : $m));
    }

    public static function hasPaidBooking(User $user, ?int $exceptBookingId = null): bool
    {
        return Booking::withoutTenantScope()->where('created_by_user_id', $user->id)
            ->when($exceptBookingId, fn ($q) => $q->where('id', '!=', $exceptBookingId))
            ->whereIn('status', ['confirmed', 'ticketed', 'completed', 'refund_processing', 'refunded', 'cancelled'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('payment_transactions')->whereColumn('payment_transactions.booking_id', 'bookings.id')->where('payment_transactions.status', 'success'))
            ->exists();
    }

    /**
     * A coupon locked to one payment method (a bank, wallet or UPI code) can
     * only open the gateway for that method.
     *
     * @throws PaymentNotVerifiedException
     */
    public function assertMethodAllowed(Booking $booking, string $method): void
    {
        try {
            $redemptionCode = $booking->coupon_code ?: null;
            $coupon = $redemptionCode ? Coupon::query()->where('code', $redemptionCode)->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $booking->tenant_id))->first() : null;
            if (! $coupon) {
                $couponId = CouponRedemption::query()->where('booking_id', $booking->id)->value('coupon_id');
                $coupon = $couponId ? Coupon::query()->find($couponId) : null;
            }
        } catch (\Throwable) {
            return;
        }
        $methods = $coupon?->payment_methods ?? [];
        if (! $methods || in_array($method, $methods, true)) {
            return;
        }
        $labels = implode(' or ', array_map(fn ($m) => self::METHOD_LABELS[$m] ?? $m, $methods));

        throw new PaymentNotVerifiedException("Code {$coupon->code} works only when you pay by {$labels}. Choose that method, or remove the code to pay another way.");
    }

    /**
     * Cashback offers: credited with the booking's other cashback (when the
     * booking is confirmed), only when the gateway showed that it was paid
     * the way the offer needs. Safe to call more than once.
     */
    public function creditCashback(Booking $booking, ?User $user): void
    {
        if (! $user || $user->is_guest) {
            return;
        }
        try {
            $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_SUCCESS)->latest('id')->first();
            if (! $txn) {
                return;
            }
            $paidWith = ($txn->raw_gateway_response ?? [])['paid_with'] ?? ['method' => $txn->method];
            // One cashback offer per booking, and never more than the margin
            // left after the coupon and points (audit 29 Dec 2026, ACC-3).
            $alreadyCredited = PaymentOfferClaim::query()->where('booking_id', $booking->id)->where('status', 'credited')->exists();
            $room = (float) (string) $booking->promotionRoomLeft();
            foreach ($this->liveFor($booking, $user)->where('kind', 'cashback') as $offer) {
                if (PaymentOfferClaim::query()->where('payment_offer_id', $offer->id)->where('booking_id', $booking->id)->exists()) {
                    continue;
                }
                [$ok, $why] = $this->matches($offer, $paidWith);
                if ($ok && $alreadyCredited) {
                    [$ok, $why] = [false, 'Only one cashback offer applies to a booking.'];
                }
                $amount = $ok ? min($offer->rewardOn((float) $txn->amount), $room) : 0.0;
                if ($ok && $amount <= 0) {
                    [$ok, $why] = [false, 'No room left for cashback on this booking after other savings.'];
                }
                if ($ok) {
                    $alreadyCredited = true;
                    $room -= $amount;
                }
                DB::transaction(function () use ($offer, $booking, $user, $txn, $paidWith, $ok, $why, $amount) {
                    $entry = null;
                    if ($ok && $amount > 0) {
                        $wallet = Wallet::query()->firstOrCreate(['tenant_id' => $booking->tenant_id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $user->id]);
                        $entry = app(WalletService::class)->credit($wallet, number_format($amount, 2, '.', ''), WalletLedgerEntry::REF_CASHBACK, $booking->id,
                            "Payment offer cashback for booking {$booking->booking_reference} ({$offer->title})", null);
                    }
                    PaymentOfferClaim::query()->create([
                        'payment_offer_id' => $offer->id, 'booking_id' => $booking->id, 'user_id' => $user->id, 'payment_transaction_id' => $txn->id,
                        'amount' => $entry ? $amount : 0, 'status' => $entry ? 'credited' : 'not_eligible', 'note' => $entry ? null : $why,
                        'wallet_entry_id' => $entry?->id, 'paid_with' => $paidWith,
                    ]);
                });
            }
        } catch (\Throwable $e) {
            Log::warning('payment offer cashback failed', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Was it paid the way the offer needs?
     *
     * @return array{0: bool, 1: string|null}
     */
    public function matches(PaymentOffer $o, array $paidWith): array
    {
        $method = $paidWith['method'] ?? null;
        if ($o->payment_method !== 'any') {
            $ok = match ($o->payment_method) {
                'card' => in_array($method, ['credit_card', 'debit_card'], true),
                'emi' => $method === 'emi' || ($paidWith['emi'] ?? false),
                default => $method === $o->payment_method,
            };
            if (! $ok) {
                return [false, 'Paid by '.(self::METHOD_LABELS[$method] ?? ($method ?: 'an unknown method')).', the offer needs '.(self::METHOD_LABELS[$o->payment_method] ?? $o->payment_method).'.'];
            }
        }
        if ($o->provider) {
            $want = self::norm($o->provider);
            $got = array_filter([self::norm($paidWith['provider'] ?? ''), self::norm($paidWith['bank'] ?? '')]);
            if (! $got) {
                return [false, 'The gateway did not say which bank or wallet paid.'];
            }
            if (! collect($got)->contains(fn ($g) => str_contains($g, $want) || str_contains($want, $g))) {
                return [false, 'Paid with '.implode(' / ', array_filter([$paidWith['provider'] ?? null, $paidWith['bank'] ?? null])).', the offer needs '.$o->provider.'.'];
            }
        }
        if ($o->card_networks) {
            $net = self::norm($paidWith['network'] ?? '');
            if (! $net || ! collect($o->card_networks)->map(fn ($n) => self::norm($n))->contains($net)) {
                return [false, 'Card network '.($paidWith['network'] ?? 'unknown').' is not in the offer.'];
            }
        }
        if ($o->bin_prefixes) {
            $iin = (string) ($paidWith['iin'] ?? '');
            if ($iin === '' || ! collect($o->bin_prefixes)->contains(fn ($p) => str_starts_with($iin, (string) $p))) {
                return [false, 'The card number range did not match the offer.'];
            }
        }

        return [true, null];
    }

    public static function norm(?string $v): string
    {
        $v = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $v));

        return str_replace(['bankltd', 'bank', 'limited', 'ltd', 'wallet'], '', $v);
    }

    /** A gateway-run offer id we created ourselves (so a lower amount paid with it is expected). */
    public static function gatewayOffer(string $gateway, ?string $offerId): ?PaymentOffer
    {
        if (! $offerId) {
            return null;
        }
        try {
            return PaymentOffer::query()->where('kind', 'gateway')->where('status', 'active')
                ->where($gateway === 'cashfree' ? 'cashfree_offer_code' : 'razorpay_offer_id', $offerId)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Razorpay offer ids to send with a new order, so its page shows them. */
    public static function razorpayOfferIds(?int $bookingId): array
    {
        if (! $bookingId) {
            return [];
        }
        $booking = Booking::withoutTenantScope()->find($bookingId);
        if (! $booking) {
            return [];
        }

        return app(self::class)->liveFor($booking, $booking->createdBy)->where('kind', 'gateway')->pluck('razorpay_offer_id')->filter()->values()->all();
    }
}
