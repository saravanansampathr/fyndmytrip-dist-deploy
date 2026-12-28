<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\Commission\Models\CommissionCredit;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use Illuminate\Support\Collection;

/**
 * One money statement per booking, worked out from the records that
 * already exist (payments, wallet ledger, refunds, commission) plus the
 * supplier lines in supplier_settlements:
 *
 *   customer  charged, received (card/UPI by gateway, wallet), refunded
 *             (wallet, card/UPI, bank), refunds still in progress
 *   supplier  cost, refunds expected and received, charges kept
 *   costs     gateway charges (when set in Booking accounts → Settings),
 *             agent commission
 *   result    net kept from the customer, net paid to the supplier,
 *             our margin on the booking, and what is still open
 *   checks    plain-language flags for anything that does not add up
 *
 * statements() takes many bookings and runs one grouped query per source,
 * so the accounts list stays fast.
 */
class BookingAccountsService
{
    public function __construct(protected SettingsService $settings) {}

    public function statement(Booking $booking): array
    {
        return $this->statements(collect([$booking]))[$booking->id];
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<int, array>
     */
    public function statements(Collection $bookings): array
    {
        $ids = $bookings->pluck('id')->all();
        if (! $ids) {
            return [];
        }

        $payments = PaymentTransaction::withoutTenantScope()->whereIn('booking_id', $ids)
            ->get(['id', 'booking_id', 'gateway', 'method', 'amount', 'card_fee', 'status', 'is_live', 'created_at', 'updated_at'])->groupBy('booking_id');
        $wallet = WalletLedgerEntry::query()->whereIn('reference_id', $ids)
            ->whereIn('reference_type', [WalletLedgerEntry::REF_BOOKING_PAYMENT, WalletLedgerEntry::REF_REFUND])
            ->get(['reference_id', 'reference_type', 'entry_type', 'amount'])->groupBy('reference_id');
        $refunds = RefundTransaction::query()->withoutGlobalScopes()->whereIn('booking_id', $ids)
            ->get(['booking_id', 'method', 'status', 'requested_amount'])->groupBy('booking_id');
        $supplier = SupplierSettlement::query()->whereIn('booking_id', $ids)->get()->groupBy('booking_id');
        $commission = CommissionCredit::query()->whereIn('booking_id', $ids)
            ->get(['booking_id', 'amount', 'reversed_amount', 'reversed_at'])->groupBy('booking_id');

        $pct = array_change_key_case((array) $this->settings->value('booking_accounts', 'gateway_charge_percent', []), CASE_LOWER);
        $gst = (float) $this->settings->value('booking_accounts', 'gateway_charge_gst', 18);

        $out = [];
        foreach ($bookings as $b) {
            $out[$b->id] = $this->one($b, $payments->get($b->id, collect()), $wallet->get($b->id, collect()), $refunds->get($b->id, collect()),
                $supplier->get($b->id, collect()), $commission->get($b->id, collect()), $pct, $gst);
        }

        return $out;
    }

    protected function one(Booking $b, Collection $payments, Collection $wallet, Collection $refunds, Collection $supplier, Collection $commission, array $pct, float $gst): array
    {
        $r = fn ($v) => round((float) $v, 2);

        $ok = $payments->where('status', PaymentTransaction::STATUS_SUCCESS);
        $byGateway = [];
        $gatewayCharges = 0.0;
        $chargesUnknown = false;
        foreach ($ok->groupBy(fn ($p) => strtolower((string) $p->gateway ?: 'gateway')) as $gw => $rows) {
            $amt = (float) $rows->sum('amount');
            $byGateway[] = ['gateway' => $gw, 'amount' => $r($amt), 'test_mode' => $rows->contains(fn ($p) => ! $p->is_live)];
            if (isset($pct[$gw]) && $pct[$gw] !== '' && $pct[$gw] !== null) {
                $gatewayCharges += $amt * (float) $pct[$gw] / 100 * (1 + $gst / 100);
            } else {
                $chargesUnknown = true;
            }
        }
        $gatewayIn = (float) $ok->sum('amount');
        $cardFee = (float) $ok->sum('card_fee');

        $walletPaid = (float) $wallet->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('entry_type', WalletLedgerEntry::DEBIT)->sum('amount');
        $walletReturned = (float) $wallet->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('entry_type', WalletLedgerEntry::CREDIT)->sum('amount');
        $walletIn = $walletPaid - $walletReturned;

        $done = $refunds->where('status', RefundTransaction::STATUS_COMPLETED);
        $refundedBy = [
            'wallet' => $r($done->where('method', RefundTransaction::METHOD_WALLET)->sum('requested_amount')),
            'source' => $r($done->where('method', RefundTransaction::METHOD_GATEWAY)->sum('requested_amount')),
            'bank' => $r($done->where('method', RefundTransaction::METHOD_BANK_TRANSFER)->sum('requested_amount')),
        ];
        $refunded = array_sum($refundedBy);
        $refundPending = (float) $refunds->where('status', RefundTransaction::STATUS_PROCESSING)->sum('requested_amount');

        $sum = fn (string $kind, ?string $status = null) => (float) $supplier->where('kind', $kind)
            ->when($status, fn ($c) => $c->where('status', $status))->sum(fn ($s) => (float) $s->effectiveAmount());
        $cost = $sum(SupplierSettlement::KIND_COST);
        $costUnpaid = $sum(SupplierSettlement::KIND_COST, SupplierSettlement::STATUS_EXPECTED);
        $supRefundIn = $sum(SupplierSettlement::KIND_REFUND, SupplierSettlement::STATUS_SETTLED);
        $supRefundDue = $sum(SupplierSettlement::KIND_REFUND, SupplierSettlement::STATUS_EXPECTED) + $sum(SupplierSettlement::KIND_REFUND, SupplierSettlement::STATUS_DISPUTED);
        $supCharges = $sum(SupplierSettlement::KIND_CHARGE);
        $late = $supplier->where('kind', SupplierSettlement::KIND_REFUND)->where('status', SupplierSettlement::STATUS_EXPECTED)
            ->contains(fn ($s) => $s->expected_on && $s->expected_on->lt(today()));
        // Before this ledger existed (or for a booking still being made) there is no cost line: use the booking's own figure.
        $costKnown = $supplier->where('kind', SupplierSettlement::KIND_COST)->isNotEmpty();
        if (! $costKnown && in_array($b->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], true)) {
            $cost = (float) $b->supplier_net_amount;
        }

        $commissionNet = (float) $commission->sum(fn ($c) => (float) $c->amount - (float) ($c->reversed_amount ?? 0));

        $receivedFromCustomer = $gatewayIn + $walletIn;
        $netFromCustomer = $receivedFromCustomer - $refunded;
        $netToSupplier = $cost - $supRefundIn;
        // Margin as it will be once the supplier pays back what is due (the
        // supplier's refund is money owed to us, not lost); margin_now is the
        // cash position today.
        $marginNow = $netFromCustomer - $netToSupplier - $gatewayCharges - $commissionNet;
        $margin = $marginNow + $supRefundDue;

        $checks = [];
        $total = (float) $b->total_amount;
        $live = in_array($b->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], true);
        if ($live && $receivedFromCustomer + 1 < $total) {
            $checks[] = ['code' => 'underpaid', 'tone' => 'bad', 'text' => 'Confirmed but the money received ('.number_format($receivedFromCustomer, 2).') is less than the booking total ('.number_format($total, 2).').'];
        }
        if (in_array($b->status, [Booking::STATUS_FAILED, Booking::STATUS_HELD, Booking::STATUS_CART], true) && $netFromCustomer > 1 && $refundPending <= 0) {
            $checks[] = ['code' => 'paid_not_confirmed', 'tone' => 'bad', 'text' => 'Money received but the booking is not confirmed and no refund is started.'];
        }
        if ($refundPending > 0) {
            $checks[] = ['code' => 'customer_refund_pending', 'tone' => 'warn', 'text' => 'Refund of ₹'.number_format($refundPending, 2).' to the customer is in progress.'];
        }
        if ($supRefundDue > 0) {
            $checks[] = ['code' => $late ? 'supplier_refund_late' : 'supplier_refund_due', 'tone' => $late ? 'bad' : 'warn',
                'text' => ($late ? 'Supplier refund is late: ' : 'Supplier refund due: ').'₹'.number_format($supRefundDue, 2).'.'];
        }
        if ($costUnpaid > 0) {
            $checks[] = ['code' => 'supplier_unpaid', 'tone' => 'warn', 'text' => 'Supplier still to be paid ₹'.number_format($costUnpaid, 2).'.'];
        }
        if ($refunded > $receivedFromCustomer + 1) {
            $checks[] = ['code' => 'over_refunded', 'tone' => 'bad', 'text' => 'More was refunded than the customer paid.'];
        }
        if ($live && ! $costKnown && (float) $b->supplier_net_amount <= 0 && $b->supplier_code) {
            $checks[] = ['code' => 'cost_missing', 'tone' => 'warn', 'text' => 'Supplier cost is not recorded for this booking.'];
        }

        return [
            'currency' => $b->currency ?: 'INR',
            'customer' => [
                'charged' => $r($total),
                'received' => $r($receivedFromCustomer),
                'received_gateway' => $r($gatewayIn),
                'received_wallet' => $r($walletIn),
                'card_fee' => $r($cardFee),
                'by_gateway' => $byGateway,
                'refunded' => $r($refunded),
                'refunded_by' => $refundedBy,
                'refund_pending' => $r($refundPending),
                'net' => $r($netFromCustomer),
            ],
            'supplier' => [
                'code' => $b->supplier_code,
                'cost' => $r($cost),
                'cost_recorded' => $costKnown,
                'cost_unpaid' => $r($costUnpaid),
                'refund_received' => $r($supRefundIn),
                'refund_due' => $r($supRefundDue),
                'refund_late' => $late,
                'charges' => $r($supCharges),
                'net' => $r($netToSupplier),
            ],
            'costs' => [
                'gateway_charges' => $chargesUnknown && $gatewayCharges == 0.0 && $gatewayIn > 0 ? null : $r($gatewayCharges),
                'gateway_charges_partly_unset' => $chargesUnknown && $gatewayIn > 0,
                'commission' => $r($commissionNet),
                'discount' => $r((float) $b->discount_amount + (float) $b->loyalty_discount),
                'markup' => $r($b->markup_amount),
            ],
            'margin' => $r($margin),
            'margin_now' => $r($marginNow),
            'open' => [
                'to_customer' => $r($refundPending),
                'from_supplier' => $r($supRefundDue),
                'to_supplier' => $r($costUnpaid),
            ],
            'checks' => $checks,
        ];
    }
}
