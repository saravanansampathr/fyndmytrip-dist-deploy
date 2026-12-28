<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAmendment;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Holiday\Models\HolidayEnquiry;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The booking stages that had no customer message before: enquiry
 * received, payment received or failed, change done, refund started, and
 * the visa desk's steps. Each goes through NotificationService, so it uses
 * the same texts (Admin settings → Messages), the tenant's own WhatsApp
 * number and the same log; email/SMS go too wherever a text exists.
 *
 * Nothing here can make a booking, payment or refund fail.
 */
class StageMessages
{
    /** Visa desk and agent steps that staff send from the WhatsApp inbox or the booking. */
    public const STAFF_STAGES = [
        'booking_change_requested' => ['label' => 'Change request received', 'needs' => []],
        'visa_documents_needed' => ['label' => 'Visa: documents needed', 'needs' => ['reason']],
        'visa_submitted' => ['label' => 'Visa: application submitted', 'needs' => ['expected_date']],
        'visa_approved' => ['label' => 'Visa: approved', 'needs' => []],
        'visa_rejected' => ['label' => 'Visa: not granted', 'needs' => []],
        'cab_driver_assigned' => ['label' => 'Cab: driver and car assigned', 'needs' => ['driver_name', 'driver_phone', 'vehicle_number'], 'module' => 'cab'],
        'flight_schedule_changed' => ['label' => 'Flight: airline changed the time', 'needs' => ['new_timing'], 'module' => 'flight'],
    ];

    public static function register(): void
    {
        PaymentTransaction::updated(function (PaymentTransaction $txn) {
            if ($txn->wasChanged('status')) {
                app(self::class)->afterCommit(fn () => app(self::class)->onPayment($txn));
            }
        });
        BookingAmendment::created(function (BookingAmendment $a) {
            app(self::class)->afterCommit(fn () => app(self::class)->onAmendment($a));
        });
        HolidayEnquiry::created(function (HolidayEnquiry $e) {
            app(self::class)->afterCommit(fn () => app(self::class)->enquiry($e->tenant_id, $e->name, $e->phone, 'holiday', $e->package_name ?: 'your holiday', 'ENQ-H'.$e->id));
        });
        Lead::created(function (Lead $lead) {
            if ($lead->source === Lead::SOURCE_WHATSAPP || ! $lead->phone) {
                return; // a WhatsApp lead already got its answer in the chat
            }
            $service = str_starts_with((string) $lead->source, 'visa') ? 'visa' : 'holiday';
            app(self::class)->afterCommit(fn () => app(self::class)->enquiry($lead->tenant_id, $lead->name, $lead->phone, $service, $lead->subject ?: 'your trip', 'ENQ-'.$lead->id));
        });
    }

    /** After the surrounding database transaction (if any) has committed, then after the page has answered. */
    public function afterCommit(callable $fn): void
    {
        DB::afterCommit(function () use ($fn) {
            $run = function () use ($fn) {
                try {
                    $fn();
                } catch (Throwable $e) {
                    Log::warning('WhatsApp stage message failed: '.$e->getMessage());
                }
            };
            app()->runningInConsole() ? $run() : app()->terminating($run);
        });
    }

    public function onPayment(PaymentTransaction $txn): void
    {
        $booking = $txn->booking_id ? Booking::withoutTenantScope()->with(['tenant', 'createdBy'])->find($txn->booking_id) : null;
        if (! $booking || ! empty(($booking->metadata ?? [])['silent']) || $booking->isImported()) {
            return;
        }
        $notify = app(NotificationService::class);
        $amount = ($txn->currency ?: $booking->currency).' '.number_format((float) $txn->amount + (float) $txn->wallet_amount, 2);

        if ($txn->status === PaymentTransaction::STATUS_SUCCESS) {
            // Usually the ticket follows in the same second and its
            // confirmation says it all; this is for the ones that wait.
            if (in_array($booking->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED, Booking::STATUS_FAILED, Booking::STATUS_CANCELLED], true)) {
                return;
            }
            $notify->sendForBooking('payment_received', $booking, ['amount' => $amount]);
        } elseif ($txn->status === PaymentTransaction::STATUS_FAILED) {
            // A payment page replaced by a newer one is not a failure the customer saw.
            if (! empty(($txn->raw_gateway_response ?? [])['superseded']) || $booking->status !== Booking::STATUS_HELD) {
                return;
            }
            $vars = $notify->bookingVars($booking);
            $notify->sendForBooking('payment_failed', $booking, ['amount' => $amount, 'pay_url' => $vars['manage_url']]);
        }
    }

    public function onAmendment(BookingAmendment $a): void
    {
        $booking = Booking::withoutTenantScope()->with(['tenant', 'createdBy'])->find($a->booking_id);
        if (! $booking || ! empty(($booking->metadata ?? [])['silent'])) {
            return;
        }
        app(NotificationService::class)->sendForBooking('booking_changed', $booking, [
            'new_travel_date' => ($a->new_travel_date_start ?? $booking->travel_date_start)?->format('d M Y') ?? '',
            'fee_amount' => ($a->currency ?: $booking->currency).' '.number_format((float) $a->fee_amount, 2),
        ]);
    }

    /** Called by BookingLifecycle when a booking moves to refund_processing. */
    public function onRefundStarted(Booking $booking): void
    {
        $this->afterCommit(function () use ($booking) {
            $fresh = Booking::withoutTenantScope()->with(['tenant', 'createdBy'])->find($booking->id);
            // A wallet refund completes at once: "refunded" says it all.
            if (! $fresh || $fresh->status !== Booking::STATUS_REFUND_PROCESSING) {
                return;
            }
            $refund = \App\Domains\Booking\Models\RefundTransaction::query()->where('booking_id', $fresh->id)->latest('id')->first();
            app(NotificationService::class)->sendForBooking('refund_initiated', $fresh, [
                'refund_amount' => $fresh->currency.' '.number_format((float) ($refund?->requested_amount ?? $fresh->total_amount), 2),
            ]);
        });
    }

    public function enquiry(?int $tenantId, ?string $name, ?string $phone, string $service, string $trip, string $ref): void
    {
        if (! $phone || strlen(PhoneNumber::digits($phone)) < 10) {
            return;
        }
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;
        $brand = TenantMailBranding::resolve($tenant);
        app(NotificationService::class)->send('enquiry_received', 'whatsapp', $phone, [
            'customer_name' => $name ?: 'there',
            'service' => $service,
            'trip' => $trip,
            'enquiry_ref' => $ref,
            'brand_name' => $brand['brand_name'],
            'support_email' => $brand['support_email'],
            'support_phone' => $brand['support_phone'] ?? '',
            'manage_url' => rtrim((string) ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url')), '/').'/my-trips',
        ], $tenant);
    }

    /**
     * A step staff report by hand (visa desk, change request). Sent on every
     * channel that has a text for it, logged on the booking's history.
     *
     * @param  array{reason?: string, expected_date?: string, driver_name?: string, driver_phone?: string, vehicle_number?: string, new_timing?: string}  $fields
     */
    public function staffStage(Booking $booking, string $stage, array $fields, User $by): void
    {
        $extra = array_filter([
            'reason' => isset($fields['reason']) ? mb_substr(trim(preg_replace('/\s+/', ' ', $fields['reason'])), 0, 300) : null,
            'expected_date' => isset($fields['expected_date']) ? \Illuminate\Support\Carbon::parse($fields['expected_date'])->format('d M Y') : null,
            'driver_name' => $this->oneLine($fields['driver_name'] ?? null, 60),
            'driver_phone' => $this->oneLine($fields['driver_phone'] ?? null, 20),
            'vehicle_number' => $this->oneLine($fields['vehicle_number'] ?? null, 20),
            'new_timing' => $this->oneLine($fields['new_timing'] ?? null, 120),
        ], fn ($v) => $v !== null && $v !== '');

        $meta = $booking->metadata ?? [];
        $meta['whatsapp_stages'][] = ['stage' => $stage, 'at' => now()->toIso8601String(), 'by' => $by->id];
        if (str_starts_with($stage, 'visa_')) {
            $meta['visa_stage'] = $stage;
        }
        if ($stage === 'cab_driver_assigned') {
            $meta['driver'] = ['name' => $extra['driver_name'], 'phone' => $extra['driver_phone'], 'vehicle_number' => $extra['vehicle_number']];
        }
        $booking->forceFill(['metadata' => $meta])->saveQuietly();

        BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, self::STAFF_STAGES[$stage]['label'].' (message sent to the customer).', $by);

        app(NotificationService::class)->sendForBooking($stage, $booking->fresh(['tenant', 'createdBy']) ?? $booking, $extra);
    }

    /** Text typed by staff, as one short line (Meta rejects new lines and tabs in values). */
    private function oneLine(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr(trim((string) preg_replace('/\s+/', ' ', $value)), 0, $max);
    }
}
