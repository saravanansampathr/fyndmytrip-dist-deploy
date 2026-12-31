<?php

namespace App\Domains\Amendments\Services;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Support\AmendmentTypes;
use App\Domains\BookingAccounts\Services\BookingMoneyNotifier;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Messages for the amendment desk, in the branded email layout (and on
 * WhatsApp where a provider and approved template exist): the traveller or
 * agent (received, quote, done, not possible), the supplier (request and
 * reminders) and staff (assigned, no supplier reply, supplier answered).
 * A message that cannot go out never stops the desk: it is logged.
 */
class AmendmentNotifier
{
    public function __construct(protected NotificationService $notify, protected AmendmentSettings $settings) {}

    public function toCustomer(string $event, Amendment $a, array $extra = []): void
    {
        try {
            $this->notify->sendForBooking($event, $a->booking, $this->vars($a, $extra));
            // The partner who asked gets it too when the booking's contact is their customer.
            $asker = $a->requestedBy;
            $contact = strtolower((string) ($a->booking->contact_email ?: $a->booking->createdBy?->email));
            if ($asker && $asker->email && strtolower($asker->email) !== $contact && ! $asker->isPlatformStaff()) {
                $this->notify->send($event, 'email', $asker->email, $this->notify->bookingVars($a->booking, $this->vars($a, $extra)), $a->booking->tenant, $a->booking_id);
            }
        } catch (Throwable $e) {
            Log::warning("Amendment {$a->reference} message {$event} failed: ".$e->getMessage());
        }
    }

    /** Emails the supplier's amendment desk. False when no address is set. */
    public function toSupplier(string $event, Amendment $a, ?string $message = null): bool
    {
        $email = $this->settings->supplierEmail($a->supplier_code);
        if (! $email) {
            return false;
        }
        try {
            $money = app(BookingMoneyNotifier::class);
            $vars = $this->notify->bookingVars($a->booking, $this->vars($a, [
                'supplier_name' => $money->supplierName((string) $a->supplier_code),
                'supplier_ref' => (string) ($a->booking->supplier_booking_ref ?: $a->booking->booking_code),
                'request_details' => trim($this->requestDetails($a)."\n".($message ? "Note from our team: {$message}" : '')),
            ]));

            return $this->notify->send($event, 'email', $email, $vars, $a->booking->tenant, $a->booking_id) !== null;
        } catch (Throwable $e) {
            Log::warning("Amendment {$a->reference} supplier email {$event} failed: ".$e->getMessage());

            return false;
        }
    }

    /** The assigned person, plus the escalation list when $escalate. */
    public function toStaff(Amendment $a, string $alert, bool $escalate = false): void
    {
        $to = [];
        if ($a->assignedTo?->email) {
            $to[] = $a->assignedTo->email;
        }
        if ($escalate || ! $to) {
            foreach ((array) $this->settings->get('escalate_emails', []) as $e) {
                $to[] = $e;
            }
        }
        $to = array_unique(array_filter($to, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if (! $to && $escalate) {
            // No one set: the platform's alert list (Admin settings → Monitoring).
            $this->notify->alertStaff('amendment_staff_alert', $this->notify->bookingVars($a->booking, $this->vars($a, ['alert' => $alert])), $a->booking_id);

            return;
        }
        foreach ($to as $email) {
            try {
                $this->notify->send('amendment_staff_alert', 'email', $email, $this->notify->bookingVars($a->booking, $this->vars($a, ['alert' => $alert])), null, $a->booking_id);
            } catch (Throwable $e) {
                Log::warning("Amendment {$a->reference} staff alert failed: ".$e->getMessage());
            }
        }
    }

    public function vars(Amendment $a, array $extra = []): array
    {
        $booking = $a->booking;
        $base = rtrim((string) ($booking->tenant?->custom_domain ? 'https://'.$booking->tenant->custom_domain : config('app.frontend_url')), '/');
        $url = $booking->createdBy?->is_guest
            ? $base.'/manage-booking?booking='.rawurlencode((string) ($booking->booking_code ?? $booking->booking_reference))
            : $base.'/my-trips?amendment='.rawurlencode($a->reference);

        return array_merge([
            'amendment_ref' => $a->reference,
            'amendment_type' => mb_strtolower(AmendmentTypes::label($a->type)),
            'travellers' => $this->travellers($a),
            'legs' => $this->legs($a),
            'request_details' => $this->requestDetails($a),
            'quote_lines' => $this->quoteLines($a),
            'decide_url' => $url,
            'manage_url' => $url,
            'quote_valid_until' => $a->quote_expires_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
            'reason' => (string) $a->closed_reason,
        ], $extra);
    }

    public function travellers(Amendment $a): string
    {
        $names = $a->passengers()->map(fn ($p) => trim(($p->title ? $p->title.' ' : '').($p->first_name ? $p->first_name.' '.$p->last_name : $p->name)))->filter()->values()->all();

        return ($a->passenger_ids ? '' : 'All: ').(implode(', ', $names) ?: 'everyone on the booking');
    }

    public function legs(Amendment $a): string
    {
        $legs = $a->segments()->map(fn ($s) => trim($s->origin.'-'.$s->destination.' '.($s->departure_at?->format('d M Y H:i') ?? '').' '.($s->carrier_or_provider ?? '')))->filter()->values()->all();

        return ($a->segment_ids ? '' : 'All: ').(implode('; ', $legs) ?: 'the whole booking');
    }

    public function requestDetails(Amendment $a): string
    {
        $d = (array) $a->details;
        $lines = [];
        if (! empty($d['new_date'])) {
            $lines[] = 'New date wanted: '.date('d M Y', strtotime((string) $d['new_date'])).(! empty($d['new_flight']) ? ' ('.$d['new_flight'].')' : '');
        }
        foreach ((array) ($d['corrected_names'] ?? []) as $c) {
            $lines[] = 'Correct name: '.($c['from'] ?? '').' -> '.($c['name'] ?? '');
        }
        foreach ((array) ($d['add_ons'] ?? []) as $x) {
            $lines[] = 'Add: '.($x['detail'] ?? '').(! empty($x['traveller']) ? ' for '.$x['traveller'] : '');
        }
        if (! empty($d['infant'])) {
            $lines[] = 'Infant: '.trim(($d['infant']['name'] ?? '').' born '.($d['infant']['dob'] ?? ''));
        }
        if (! empty($d['dgca'])) {
            $lines[] = 'Refund under the DGCA rules (flight cancelled or changed by the airline).';
        }
        if ($a->reason) {
            $lines[] = 'Details: '.$a->reason;
        }

        return implode("\n", $lines);
    }

    public function quoteLines(Amendment $a): string
    {
        $m = fn ($v) => $a->currency.' '.number_format((float) $v, 2);
        $lines = [];
        if ($a->supplier_charges !== null) {
            $lines[] = 'Airline / supplier charges: '.$m($a->supplier_charges);
        }
        if ((float) $a->our_fee > 0) {
            $lines[] = 'Our service fee: '.$m($a->our_fee).' + GST '.$m($a->our_fee_gst);
        }
        if ((float) $a->customer_refund > 0) {
            $lines[] = 'Refund to you: '.$m($a->customer_refund);
        }
        if ((float) $a->customer_pays > 0) {
            $lines[] = 'To pay: '.$m($a->customer_pays);
        }
        if (! $lines && $a->customer_refund !== null) {
            $lines[] = 'No charge and no refund.';
        }
        if ($a->quote_note) {
            $lines[] = $a->quote_note;
        }

        return implode("\n", $lines);
    }

    public static function by(?User $u): string
    {
        return $u ? $u->name : 'System';
    }
}
