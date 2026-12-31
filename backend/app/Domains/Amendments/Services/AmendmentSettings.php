<?php

namespace App\Domains\Amendments\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;

/**
 * Amendment desk settings (Admin → Amendment desk → Settings, group
 * "amendments"). Every default here is what the owner was told on Dec 31
 * 2026 and can be changed without a release.
 */
class AmendmentSettings
{
    public const DEFAULTS = [
        'enabled' => true,
        // Where the supplier's API can do it (TripJack flights: cancel, void,
        // full refund), get its charges at once and, when the customer
        // accepts, send it to the supplier without waiting for staff.
        'auto_send_api' => true,
        // When the supplier's API gives the charges, send the quote to the
        // customer by itself (staff can still change it before the yes).
        'auto_quote_customer' => true,
        // Hold bookings: partners and travellers may release a hold themselves
        // (nothing was paid) and ask for changes before paying.
        'holds_self_release' => true,
        'holds_requests' => true,
        // Our service fee per change, before GST, for travellers (b2c) and partners (b2b).
        // 0 until the owner sets amounts. GST is added on top at gst_rate.
        'fees' => ['b2c' => [], 'b2b' => []],
        'gst_rate' => 18,
        // Follow-ups: chase the supplier every N hours until it answers, and
        // tell a manager after M hours without an answer.
        'chase_every_hours' => 2,
        'escalate_after_hours' => 6,
        'escalate_emails' => [],
        // How long the customer's quote stays open before a reminder.
        'quote_valid_hours' => 24,
        // Amendment desk email of each supplier, by supplier code (e.g. TRIPJACK).
        'supplier_emails' => [],
        // Give new requests in turn to active staff with the booking.manage or booking.refund right.
        'auto_assign' => true,
    ];

    public function __construct(protected SettingsService $settings) {}

    public function all(): array
    {
        return array_replace(self::DEFAULTS, (array) $this->settings->get('amendments'));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->all(), $key, $default ?? data_get(self::DEFAULTS, $key));
    }

    /** b2b when the booking belongs to a partner account, else b2c. */
    public static function audience(Booking $booking): string
    {
        $type = $booking->tenant?->type;

        return $type && $type !== Tenant::TYPE_MASTER ? 'b2b' : 'b2c';
    }

    /** Our fee for this change on this booking, before GST. */
    public function feeFor(Booking $booking, string $type): string
    {
        $fees = (array) $this->get('fees.'.self::audience($booking), []);

        return number_format(max(0, (float) ($fees[$type] ?? $fees['default'] ?? 0)), 2, '.', '');
    }

    public function gstOn(string $fee): string
    {
        return number_format(round((float) $fee * (float) $this->get('gst_rate', 18) / 100, 2), 2, '.', '');
    }

    public function supplierEmail(?string $supplierCode): ?string
    {
        if (! $supplierCode) {
            return null;
        }
        $emails = (array) $this->get('supplier_emails', []);
        $email = trim((string) ($emails[strtoupper($supplierCode)] ?? $emails[$supplierCode] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }

        // Else the supplier's refunds email (Booking accounts → Settings).
        return app(\App\Domains\BookingAccounts\Services\BookingMoneyNotifier::class)->supplierEmail($supplierCode);
    }
}
