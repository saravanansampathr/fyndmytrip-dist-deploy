<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Services\BookingLifecycle;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Keeps the supplier side of each booking's money:
 *
 *   recordCost()    when a booking is ticketed (or confirmed, for holidays
 *                   and visas): what the supplier charged us. API suppliers
 *                   take it from our prepaid balance at ticketing, so it is
 *                   recorded as paid; holidays and visas are paid by the ops
 *                   team later, so they start as "to pay".
 *   expectRefund()  when a confirmed booking is cancelled or refunded: what
 *                   the supplier should give back (our estimate until the
 *                   supplier says), due in N days (Booking accounts settings).
 *   settle()        staff record what was actually paid or received, when,
 *                   and the supplier's reference. A refund that comes in
 *                   lower than expected records the difference as the
 *                   supplier's charge.
 *
 * Nothing here moves money; these are the records the accounts are built on.
 */
class SupplierSettlementService
{
    public function __construct(protected SettingsService $settings) {}

    public function recordCost(Booking $booking, ?User $by = null): ?SupplierSettlement
    {
        $net = BigDecimal::of((string) ($booking->supplier_net_amount ?: '0'));
        if ($net->isLessThanOrEqualTo(0) || ! $booking->supplier_code || $booking->isImported()) {
            return null;
        }
        $existing = SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', SupplierSettlement::KIND_COST)->first();
        if ($existing) {
            return $existing;
        }

        $opsPaid = in_array($booking->module, BookingLifecycle::CONFIRM_ONLY_MODULES, true);
        $row = SupplierSettlement::query()->create([
            'tenant_id' => $booking->tenant_id,
            'booking_id' => $booking->id,
            'supplier_code' => strtoupper((string) $booking->supplier_code),
            'kind' => SupplierSettlement::KIND_COST,
            'status' => $opsPaid ? SupplierSettlement::STATUS_EXPECTED : SupplierSettlement::STATUS_SETTLED,
            'currency' => $booking->currency ?: 'INR',
            'expected_amount' => (string) $net->toScale(2, RoundingMode::HALF_UP),
            'settled_amount' => $opsPaid ? null : (string) $net->toScale(2, RoundingMode::HALF_UP),
            'reference' => $this->supplierRefs($booking) ?: null,
            'expected_on' => $opsPaid ? now()->toDateString() : null,
            'settled_at' => $opsPaid ? null : now(),
            'created_by_user_id' => $by?->id,
            'notes' => $opsPaid ? 'To pay the supplier (holiday / visa fulfilled by our team).' : 'Taken from our prepaid balance at the supplier when the booking was confirmed.',
        ]);

        BookingEvent::log($booking->id, 'supplier_cost', ($opsPaid ? 'Supplier cost to pay: ' : 'Supplier cost paid: ').$row->currency.' '.$row->expected_amount.' to '.$row->supplier_code.'.', $by);

        return $row;
    }

    /**
     * @param  string|null  $customerRefund  what the customer gets back, to scale our estimate of the supplier refund
     */
    public function expectRefund(Booking $booking, ?string $customerRefund = null, ?User $by = null): ?SupplierSettlement
    {
        $cost = SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', SupplierSettlement::KIND_COST)->first();
        if (! $cost) {
            return null; // the supplier was never paid (hold, failed booking): nothing to get back
        }

        $costAmount = BigDecimal::of($cost->effectiveAmount());
        $expected = $costAmount;
        $total = BigDecimal::of((string) ($booking->total_amount ?: '0'));
        if ($customerRefund !== null && $total->isGreaterThan(0)) {
            $share = BigDecimal::of($customerRefund)->dividedBy($total, 6, RoundingMode::HALF_UP);
            $expected = $costAmount->multipliedBy($share->isGreaterThan(1) ? BigDecimal::one() : $share);
        }
        $expected = $expected->toScale(2, RoundingMode::HALF_UP);
        $days = max(1, (int) $this->settings->value('booking_accounts', 'supplier_refund_days', 7));

        $open = SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', SupplierSettlement::KIND_REFUND)
            ->where('status', SupplierSettlement::STATUS_EXPECTED)->first();
        if ($open) {
            // A better figure (the customer refund is now known): update our own estimate only.
            if ($open->is_estimate && (string) $open->expected_amount !== (string) $expected) {
                $open->update(['expected_amount' => (string) $expected]);
            }

            return $open;
        }
        if (SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', SupplierSettlement::KIND_REFUND)->exists()) {
            return null; // already received or closed
        }

        $row = SupplierSettlement::query()->create([
            'tenant_id' => $booking->tenant_id,
            'booking_id' => $booking->id,
            'supplier_code' => $cost->supplier_code,
            'kind' => SupplierSettlement::KIND_REFUND,
            'status' => SupplierSettlement::STATUS_EXPECTED,
            'currency' => $cost->currency,
            'expected_amount' => (string) $expected,
            'is_estimate' => true,
            'reference' => $cost->reference,
            'expected_on' => now()->addDays($days)->toDateString(),
            'created_by_user_id' => $by?->id,
            'notes' => 'Our estimate until the supplier confirms its refund and charges.',
        ]);

        BookingEvent::log($booking->id, 'supplier_refund_expected', "Refund expected from {$row->supplier_code}: {$row->currency} {$row->expected_amount} by ".$row->expected_on->format('d M Y').'.', $by);
        app(BookingMoneyNotifier::class)->supplierCancellation($booking, $row);

        return $row;
    }

    /**
     * Staff record a payment to, or a refund from, the supplier.
     *
     * @param  array{amount: string|float, settled_on?: ?string, reference?: ?string, notes?: ?string, status?: ?string}  $data
     */
    public function settle(SupplierSettlement $row, array $data, User $by): SupplierSettlement
    {
        $status = $data['status'] ?? SupplierSettlement::STATUS_SETTLED;
        if (! in_array($status, SupplierSettlement::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status.');
        }
        if ($row->status === SupplierSettlement::STATUS_SETTLED) {
            throw new InvalidArgumentException('This line is already settled.');
        }
        $amount = BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HALF_UP);
        if ($amount->isNegative()) {
            throw new InvalidArgumentException('The amount cannot be below zero.');
        }

        $row->update([
            'status' => $status,
            'settled_amount' => $status === SupplierSettlement::STATUS_SETTLED ? (string) $amount : $row->settled_amount,
            'reference' => ($data['reference'] ?? null) ?: $row->reference,
            'settled_at' => $status === SupplierSettlement::STATUS_SETTLED ? (! empty($data['settled_on']) ? \Illuminate\Support\Carbon::parse($data['settled_on'])->setTimeFrom(now()) : now()) : null,
            'settled_by_user_id' => $by->id,
            'notes' => ($data['notes'] ?? null) ?: $row->notes,
        ]);

        $booking = $row->booking;
        $verb = match ([$row->kind, $status]) {
            [SupplierSettlement::KIND_REFUND, SupplierSettlement::STATUS_SETTLED] => 'Refund received from',
            [SupplierSettlement::KIND_COST, SupplierSettlement::STATUS_SETTLED] => 'Paid to',
            [SupplierSettlement::KIND_CHARGE, SupplierSettlement::STATUS_SETTLED] => 'Charge settled with',
            default => 'Marked '.str_replace('_', ' ', $status).':',
        };
        BookingEvent::log($booking->id, 'supplier_'.$row->kind.'_'.$status, "{$verb} {$row->supplier_code}: {$row->currency} ".($status === SupplierSettlement::STATUS_SETTLED ? $amount : $row->expected_amount).($row->reference ? " (ref {$row->reference})" : '').'.', $by);

        // The supplier kept part of it: that part is their charge.
        if ($row->kind === SupplierSettlement::KIND_REFUND && $status === SupplierSettlement::STATUS_SETTLED) {
            $kept = BigDecimal::of((string) $row->expected_amount)->minus($amount);
            if ($kept->isGreaterThan(0)) {
                SupplierSettlement::query()->create([
                    'tenant_id' => $row->tenant_id, 'booking_id' => $row->booking_id, 'supplier_code' => $row->supplier_code,
                    'kind' => SupplierSettlement::KIND_CHARGE, 'status' => SupplierSettlement::STATUS_SETTLED, 'currency' => $row->currency,
                    'expected_amount' => (string) $kept, 'settled_amount' => (string) $kept, 'reference' => $row->reference,
                    'settled_at' => $row->settled_at, 'created_by_user_id' => $by->id, 'settled_by_user_id' => $by->id,
                    'notes' => 'Kept by the supplier (expected '.$row->expected_amount.', received '.$amount.').',
                ]);
            }
            app(BookingMoneyNotifier::class)->staffStep($booking, 'Supplier refund received', $row->currency.' '.$amount, 'our account', $by, $row);
        }

        return $row->fresh();
    }

    /** A line staff add by hand (an extra supplier charge, a cost the system did not know). */
    public function addManual(Booking $booking, array $data, User $by): SupplierSettlement
    {
        if (! in_array($data['kind'], SupplierSettlement::KINDS, true)) {
            throw new InvalidArgumentException('Unknown kind.');
        }
        $amount = (string) BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HALF_UP);
        $settled = ($data['status'] ?? SupplierSettlement::STATUS_EXPECTED) === SupplierSettlement::STATUS_SETTLED;

        $row = SupplierSettlement::query()->create([
            'tenant_id' => $booking->tenant_id,
            'booking_id' => $booking->id,
            'supplier_code' => strtoupper((string) (($data['supplier_code'] ?? null) ?: $booking->supplier_code ?: 'OTHER')),
            'kind' => $data['kind'],
            'status' => $settled ? SupplierSettlement::STATUS_SETTLED : SupplierSettlement::STATUS_EXPECTED,
            'currency' => $booking->currency ?: 'INR',
            'expected_amount' => $amount,
            'settled_amount' => $settled ? $amount : null,
            'reference' => $data['reference'] ?? null,
            'expected_on' => $data['expected_on'] ?? null,
            'settled_at' => $settled ? now() : null,
            'created_by_user_id' => $by->id,
            'settled_by_user_id' => $settled ? $by->id : null,
            'notes' => $data['notes'] ?? null,
        ]);
        BookingEvent::log($booking->id, 'supplier_'.$row->kind.'_added', 'Supplier '.$row->kind.' added by hand: '.$row->currency.' '.$amount.' ('.$row->supplier_code.').', $by);

        return $row;
    }

    public function supplierRefs(Booking $booking): string
    {
        $refs = collect($booking->metadata['leg_supplier_refs'] ?? [])->pluck('supplier_booking_ref')->filter();
        if ($booking->supplier_booking_ref) {
            $refs->prepend($booking->supplier_booking_ref);
        }

        return $refs->unique()->implode(', ');
    }
}
