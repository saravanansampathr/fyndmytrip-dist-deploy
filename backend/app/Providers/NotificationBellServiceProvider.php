<?php

namespace App\Providers;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Notifications\Services\InAppNotifier;
use App\Domains\PartnerFinance\Models\CommissionGstClaim;
use App\Domains\PartnerFinance\Models\TdsCertificate;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Support\Models\SupportTicketReply;
use App\Models\User;
use Illuminate\Support\ServiceProvider;

/**
 * The bell in the portal header (gaps-2): who hears about what, for the records that
 * are written in many places (support tickets, deposits, traveller cancellations,
 * GST on commission, TDS certificates). Booking, wallet, credit and money-approval
 * lines are written where those happen (NotificationService, BookingLifecycle,
 * WalletNotificationService, MoneyApprovalService).
 */
class NotificationBellServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $bell = fn () => app(InAppNotifier::class);
        $by = fn () => auth()->id();

        SupportTicket::created(function (SupportTicket $t) use ($bell, $by) {
            $b = $bell();
            $people = $b->staff('ticket.manage');
            if ($t->assigned_to_user_id) {
                $people = $people->push(User::query()->find($t->assigned_to_user_id));
            }
            $b->notify($people, 'ticket_new', 'New support ticket: '.mb_substr((string) $t->subject, 0, 100), mb_substr((string) $t->description, 0, 200), '/support-tickets', 'ticket', $t->id, $by());
        });
        SupportTicket::updated(function (SupportTicket $t) use ($bell, $by) {
            $b = $bell();
            if ($t->wasChanged('assigned_to_user_id') && $t->assigned_to_user_id) {
                $b->notify(User::query()->find($t->assigned_to_user_id), 'ticket_assigned', 'Ticket given to you: '.mb_substr((string) $t->subject, 0, 100), null, '/support-tickets', 'ticket', $t->id, $by());
            }
            if ($t->wasChanged('status') && $t->raised_by_user_id) {
                $b->notify(User::query()->find($t->raised_by_user_id), 'ticket_status', 'Your ticket is now '.str_replace('_', ' ', (string) $t->status).': '.mb_substr((string) $t->subject, 0, 90), null, '/support-tickets', 'ticket', $t->id, $by());
            }
        });
        SupportTicketReply::created(function (SupportTicketReply $r) use ($bell) {
            $t = SupportTicket::withoutGlobalScopes()->find($r->ticket_id);
            if (! $t) {
                return;
            }
            $b = $bell();
            // The raiser hears from the team; the team (assignee, or everyone who answers tickets) hears from the raiser.
            $people = (int) $r->user_id === (int) $t->raised_by_user_id
                ? ($t->assigned_to_user_id ? collect([User::query()->find($t->assigned_to_user_id)]) : $b->staff('ticket.manage'))
                : collect([User::query()->find($t->raised_by_user_id)]);
            $b->notify($people, 'ticket_reply', 'New reply on: '.mb_substr((string) $t->subject, 0, 100), mb_substr((string) $r->message, 0, 200), '/support-tickets', 'ticket_reply', $r->id, (int) $r->user_id);
        });

        OfflinePaymentRequest::created(function (OfflinePaymentRequest $p) use ($bell) {
            $b = $bell();
            $b->notify($b->staff('payments.offline.review'), 'deposit_new', 'Deposit to check: ₹'.number_format((float) $p->amount, 2).' by '.$p->payment_mode,
                'Reference '.$p->transaction_ref_number, '/offline-payments', 'offline_payment', $p->id, (int) $p->requested_by_user_id);
        });
        OfflinePaymentRequest::updated(function (OfflinePaymentRequest $p) use ($bell) {
            if ($p->wasChanged('status') && $p->status === OfflinePaymentRequest::STATUS_REJECTED) {
                $bell()->notify(User::query()->find($p->requested_by_user_id), 'deposit_rejected', 'Deposit of ₹'.number_format((float) $p->amount, 2).' not approved',
                    $p->rejection_reason, '/offline-payments', 'offline_payment', $p->id);
            }
        });

        PassengerCancellation::created(function (PassengerCancellation $c) use ($bell) {
            $b = $bell();
            $booking = Booking::withoutTenantScope()->find($c->booking_id);
            $b->notify($b->staff('booking.refund'), 'traveller_cancellation', 'Travellers to cancel on '.($booking ? InAppNotifier::bookingName($booking) : 'a booking'),
                $c->reason, '/traveller-cancellations', 'passenger_cancellation', $c->id, (int) $c->requested_by_user_id);
        });
        PassengerCancellation::updated(function (PassengerCancellation $c) use ($bell) {
            if ($c->wasChanged('status') && in_array($c->status, [PassengerCancellation::STATUS_CONFIRMED, PassengerCancellation::STATUS_REJECTED], true)) {
                $bell()->notify(User::query()->find($c->requested_by_user_id), 'traveller_cancellation_'.$c->status,
                    $c->status === PassengerCancellation::STATUS_CONFIRMED ? 'Travellers cancelled and refunded' : 'Travellers could not be cancelled',
                    $c->decision_note ?? null, '/my-bookings', 'passenger_cancellation', $c->id);
            }
        });

        CommissionGstClaim::updated(function (CommissionGstClaim $c) use ($bell) {
            if (! $c->wasChanged('status')) {
                return;
            }
            $b = $bell();
            match ($c->status) {
                CommissionGstClaim::STATUS_SUBMITTED => $b->notify($b->staff('payments.offline.review'), 'gst_claim_submitted', 'GST invoice to check for '.$c->period, 'GST ₹'.number_format((float) $c->gst_amount, 2), '/gst-claims', 'gst_claim', $c->id),
                CommissionGstClaim::STATUS_REJECTED => $b->notify($b->accountAdmins($c->tenant_id), 'gst_claim_rejected', 'GST invoice for '.$c->period.' turned down', $c->rejection_reason, '/gst-claims', 'gst_claim', $c->id),
                default => null,
            };
        });
        CommissionGstClaim::created(function (CommissionGstClaim $c) use ($bell) {
            if ((float) $c->gst_amount > 0) {
                $b = $bell();
                $b->notify($b->accountAdmins($c->tenant_id), 'gst_claim_open', 'GST on your '.$c->period.' commission: send your invoice', 'GST ₹'.number_format((float) $c->gst_amount, 2), '/gst-claims', 'gst_claim', $c->id);
            }
        });
        TdsCertificate::saved(function (TdsCertificate $t) use ($bell) {
            if ($t->wasRecentlyCreated || $t->wasChanged('file_path')) {
                $b = $bell();
                $b->notify($b->accountAdmins($t->tenant_id), 'tds_certificate', "TDS certificate for {$t->financial_year} {$t->quarter} is ready", null, '/tds-centre', 'tds_certificate', $t->id);
            }
        });
    }
}
