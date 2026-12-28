<?php

namespace App\Domains\Pricing\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Pricing\Models\OwnMarkupRule;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * A partner's own markup on one booking (see OwnMarkupRule).
 *
 * Order: a per-booking amount the partner typed in (metadata
 * customer_markup) wins; otherwise the most specific active rule of the
 * booking's own account that was valid when the booking was made:
 * a rule for that login > one for the airline / operator / hotel > one
 * for the service > the account-wide rule; ties go to the newest.
 * Direct (B2C) bookings never carry one.
 */
class OwnMarkupService
{
    /** @return array{amount: string, source: string, rule_id: ?int, rule_name: ?string} */
    public function forBooking(Booking $booking): array
    {
        $none = ['amount' => '0.00', 'source' => 'none', 'rule_id' => null, 'rule_name' => null];
        if ($booking->channel === null || $booking->channel === Booking::CHANNEL_DIRECT) {
            return $none;
        }

        $override = $booking->metadata['customer_markup'] ?? null;
        if (is_array($override) && isset($override['amount'])) {
            return ['amount' => self::money($override['amount']), 'source' => 'booking', 'rule_id' => null, 'rule_name' => null];
        }

        $rule = $this->bestRule($booking);
        if (! $rule) {
            return $none;
        }

        return ['amount' => $this->amountFor($rule, $booking), 'source' => 'rule', 'rule_id' => $rule->id, 'rule_name' => $rule->name];
    }

    public function bestRule(Booking $booking): ?OwnMarkupRule
    {
        $at = $booking->created_at ?? now();
        $product = ProductMatch::forBooking($booking);

        return OwnMarkupRule::withoutTenantScope()
            ->where('tenant_id', $booking->tenant_id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('module')->orWhere('module', $booking->module))
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $booking->created_by_user_id))
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $at))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $at))
            ->get()
            ->filter(fn (OwnMarkupRule $r) => ProductMatch::matches($r->product_codes, $product))
            ->sortByDesc(fn (OwnMarkupRule $r) => [
                ($r->user_id !== null ? 4 : 0) + (! empty($r->product_codes) ? 2 : 0) + ($r->module !== null ? 1 : 0),
                $r->id,
            ])
            ->first();
    }

    public function amountFor(OwnMarkupRule $rule, Booking $booking): string
    {
        $value = BigDecimal::of((string) $rule->value);
        $amount = match ($rule->rule_type) {
            OwnMarkupRule::TYPE_PERCENTAGE => BigDecimal::of((string) $booking->total_amount)->multipliedBy($value)->dividedBy(100, 4, RoundingMode::HALF_UP),
            OwnMarkupRule::TYPE_FIXED_PER_PAX => $value->multipliedBy(max(1, (int) $booking->passenger_count)),
            default => $value,
        };

        return (string) $amount->toScale(2, RoundingMode::HALF_UP);
    }

    /**
     * A discount the partner gives their customer on one booking (metadata
     * customer_discount). It comes out of the partner's own markup only, so
     * it is never more than that markup; FyndMyTrip's price is untouched.
     */
    public function discountFor(Booking $booking): string
    {
        $d = $booking->metadata['customer_discount']['amount'] ?? null;
        if ($d === null || $booking->channel === null || $booking->channel === Booking::CHANNEL_DIRECT) {
            return '0.00';
        }

        return (string) BigDecimal::min(BigDecimal::of((string) $d), BigDecimal::of($this->forBooking($booking)['amount']))->toScale(2, RoundingMode::HALF_UP);
    }

    /** What the partner's customer pays: the platform price plus the partner's own markup, less their discount. */
    public function customerTotal(Booking $booking): string
    {
        return (string) BigDecimal::of((string) $booking->total_amount)
            ->plus($this->forBooking($booking)['amount'])
            ->minus($this->discountFor($booking))
            ->toScale(2, RoundingMode::HALF_UP);
    }

    public static function money(mixed $v): string
    {
        return (string) BigDecimal::of((string) $v)->toScale(2, RoundingMode::HALF_UP);
    }
}
