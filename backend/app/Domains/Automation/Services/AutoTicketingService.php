<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Models\WorkflowRun;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingLifecycle;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Booking\Services\RefundService;
use App\Domains\Inventory\Models\FlightInventoryItem;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The auto-ticketing robot (what large OTAs call a "ticketing queue"): a
 * paid booking that the supplier refused, or that is still not ticketed a
 * few minutes after payment, is tried again with the supplier on a back-off
 * schedule (2, 5, 15, 30 minutes by default). Before every attempt it asks
 * the supplier whether the booking was ticketed after all, so nothing is
 * ever issued twice. When it works the booking is ticketed, the customer
 * gets the usual confirmation and cashback / commission are paid. After the
 * last attempt staff are alerted, or (if switched on) the customer is
 * refunded automatically. Runs every minute from the scheduler; no paid
 * service involved.
 */
class AutoTicketingService
{
    public function __construct(
        protected SupplierOrchestrator $orchestrator,
        protected BookingStatusService $status,
        protected SettingsService $settings,
    ) {}

    /** @return array{checked:int, ticketed:int, retrying:int, gave_up:int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $cfg = $this->settings->get('automation')['auto_ticketing'] ?? [];
        $out = ['checked' => 0, 'ticketed' => 0, 'retrying' => 0, 'gave_up' => 0];
        if (empty($cfg['enabled'])) {
            return $out;
        }

        foreach ($this->candidates($now, (int) ($cfg['stuck_after_minutes'] ?? 10)) as $booking) {
            $out['checked']++;
            $r = $this->process($booking, $cfg, $now);
            if ($r) {
                $out[$r]++;
            }
        }

        return $out;
    }

    /** Paid bookings the robot should look at now. */
    public function candidates(Carbon $now, int $stuckAfter): \Illuminate\Support\Collection
    {
        $base = fn () => Booking::withoutTenantScope()->notImported()->with(['tenant', 'createdBy'])
            ->whereNotIn('module', BookingLifecycle::CONFIRM_ONLY_MODULES)
            ->whereNotNull('supplier_booking_ref')
            ->where(fn ($q) => $q->whereNull('travel_date_start')->orWhere('travel_date_start', '>=', $now->toDateString()));

        $failed = $base()->where('status', Booking::STATUS_FAILED)->where('updated_at', '>=', $now->copy()->subDays(3))
            ->limit(100)->get()->filter(fn ($b) => BookingLifecycle::wasPaid($b) && BookingLifecycle::paidInFull($b));
        // Only bookings whose money really arrived: a booking that reached
        // 'confirmed' any other way is never sent to the supplier by the robot.
        $stuck = $base()->where('status', Booking::STATUS_CONFIRMED)->where('updated_at', '<=', $now->copy()->subMinutes($stuckAfter))
            ->limit(100)->get()->filter(fn ($b) => BookingLifecycle::wasPaid($b) && BookingLifecycle::paidInFull($b));

        return $failed->concat($stuck)->filter(function (Booking $b) {
            $state = ($b->metadata ?? [])['auto_ticketing']['state'] ?? null;

            return ! in_array($state, ['done', 'gave_up'], true) && $this->legs($b) !== [];
        })->values();
    }

    /** One booking: wait, retry, finish or give up. Returns what happened. */
    public function process(Booking $booking, array $cfg, Carbon $now): ?string
    {
        $meta = $booking->metadata ?? [];
        $state = $meta['auto_ticketing'] ?? ['attempts' => 0, 'state' => 'waiting'];
        $waits = array_values(array_filter(array_map('intval', (array) ($cfg['retry_minutes'] ?? [2, 5, 15, 30])), fn ($m) => $m >= 0)) ?: [5];
        $max = max(1, (int) ($cfg['max_attempts'] ?? 4));
        $attempts = (int) ($state['attempts'] ?? 0);

        if (empty($state['next_at'])) {
            $state['next_at'] = $booking->updated_at->copy()->addMinutes($waits[0])->toIso8601String();
            $state['started_at'] = $now->toIso8601String();
            $this->saveState($booking, $state);
        }
        if ($now->lt(Carbon::parse($state['next_at']))) {
            return null;
        }

        $attempts++;
        $state['attempts'] = $attempts;
        $state['last_at'] = $now->toIso8601String();

        try {
            $tickets = $this->ticket($booking);
        } catch (Throwable $e) {
            $state['last_error'] = mb_substr($e->getMessage(), 0, 300);
            BookingEvent::log($booking->id, BookingEvent::TYPE_SUPPLIER_ERROR, "Auto-ticketing attempt {$attempts} of {$max} failed: ".$state['last_error']);

            if ($attempts >= $max) {
                $state['state'] = 'gave_up';
                $this->saveState($booking, $state);
                $this->giveUp($booking->fresh(), (string) ($cfg['give_up_action'] ?? 'alert'), $state['last_error']);

                return 'gave_up';
            }
            $state['state'] = 'retrying';
            $state['next_at'] = $now->copy()->addMinutes($waits[min($attempts, count($waits) - 1)])->toIso8601String();
            $this->saveState($booking, $state);
            WorkflowRun::record('auto_ticketing', 'failed', "Attempt {$attempts} of {$max}: {$state['last_error']}", $booking->id);

            return 'retrying';
        }

        $state['state'] = 'done';
        $meta = $booking->fresh()->metadata ?? [];
        $meta['auto_ticketing'] = $state;
        if ($tickets) {
            $meta['ticket_numbers'] = $tickets;
        }
        $booking->forceFill(['metadata' => $meta])->saveQuietly();

        $note = "Ticketed automatically on attempt {$attempts}.";
        $this->status->transition($booking->fresh(), Booking::STATUS_TICKETED, null, $note);
        BookingEvent::log($booking->id, BookingEvent::TYPE_SUPPLIER_CONFIRMED, $note);

        $fresh = $booking->fresh(['createdBy']);
        try {
            if ($fresh->createdBy) {
                app(\App\Domains\Cashback\Services\CashbackService::class)->applyCashback($fresh, $fresh->createdBy);
            }
            app(\App\Domains\Commission\Services\CommissionService::class)->applyCommission($fresh);
        } catch (Throwable $e) {
            Log::warning("Auto-ticketing: cashback/commission for booking {$booking->id} failed: ".$e->getMessage());
        }
        WorkflowRun::record('auto_ticketing', 'done', $note, $booking->id);

        return 'ticketed';
    }

    /** @return array<int, array{supplier_code:string, supplier_booking_ref:string}> legs that need the supplier */
    protected function legs(Booking $booking): array
    {
        $legs = ($booking->metadata ?? [])['leg_supplier_refs'] ?? [
            ['supplier_code' => $booking->supplier_code, 'supplier_booking_ref' => $booking->supplier_booking_ref],
        ];

        return array_values(array_filter($legs, fn ($l) => ! empty($l['supplier_code']) && ! empty($l['supplier_booking_ref'])
            && $l['supplier_code'] !== FlightInventoryItem::SUPPLIER_CODE && config('suppliers.adapters.'.$l['supplier_code'])));
    }

    /** Ask the supplier first; issue only what is not issued yet. */
    protected function ticket(Booking $booking): array
    {
        $tickets = [];
        foreach ($this->legs($booking) as $leg) {
            $existing = [];
            try {
                $existing = $this->orchestrator->retrieve($booking->tenant, $leg['supplier_code'], $leg['supplier_booking_ref']);
            } catch (Throwable) {
            }
            if (in_array(strtolower((string) ($existing['status'] ?? '')), ['ticketed', 'issued'], true) && ! empty($existing['ticket_numbers'])) {
                array_push($tickets, ...(array) $existing['ticket_numbers']);

                continue;
            }
            $r = $this->orchestrator->confirm($booking->tenant, $leg['supplier_code'], $leg['supplier_booking_ref']);
            array_push($tickets, ...$r->ticketNumbers);
        }

        return $tickets;
    }

    protected function giveUp(Booking $booking, string $action, string $error): void
    {
        $summary = 'Could not be ticketed after every retry: '.$error;
        if ($action === 'refund') {
            try {
                $this->refund($booking);
                $summary .= ' The customer was refunded automatically.';
            } catch (Throwable $e) {
                $summary .= ' Automatic refund failed ('.$e->getMessage().'); please refund it on the Failed bookings page.';
            }
        } else {
            $summary .= ' Issue it by hand or refund it on the Failed bookings page.';
        }
        WorkflowRun::record('auto_ticketing', 'failed', $summary, $booking->id);
        try {
            $n = app(NotificationService::class);
            $n->alertStaff('staff_alert', $n->bookingVars($booking, ['reason' => $summary]), $booking->id);
        } catch (Throwable) {
        }
    }

    protected function refund(Booking $booking): void
    {
        $system = User::query()->where('role', User::ROLE_SUPER_ADMIN)->orderBy('id')->first();
        if (! $system) {
            throw new \RuntimeException('No super admin account to record the refund.');
        }
        if ($booking->status === Booking::STATUS_CONFIRMED) {
            $this->status->transition($booking, Booking::STATUS_CANCELLED, null, 'Could not be ticketed; refunding automatically.');
            $booking->refresh();
        }
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_SUCCESS)->latest('id')->first();
        $method = $txn && $txn->gateway_payment_id ? RefundTransaction::METHOD_GATEWAY : RefundTransaction::METHOD_WALLET;
        $amount = (float) $booking->total_amount > 0 ? (string) $booking->total_amount : $booking->recalculateTotal();
        app(RefundService::class)->initiate($booking, $system, $method, (string) $amount, ['notes' => 'Automatic refund: the supplier could not issue this booking.']);
    }

    protected function saveState(Booking $booking, array $state): void
    {
        $meta = $booking->fresh()->metadata ?? [];
        $meta['auto_ticketing'] = $state;
        $booking->forceFill(['metadata' => $meta])->saveQuietly();
        $booking->metadata = $meta;
    }
}
