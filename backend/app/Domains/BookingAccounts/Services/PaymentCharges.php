<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Settings\Services\SettingsService;

/**
 * One payment as the money record shows it: gateway, mode (card, UPI, net
 * banking...), amount, convenience fee, status, references, and what the
 * gateway keeps (MDR) plus GST on it.
 *
 * The gateway's charge is worked out from Booking accounts > Settings (each
 * gateway's % and the GST on it), the same figures the booking's money
 * statement uses. A gateway with no % set shows "not set", never a guess.
 *
 * MDR, its GST and the net amount are our costs, so they are only included
 * when $withCharges is true (super admins and the accounts team).
 */
class PaymentCharges
{
    /** How each mode reads on screen. */
    public const MODES = [
        'card' => 'Card', 'credit_card' => 'Credit card', 'debit_card' => 'Debit card', 'upi' => 'UPI',
        'netbanking' => 'Net banking', 'net_banking' => 'Net banking', 'wallet' => 'Wallet', 'emi' => 'EMI',
        'paylater' => 'Pay later', 'pay_later' => 'Pay later', 'cardless_emi' => 'Cardless EMI', 'bank_transfer' => 'Bank transfer',
    ];

    protected ?array $pct = null;

    protected ?float $gst = null;

    public function __construct(protected SettingsService $settings) {}

    public static function modeLabel(?string $method): ?string
    {
        if (! $method) {
            return null;
        }
        $k = strtolower($method);

        return self::MODES[$k] ?? ucwords(str_replace('_', ' ', $k));
    }

    /**
     * Every payment on a booking, oldest first: gateway payments and what was
     * paid from (or returned to) the wallet.
     */
    public function forBooking(Booking $b, bool $withCharges): array
    {
        $rows = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->orderBy('id')->get()
            ->map(fn ($t) => $this->row($t, $withCharges))->all();
        $wallet = WalletLedgerEntry::query()->where('reference_id', $b->id)
            ->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->orderBy('id')->get();
        foreach ($wallet as $w) {
            $debit = $w->entry_type === WalletLedgerEntry::DEBIT;
            $amount = round((float) $w->amount * ($debit ? 1 : -1), 2);
            $rows[] = ['id' => null, 'at' => optional($w->created_at)->toIso8601String(), 'updated_at' => null, 'gateway' => 'wallet',
                'mode' => $debit ? 'Wallet' : 'Wallet (returned)', 'amount' => $amount, 'convenience_fee' => 0.0,
                'wallet_amount' => round((float) $w->amount, 2), 'currency' => $b->currency, 'status' => 'success',
                'reference' => null, 'order_id' => null, 'test_mode' => false]
                + ($withCharges ? ['mdr_percent' => null, 'mdr' => 0.0, 'mdr_gst' => 0.0, 'mdr_total' => 0.0, 'net' => $amount, 'mdr_note' => 'No gateway charge on wallet money.'] : []);
        }
        usort($rows, fn ($x, $y) => strcmp((string) $x['at'], (string) $y['at']));

        return $rows;
    }

    public function row(PaymentTransaction $t, bool $withCharges): array
    {
        $row = [
            'id' => $t->id,
            'at' => optional($t->created_at)->toIso8601String(),
            'updated_at' => optional($t->updated_at)->toIso8601String(),
            'gateway' => $t->gateway,
            'mode' => self::modeLabel($t->method),
            'amount' => round((float) $t->amount, 2),
            'convenience_fee' => round((float) $t->card_fee, 2),
            'wallet_amount' => round((float) $t->wallet_amount, 2),
            'currency' => $t->currency,
            'status' => $t->status,
            'reference' => $t->gateway_payment_id ?: $t->gateway_txn_id,
            'order_id' => $t->gateway_order_id,
            'test_mode' => ! $t->is_live,
        ];
        if ($withCharges) {
            $row += $this->charges($t);
        }

        return $row;
    }

    /** MDR and GST on it for one payment (only a successful payment is charged). */
    public function charges(PaymentTransaction $t): array
    {
        $this->pct ??= array_change_key_case((array) $this->settings->value('booking_accounts', 'gateway_charge_percent', []), CASE_LOWER);
        $this->gst ??= (float) $this->settings->value('booking_accounts', 'gateway_charge_gst', 18);
        $gw = strtolower((string) $t->gateway);
        $pct = $this->pct[$gw] ?? null;
        if ($t->status !== PaymentTransaction::STATUS_SUCCESS && $t->status !== PaymentTransaction::STATUS_REFUNDED) {
            return ['mdr_percent' => $pct === '' ? null : $pct, 'mdr' => 0.0, 'mdr_gst' => 0.0, 'mdr_total' => 0.0, 'net' => 0.0, 'mdr_note' => 'No charge: the payment did not go through.'];
        }
        if ($pct === null || $pct === '') {
            return ['mdr_percent' => null, 'mdr' => null, 'mdr_gst' => null, 'mdr_total' => null, 'net' => null,
                'mdr_note' => 'Gateway charge not set for '.($gw ?: 'this gateway').' (Booking accounts > Settings).'];
        }
        $mdr = round((float) $t->amount * (float) $pct / 100, 2);
        $gst = round($mdr * $this->gst / 100, 2);

        return ['mdr_percent' => (float) $pct, 'mdr' => $mdr, 'mdr_gst' => $gst, 'mdr_total' => round($mdr + $gst, 2),
            'net' => round((float) $t->amount - $mdr - $gst, 2),
            'mdr_note' => rtrim(rtrim(number_format((float) $pct, 3), '0'), '.').'% plus '.rtrim(rtrim(number_format($this->gst, 2), '0'), '.').'% GST, from Booking accounts > Settings.'];
    }
}
