<?php

namespace App\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\GstService;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * The price lines printed on a booking's e-ticket, voucher, policy and
 * invoice. The user's rules (2026-11-11):
 *
 * - Direct (B2C) customers: our markup and the GST on it are never shown.
 *   Both are folded into the Base Fare. The airline's own tax breakup (K3
 *   GST, fuel surcharge, airport taxes), which comes from the supplier API,
 *   is shown.
 * - B2B partners (agent, sub-agent, white-label, API partner): the supplier
 *   Base Fare, the airline tax breakup, our Convenience fee and the 18% GST
 *   on it (CGST + SGST or IGST), so the partner can claim input tax credit.
 * - The fare-less e-ticket is a B2B tool. Direct customers always get the
 *   ticket with the price.
 */
class CustomerFare
{
    /** Airline tax codes, grouped into the lines a traveller sees. */
    private const TAX_GROUPS = [
        'K3' => 'Airline GST (K3)',
        'YQ' => 'Fuel surcharge (YQ/YR)',
        'YR' => 'Fuel surcharge (YQ/YR)',
    ];

    private const OTHER_TAXES = 'Airport & other taxes';

    /**
     * Price lines. They always add up to the booking total.
     *
     * @return array<int, array{label: string, amount: float}>
     */
    public static function rows(Booking $booking, string $fareLabel = 'Base Fare', ?string $sellerReg = null, ?string $buyerReg = null): array
    {
        $taxes = self::airlineTaxes($booking);
        $supplierBase = round((float) $booking->supplier_net_amount - array_sum($taxes), 2);
        $markup = self::markup($booking);

        $rows = [];
        if (($passThrough = self::passThrough($booking)) > 0) {
            // Visa / embassy fees and other amounts paid on the customer's behalf (pure agent,
            // Jan 2027): their own line with no GST; GST only on our service charge, for
            // direct customers and partners alike.
            $rows[] = ['label' => self::passThroughLabel($booking).' (reimbursement, no GST)', 'amount' => $passThrough];
            $other = round($supplierBase - $passThrough, 2);
            if ($other > 0.005) {
                $rows[] = ['label' => 'Other charges', 'amount' => $other];
            }
            [$fee, $gst] = self::splitFee($booking, $markup);
            if ($fee > 0) {
                $rows[] = ['label' => 'Service charge', 'amount' => $fee];
                $gstLines = app(GstService::class)->breakdown(
                    $booking->module,
                    $gst,
                    $sellerReg ?? self::sellerReg(),
                    $buyerReg ?? (self::isB2B($booking) ? Tenant::query()->whereKey($booking->tenant_id)->value('business_registration_no') : null),
                )['lines'];
                foreach ($gstLines as $line) {
                    $rows[] = ['label' => $line['label'].' on service charge', 'amount' => $line['amount']];
                }
            }
        } elseif (self::packageGst($booking) > 0) {
            // Holiday package billed "+ 5% GST" like the suppliers: the
            // package price (our margin inside), then GST on all of it.
            $rows[] = ['label' => $fareLabel, 'amount' => round($supplierBase + $markup, 2)];
            $gstLines = app(GstService::class)->breakdown(
                $booking->module,
                self::packageGst($booking),
                $sellerReg ?? self::sellerReg(),
                $buyerReg ?? (self::isB2B($booking) ? Tenant::query()->whereKey($booking->tenant_id)->value('business_registration_no') : null),
                (float) $booking->metadata['package_gst_rate'],
            )['lines'];
            foreach ($gstLines as $line) {
                $rows[] = ['label' => $line['label'], 'amount' => $line['amount']];
            }
        } elseif (! self::isB2B($booking)) {
            // Markup and our GST on it are hidden inside the base fare.
            $rows[] = ['label' => $fareLabel, 'amount' => round($supplierBase + $markup, 2)];
            foreach ($taxes as $label => $amount) {
                $rows[] = ['label' => $label, 'amount' => $amount];
            }
        } else {
            $rows[] = ['label' => $fareLabel, 'amount' => $supplierBase];
            foreach ($taxes as $label => $amount) {
                $rows[] = ['label' => $label, 'amount' => $amount];
            }
            if ($markup > 0) {
                [$fee, $gst] = self::splitFee($booking, $markup);
                $rows[] = ['label' => 'Convenience fee', 'amount' => $fee];
                $gstLines = app(GstService::class)->breakdown(
                    $booking->module,
                    $gst,
                    $sellerReg ?? self::sellerReg(),
                    $buyerReg ?? Tenant::query()->whereKey($booking->tenant_id)->value('business_registration_no'),
                )['lines'];
                foreach ($gstLines as $line) {
                    $rows[] = ['label' => $line['label'].' on convenience fee', 'amount' => $line['amount']];
                }
            }
        }

        return array_merge($rows, self::extraRows($booking));
    }

    /**
     * The price lines the traveller of a B2B booking sees (Dec 27 2026): the
     * partner's own markup is folded into the fare line and the partner's
     * discount to their customer joins the Discount line, so the partner's
     * markup or margin is never a line of its own. Rows add up to
     * travellerTotal(). Tickets and the partner's customer invoice pass
     * $asDirect = true to fold our convenience fee and its GST into the fare
     * as well, as for a direct customer (Dec 27 2026); the partner invoice
     * keeps the GST lines for input tax credit.
     *
     * @return array<int, array{label: string, amount: float}>
     */
    public static function travellerRows(Booking $booking, string $fareLabel = 'Base Fare', bool $asDirect = false): array
    {
        if (! self::isB2B($booking)) {
            return self::rows($booking, $fareLabel);
        }
        $own = app(\App\Domains\Pricing\Services\OwnMarkupService::class);
        $copy = $booking->replicate();
        if ($asDirect) {
            $copy->channel = Booking::CHANNEL_DIRECT;
        }
        $copy->discount_amount = round((float) $booking->discount_amount + (float) $own->discountFor($booking), 2);
        $rows = self::rows($copy, $fareLabel);
        $rows[0]['amount'] = round($rows[0]['amount'] + (float) $own->forBooking($booking)['amount'], 2);

        return $rows;
    }

    /** What the traveller of this booking pays (see travellerRows()). */
    public static function travellerTotal(Booking $booking): float
    {
        if (! self::isB2B($booking)) {
            return round((float) $booking->total_amount, 2);
        }

        return (float) app(\App\Domains\Pricing\Services\OwnMarkupService::class)->customerTotal($booking);
    }

    /** GST added on top of a holiday package (0 for everything else). */
    /**
     * Money on the booking that was only passed on (embassy / visa fee, or an amount a
     * payment request marked as paid on the customer's behalf): no GST, a reimbursement
     * on the invoice. A payment request records it in metadata; a visa booked on the site
     * takes the embassy fee from its visa product (one per traveller).
     */
    public static function passThrough(Booking $booking): float
    {
        $meta = $booking->metadata ?? [];
        if (isset($meta['pass_through_amount'])) {
            return round(max(0.0, min((float) $meta['pass_through_amount'], (float) $booking->supplier_net_amount)), 2);
        }
        if ($booking->module === Booking::MODULE_VISA && ! empty($meta['visa_product_id'])) {
            $fee = \App\Domains\Visa\Models\VisaProduct::query()->whereKey($meta['visa_product_id'])->value('government_fee');
            if ($fee !== null) {
                return round(max(0.0, min((float) $fee * max(1, (int) $booking->passenger_count), (float) $booking->supplier_net_amount)), 2);
            }
        }

        return 0.0;
    }

    public static function passThroughLabel(Booking $booking): string
    {
        return (string) (($booking->metadata['pass_through_label'] ?? null) ?: ($booking->module === Booking::MODULE_VISA ? 'Embassy visa fee' : 'Amount paid on your behalf'));
    }

    public static function packageGst(Booking $booking): float
    {
        return round((float) ($booking->metadata['package_gst_amount'] ?? 0), 2);
    }

    public static function isB2B(Booking $booking): bool
    {
        return $booking->channel !== null && $booking->channel !== Booking::CHANNEL_DIRECT;
    }

    /**
     * Our markup on the booking (GST-inclusive), including the
     * international card markup when the customer paid by a card issued
     * abroad (CardFeeService): hidden in the Base Fare for direct
     * customers, part of the convenience fee for partners.
     */
    public static function markup(Booking $booking): float
    {
        $gross = (float) $booking->gross_amount;
        $markup = $gross > 0 ? $gross - (float) $booking->supplier_net_amount : (float) $booking->markup_amount;

        return round(max(0.0, $markup) + \App\Domains\Payments\Services\CardFeeService::feeOf($booking), 2);
    }

    /**
     * Our markup split into the taxable fee and the GST on it.
     *
     * @return array{0: float, 1: float}
     */
    public static function splitFee(Booking $booking, ?float $markup = null): array
    {
        $markup ??= self::markup($booking);
        $rate = app(TaxService::class)->gstRate($booking->module);
        $fee = $markup > 0 ? round($markup / (1 + $rate / 100), 2) : 0.0;

        return [$fee, round($markup - $fee, 2)];
    }

    /**
     * The airline's tax breakup stored at booking time, grouped by line.
     *
     * @return array<string, float>
     */
    public static function airlineTaxes(Booking $booking): array
    {
        $out = [];
        foreach ((array) ($booking->metadata['airline_taxes'] ?? []) as $code => $amount) {
            $label = self::TAX_GROUPS[strtoupper((string) $code)] ?? self::OTHER_TAXES;
            $out[$label] = round(($out[$label] ?? 0) + (float) $amount, 2);
        }
        $out = array_filter($out, fn ($v) => $v > 0);
        if (array_sum($out) >= (float) $booking->supplier_net_amount) {
            return [];
        }
        // Fixed order: GST, fuel, other.
        uksort($out, fn ($a, $b) => array_search($a, [self::TAX_GROUPS['K3'], self::TAX_GROUPS['YQ'], self::OTHER_TAXES], true)
            <=> array_search($b, [self::TAX_GROUPS['K3'], self::TAX_GROUPS['YQ'], self::OTHER_TAXES], true));

        return $out;
    }

    /**
     * Add-ons, discount and TCS: things the traveller chose or a tax, so
     * they stay on their own lines.
     *
     * @return array<int, array{label: string, amount: float}>
     */
    public static function extraRows(Booking $booking): array
    {
        $rows = [];
        $extras = (float) $booking->extras_amount;
        if ($extras > 0) {
            $rows[] = ['label' => $booking->module === Booking::MODULE_FLIGHT ? 'Add-on Services (meals / seats / baggage)' : 'Add-on Services', 'amount' => round($extras, 2)];
        }
        $discount = (float) $booking->discount_amount;
        if ($discount > 0) {
            $rows[] = ['label' => 'Discount', 'amount' => -round($discount, 2)];
        }
        $points = (float) $booking->loyalty_discount;
        if ($points > 0) {
            $rows[] = ['label' => 'Loyalty points ('.number_format((int) $booking->loyalty_points_used).')', 'amount' => -round($points, 2)];
        }
        // Payment gateway charge (customer pays it, Dec 28 2026): always its own line, GST included.
        $payCharge = \App\Domains\Payments\Services\PaymentChargeService::feeOf($booking);
        if ($payCharge > 0) {
            $rows[] = ['label' => app(\App\Domains\Payments\Services\PaymentChargeService::class)->settings()['label'].' (incl. GST)', 'amount' => $payCharge];
        }
        $offer = (float) ($booking->metadata['gateway_offer_discount'] ?? 0);
        if ($offer > 0) {
            $rows[] = ['label' => 'Bank / wallet offer', 'amount' => -round($offer, 2)];
        }
        $tcs = (float) ($booking->metadata['tcs_amount'] ?? 0);
        if ($tcs > 0) {
            $rows[] = ['label' => 'TCS on overseas tour package ('.rtrim(rtrim(number_format((float) ($booking->metadata['tcs_rate'] ?? 0), 2), '0'), '.').'%)', 'amount' => round($tcs, 2)];
        }

        return $rows;
    }

    /**
     * Whether this viewer may download the e-ticket without the fare.
     * Only for B2B bookings and only for the business side (agents, their
     * staff, platform staff), never for a direct customer or a guest.
     */
    public static function canHideFare(?User $user, Booking $booking): bool
    {
        if ($user === null || $user->is_guest || $user->role === User::ROLE_CUSTOMER) {
            return false;
        }

        return self::isB2B($booking);
    }

    private static function sellerReg(): ?string
    {
        return Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('business_registration_no');
    }
}
