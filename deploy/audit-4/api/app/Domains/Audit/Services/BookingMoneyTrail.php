<?php

namespace App\Domains\Audit\Services;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Booking\Models\Booking;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Every change to a booking's money, with who, when, the old and the new
 * value: fare, our margin, commission, coupon and discounts, points, extras,
 * total, status, and the money kept in metadata (customer markup and
 * discount, card or payment charge, offers, TCS, GST, cashback, refunds).
 * Shown in Admin > Audit log as "Booking money" (audit ACC-20, 30 Dec 2026).
 *
 * Wired on Booking "updated" in AppServiceProvider. Code that saves a booking
 * quietly (saveQuietly skips model events) calls recordQuiet() itself.
 */
class BookingMoneyTrail
{
    public const COLUMNS = ['status', 'gross_amount', 'supplier_net_amount', 'markup_amount', 'commission_amount', 'extras_amount',
        'coupon_code', 'discount_amount', 'loyalty_points_used', 'loyalty_discount', 'total_amount'];

    /** Metadata keys that hold money. */
    protected const META = '/(markup|discount|fee|charge|amount|tcs|gst|cashback|refund|commission|price|fare|tax|offer)/i';

    /** From the model's own original values (the "updated" event). */
    public function recordUpdated(Booking $booking): void
    {
        $this->write($booking, $this->snapshotOf($booking, true), $this->snapshotOf($booking, false));
    }

    /** For a quiet save: $before is the money as it was before the change. */
    public function recordQuiet(Booking $booking, array $before): void
    {
        $this->write($booking, $before, $this->snapshotOf($booking, false));
    }

    /** saveQuietly() (no model events) that still writes the money change down. */
    public static function saveQuietly(Booking $booking): void
    {
        $trail = app(self::class);
        $before = $trail->snapshotOf($booking, true);
        $booking->saveQuietly();
        $trail->recordQuiet($booking, $before);
    }

    protected function snapshotOf(Booking $booking, bool $original): array
    {
        $get = fn (string $k) => $original ? $booking->getOriginal($k) : $booking->getAttribute($k);
        $out = [];
        foreach (self::COLUMNS as $c) {
            $out[$c] = $get($c);
        }
        $meta = $get('metadata');
        $meta = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) ($meta ?? []);
        foreach ($meta as $k => $v) {
            if (is_string($k) && preg_match(self::META, $k) && (is_scalar($v) || $v === null)) {
                $out['metadata.'.$k] = $v;
            }
        }

        return $out;
    }

    protected function write(Booking $booking, array $before, array $after): void
    {
        $changes = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            $old = $before[$k] ?? null;
            $new = $after[$k] ?? null;
            $same = is_numeric($old) && is_numeric($new) ? abs((float) $old - (float) $new) < 0.005 : (string) $old === (string) $new;
            if (! $same) {
                $changes[$k] = [$old, $new];
            }
        }
        if (! $changes) {
            return;
        }
        try {
            $user = Auth::guard('sanctum')->user() ?? Auth::user();
            AuditLog::query()->create([
                'user_id' => $user?->id,
                'tenant_id' => $booking->tenant_id,
                'action' => 'money_changed',
                'subject_type' => 'Booking',
                'subject_id' => $booking->id,
                'label' => mb_substr((string) ($booking->booking_reference ?? ('Booking #'.$booking->id)), 0, 191),
                'changes' => $changes,
                'ip' => app()->runningInConsole() ? null : request()?->ip(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
