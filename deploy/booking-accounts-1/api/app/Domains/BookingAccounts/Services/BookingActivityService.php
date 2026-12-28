<?php

namespace App\Domains\BookingAccounts\Services;

use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAmendment;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Models\BookingStatusHistory;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\BookingAccounts\Models\SupplierCallLog;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything that happened to one booking, in time order, from every
 * record that touches it: created, supplier calls (with response time),
 * status changes, payments (gateway, method, status), ticket / PNR,
 * invoices and credit notes, change requests and support tickets (who
 * raised, who handled, status), money approvals, refunds (who started,
 * who finished, where the money went), supplier money, and every email /
 * SMS / WhatsApp sent. Plus the key milestones on one line and the money
 * statement (BookingAccountsService).
 *
 * $full is false for logins outside FyndMyTrip (partners, agents): they
 * see their booking's history but not supplier costs, supplier calls or
 * our margin.
 */
class BookingActivityService
{
    public function __construct(protected BookingAccountsService $accounts, protected SupplierSettlementService $settlements) {}

    public function build(Booking $booking, bool $full): array
    {
        $booking->loadMissing(['tenant:id,name', 'createdBy:id,name,email,phone,role', 'segments']);
        $refs = $this->refs($booking);
        $users = [];
        $who = function (?int $id) use (&$users) {
            if (! $id) {
                return null;
            }
            if (! array_key_exists($id, $users)) {
                $u = User::query()->withoutGlobalScopes()->find($id, ['id', 'name', 'email', 'role']);
                $users[$id] = $u ? ['id' => $u->id, 'name' => $u->name ?: $u->email, 'role' => str_replace('_', ' ', (string) $u->role)] : null;
            }

            return $users[$id];
        };

        $items = collect();
        $add = function ($at, string $kind, string $title, ?string $detail = null, ?array $actor = null, string $tone = 'info', ?float $amount = null, array $extra = []) use (&$items) {
            if (! $at) {
                return;
            }
            $items->push(array_merge([
                'at' => Carbon::parse($at)->toIso8601String(),
                'kind' => $kind, 'title' => $title, 'detail' => $detail, 'actor' => $actor, 'tone' => $tone, 'amount' => $amount,
            ], $extra));
        };

        $add($booking->created_at, 'created', 'Booking started', ucfirst($booking->module).' booking '.($booking->booking_code ?? '#'.$booking->id).' created ('.str_replace('_', ' ', (string) $booking->channel).').', $who($booking->created_by_user_id));

        // Supplier calls and response time.
        $calls = $refs ? SupplierCallLog::query()->whereIn('supplier_booking_ref', $refs)->orderBy('id')->get() : collect();
        if ($full) {
            foreach ($calls as $c) {
                $add($c->started_at ?? $c->created_at, 'supplier_call', ucfirst($c->action).' with '.$c->supplier_code.($c->success ? '' : ' failed'),
                    'Supplier answered in '.$this->ms($c->duration_ms).($c->supplier_booking_ref ? ' · ref '.$c->supplier_booking_ref : '').($c->error_message ? ' · '.$c->error_message : ''),
                    null, $c->success ? 'info' : 'bad', null, ['duration_ms' => $c->duration_ms]);
            }
        }

        foreach (BookingStatusHistory::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $h) {
            $tone = in_array($h->to_status, [Booking::STATUS_FAILED], true) ? 'bad' : (in_array($h->to_status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED, Booking::STATUS_REFUNDED], true) ? 'good' : 'info');
            $add($h->created_at, 'status', 'Status: '.$this->label($h->to_status), trim(($h->from_status ? 'From '.$this->label($h->from_status).'. ' : '').(string) $h->reason), $who($h->changed_by), $tone);
        }

        foreach (BookingEvent::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $e) {
            if (! $full && str_starts_with((string) $e->event_type, 'supplier_')) {
                continue;
            }
            // Shown from their own records below, with amounts and who did them.
            if (in_array($e->event_type, [BookingEvent::TYPE_REFUND_INITIATED, BookingEvent::TYPE_REFUND_COMPLETED, BookingEvent::TYPE_REFUND_FAILED, 'supplier_cost'], true)
                || preg_match('/^supplier_(cost|refund|charge)_settled$/', (string) $e->event_type)) {
                continue;
            }
            $tone = str_contains($e->event_type, 'fail') || str_contains($e->event_type, 'error') ? 'bad' : 'info';
            $add($e->created_at, 'event', $this->label($e->event_type), $e->message, $who($e->actor_user_id), $tone);
        }

        $payments = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->orderBy('id')->get();
        foreach ($payments as $p) {
            $gw = ucfirst((string) $p->gateway ?: 'gateway');
            $add($p->created_at, 'payment', 'Payment started on '.$gw, trim(($p->method ? strtoupper((string) $p->method).' · ' : '').($p->is_live ? 'Live' : 'Test mode')), null, 'info', (float) $p->amount);
            if ($p->status !== PaymentTransaction::STATUS_INITIATED) {
                $secs = $p->updated_at && $p->created_at ? $p->created_at->diffInSeconds($p->updated_at) : null;
                $add($p->updated_at, 'payment', 'Payment '.$this->label($p->status).' on '.$gw,
                    trim(($p->gateway_payment_id ? 'Gateway ref '.$p->gateway_payment_id.' · ' : '').($secs !== null ? 'took '.$this->secs((int) $secs) : '')),
                    null, $p->status === PaymentTransaction::STATUS_SUCCESS ? 'good' : ($p->status === PaymentTransaction::STATUS_FAILED ? 'bad' : 'info'), (float) $p->amount);
            }
        }

        // Wallet refunds show as the refund itself (below); this is what was paid from / returned to the wallet.
        foreach (WalletLedgerEntry::query()->where('reference_id', $booking->id)->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->orderBy('id')->get() as $w) {
            $debit = $w->entry_type === WalletLedgerEntry::DEBIT;
            $title = $w->reference_type === WalletLedgerEntry::REF_REFUND ? 'Refund credited to wallet' : ($debit ? 'Paid from wallet' : 'Wallet payment returned');
            $add($w->created_at, 'wallet', $title, null, $who($w->created_by), $debit ? 'info' : 'good', (float) $w->amount);
        }

        foreach (RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $booking->id)->orderBy('id')->get() as $rf) {
            $to = BookingMoneyNotifier::refundToForStaff($rf);
            $add($rf->created_at, 'refund', 'Refund started to '.$to, trim(($rf->notes ?? '')), $who($rf->initiated_by_user_id), 'warn', (float) $rf->requested_amount);
            if ($rf->status === RefundTransaction::STATUS_COMPLETED) {
                $add($rf->completed_at, 'refund', 'Refund completed to '.$to, $rf->gateway_reference ? 'Reference '.$rf->gateway_reference : null, $who($rf->completed_by_user_id), 'good', (float) $rf->requested_amount);
            } elseif ($rf->status === RefundTransaction::STATUS_FAILED) {
                $add($rf->completed_at, 'refund', 'Refund failed', $rf->failure_reason, $who($rf->completed_by_user_id), 'bad', (float) $rf->requested_amount);
            }
        }

        foreach (BookingAmendment::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $a) {
            $add($a->created_at, 'change', $this->label((string) $a->type), trim(($a->new_travel_date_start ? 'New date '.Carbon::parse($a->new_travel_date_start)->format('d M Y').'. ' : '').($a->fee_amount ? 'Fee '.$a->currency.' '.$a->fee_amount.'.' : '')), $who($a->initiated_by_user_id ?? null), 'info');
        }

        foreach (SupportTicket::query()->withoutGlobalScopes()->where('booking_id', $booking->id)->with('replies')->orderBy('id')->get() as $t) {
            $add($t->created_at, 'ticket', 'Request raised: '.$t->subject, $this->label((string) $t->category).' · status '.$this->label((string) $t->status).($t->assigned_to_user_id ? ' · handled by '.($who($t->assigned_to_user_id)['name'] ?? '') : ' · not assigned yet'), $who($t->raised_by_user_id), 'warn', null, ['ticket_id' => $t->id]);
            foreach ($t->replies as $rp) {
                $add($rp->created_at, 'ticket', 'Reply on request #'.$t->id, mb_strimwidth((string) $rp->message, 0, 160, '…'), $who($rp->user_id), 'info');
            }
            if ($t->resolved_at) {
                $add($t->resolved_at, 'ticket', 'Request #'.$t->id.' resolved', null, $who($t->assigned_to_user_id), 'good');
            }
        }

        foreach (MoneyApproval::query()->where('subject_type', 'booking')->where('subject_id', $booking->id)->orderBy('id')->get() as $m) {
            $add($m->created_at, 'approval', 'Sent for money approval: '.$m->summary, $m->request_note, $who($m->requested_by_user_id), 'warn', (float) $m->amount);
            if ($m->checked_at) {
                $add($m->checked_at, 'approval', 'Money request checked', $m->check_note, $who($m->checked_by_user_id), 'info');
            }
            if ($m->approved_at) {
                $add($m->approved_at, 'approval', 'Money request approved', $m->approval_note, $who($m->approved_by_user_id), 'good');
            }
            if ($m->rejected_at) {
                $add($m->rejected_at, 'approval', 'Money request turned down', $m->rejection_reason, $who($m->rejected_by_user_id), 'bad');
            }
        }

        foreach (InvoiceDocument::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $d) {
            $add($d->issued_at ?? $d->created_at, 'document', ($d->type === 'credit_note' ? 'Credit note ' : 'Invoice ').$d->number, 'GST '.$d->tax_amount, null, 'info', (float) $d->amount);
        }

        if ($full) {
            foreach (SupplierSettlement::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $s) {
                if ($s->settled_at && $s->status === SupplierSettlement::STATUS_SETTLED) {
                    $title = match ($s->kind) { 'refund' => 'Refund received from '.$s->supplier_code, 'charge' => 'Supplier charge: '.$s->supplier_code, default => 'Paid supplier '.$s->supplier_code };
                    $add($s->settled_at, 'supplier_money', $title, trim(($s->reference ? 'Ref '.$s->reference.'. ' : '').(string) $s->notes), $who($s->settled_by_user_id), $s->kind === 'refund' ? 'good' : 'info', (float) $s->effectiveAmount());
                }
            }
        }

        foreach (NotificationLog::query()->where('booking_id', $booking->id)->orderBy('id')->get() as $n) {
            $to = $this->mask((string) $n->recipient, $n->channel);
            $add($n->sent_at ?? $n->created_at, 'message', ucfirst($n->channel).' '.$this->label((string) $n->status).': '.$this->label((string) $n->template_key), 'To '.$to, null, $n->status === NotificationLog::STATUS_FAILED ? 'bad' : 'info');
        }

        $timeline = $items->sortBy([['at', 'asc']])->values()->all();

        return [
            'booking' => $this->summary($booking, $full),
            'milestones' => $this->milestones($booking, $calls, $payments, $full),
            'timeline' => $timeline,
            'accounts' => $full ? $this->accounts->statement($booking) : null,
            'supplier_lines' => $full ? SupplierSettlement::query()->where('booking_id', $booking->id)->orderBy('id')->get()->map(fn ($s) => [
                'id' => $s->id, 'kind' => $s->kind, 'status' => $s->status, 'supplier_code' => $s->supplier_code, 'currency' => $s->currency,
                'expected_amount' => (string) $s->expected_amount, 'settled_amount' => $s->settled_amount !== null ? (string) $s->settled_amount : null,
                'is_estimate' => $s->is_estimate, 'reference' => $s->reference, 'expected_on' => $s->expected_on?->toDateString(),
                'settled_at' => $s->settled_at?->toIso8601String(), 'notes' => $s->notes, 'settled_by' => $who($s->settled_by_user_id),
                'late' => $s->status === SupplierSettlement::STATUS_EXPECTED && $s->kind === 'refund' && $s->expected_on && $s->expected_on->lt(today()),
            ])->all() : [],
            'refunds' => RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $booking->id)->orderBy('id')->get()->map(fn ($rf) => [
                'id' => $rf->id, 'method' => $rf->method, 'status' => $rf->status, 'amount' => (string) $rf->requested_amount, 'currency' => $rf->currency,
                'to' => BookingMoneyNotifier::refundToForStaff($rf), 'reference' => $rf->gateway_reference, 'started_at' => $rf->created_at?->toIso8601String(),
                'completed_at' => $rf->completed_at?->toIso8601String(), 'started_by' => $who($rf->initiated_by_user_id), 'completed_by' => $who($rf->completed_by_user_id),
                'failure_reason' => $rf->failure_reason,
            ])->all(),
        ];
    }

    protected function summary(Booking $b, bool $full): array
    {
        $meta = $b->metadata ?? [];

        return [
            'id' => $b->id,
            'booking_code' => $b->booking_code ?? '#'.$b->id,
            'module' => $b->module,
            'status' => $b->status,
            'channel' => $b->channel,
            'account' => $b->tenant?->name,
            'customer' => ['name' => $b->createdBy?->name, 'email' => $b->contact_email ?: $b->createdBy?->email, 'phone' => $b->contact_phone ?: $b->createdBy?->phone],
            'created_at' => $b->created_at?->toIso8601String(),
            'travel_date_start' => $b->travel_date_start?->toDateString(),
            'travel_date_end' => $b->travel_date_end?->toDateString(),
            'trip' => $meta['package_name'] ?? $meta['product_name'] ?? $meta['hotel_name'] ?? $meta['route_summary'] ?? trim(($meta['origin'] ?? '').(! empty($meta['destination']) ? ' → '.$meta['destination'] : '')) ?: null,
            'total_amount' => (string) $b->total_amount,
            'currency' => $b->currency ?: 'INR',
            'supplier_code' => $full ? $b->supplier_code : null,
            'supplier_refs' => $full ? $this->settlements->supplierRefs($b) : null,
            'ticket_numbers' => array_values((array) ($meta['ticket_numbers'] ?? [])),
            'refundable' => (string) app(\App\Domains\Booking\Services\RefundService::class)->refundableAmount($b),
            'paid_by_gateway' => PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->where('status', PaymentTransaction::STATUS_SUCCESS)->exists(),
        ];
    }

    /** The one-line story: started → supplier → held → paid → ticket → cancelled → refunded. */
    protected function milestones(Booking $b, Collection $calls, Collection $payments, bool $full): array
    {
        $hist = BookingStatusHistory::query()->where('booking_id', $b->id)->orderBy('id')->get();
        $first = fn (array $to) => $hist->first(fn ($h) => in_array($h->to_status, $to, true))?->created_at?->toIso8601String();
        $hold = $calls->firstWhere('action', 'hold');
        $confirm = $calls->where('action', 'confirm')->last();
        $paid = $payments->firstWhere('status', PaymentTransaction::STATUS_SUCCESS);
        $lastPay = $payments->last();
        $walletPaid = WalletLedgerEntry::query()->where('reference_type', WalletLedgerEntry::REF_BOOKING_PAYMENT)->where('reference_id', $b->id)
            ->where('entry_type', WalletLedgerEntry::DEBIT)->orderBy('id')->first();
        $issued = $first([Booking::STATUS_TICKETED]) ?? (in_array($b->module, \App\Domains\Booking\Services\BookingLifecycle::CONFIRM_ONLY_MODULES, true) ? $first([Booking::STATUS_CONFIRMED]) : null);
        $tickets = array_values((array) (($b->metadata ?? [])['ticket_numbers'] ?? []));
        $refund = RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $b->id)->latest('id')->first();

        $m = [];
        $m[] = ['key' => 'started', 'label' => 'Started', 'at' => $b->created_at?->toIso8601String(), 'state' => 'done', 'detail' => null];
        $m[] = ['key' => 'supplier', 'label' => 'Supplier', 'at' => $hold?->started_at?->toIso8601String(),
            'state' => $hold ? ($hold->success ? 'done' : 'failed') : ($b->supplier_booking_ref ? 'done' : 'pending'),
            'detail' => $full ? trim(($b->supplier_code ?: '').($hold ? ' · answered in '.$this->ms($hold->duration_ms) : '').($confirm ? ' · ticketing '.$this->ms($confirm->duration_ms) : '')) : null];
        $m[] = ['key' => 'held', 'label' => 'Booked (held)', 'at' => $first([Booking::STATUS_HELD]), 'state' => $first([Booking::STATUS_HELD]) ? 'done' : 'pending', 'detail' => null];
        $m[] = ['key' => 'paid', 'label' => 'Payment', 'at' => ($paid?->updated_at ?? $walletPaid?->created_at)?->toIso8601String(),
            'state' => ($paid || $walletPaid) ? 'done' : ($lastPay && $lastPay->status === PaymentTransaction::STATUS_FAILED ? 'failed' : 'pending'),
            'detail' => $paid ? ucfirst((string) $paid->gateway).' · '.$this->label($paid->status).($paid->is_live ? '' : ' (test mode)') : ($walletPaid ? 'Wallet' : ($lastPay ? ucfirst((string) $lastPay->gateway).' · '.$this->label($lastPay->status) : null))];
        $m[] = ['key' => 'ticket', 'label' => in_array($b->module, ['flight', 'bus', 'cruise'], true) ? 'Ticket / PNR' : 'Confirmed', 'at' => $issued,
            'state' => $issued ? 'done' : ($b->status === Booking::STATUS_FAILED ? 'failed' : 'pending'),
            'detail' => $tickets ? implode(', ', $tickets) : ($issued ? (string) $b->supplier_booking_ref : null)];
        if ($first([Booking::STATUS_CANCELLED]) || $refund) {
            $m[] = ['key' => 'cancelled', 'label' => 'Cancelled', 'at' => $first([Booking::STATUS_CANCELLED]), 'state' => $first([Booking::STATUS_CANCELLED]) ? 'done' : 'skipped', 'detail' => null];
            $m[] = ['key' => 'refund', 'label' => 'Refund', 'at' => ($refund?->completed_at ?? $refund?->created_at)?->toIso8601String(),
                'state' => match ($refund?->status) { RefundTransaction::STATUS_COMPLETED => 'done', RefundTransaction::STATUS_FAILED => 'failed', RefundTransaction::STATUS_PROCESSING => 'active', default => 'pending' },
                'detail' => $refund ? $refund->currency.' '.$refund->requested_amount.' to '.BookingMoneyNotifier::refundToForStaff($refund) : 'Not started'];
        }

        return $m;
    }

    /** @return string[] every supplier reference this booking has had */
    public function refs(Booking $b): array
    {
        $refs = collect($b->metadata['leg_supplier_refs'] ?? [])->pluck('supplier_booking_ref');
        $refs->push($b->supplier_booking_ref);
        foreach (BookingAmendment::query()->where('booking_id', $b->id)->get(['previous_supplier_booking_ref', 'new_supplier_booking_ref']) as $a) {
            $refs->push($a->previous_supplier_booking_ref, $a->new_supplier_booking_ref);
        }

        return $refs->filter()->map(fn ($r) => (string) $r)->unique()->values()->all();
    }

    protected function label(string $code): string
    {
        return ucfirst(str_replace('_', ' ', $code));
    }

    protected function ms(int $ms): string
    {
        return $ms >= 1000 ? number_format($ms / 1000, 1).' s' : $ms.' ms';
    }

    protected function secs(int $s): string
    {
        return $s >= 120 ? intdiv($s, 60).' min' : $s.' s';
    }

    protected function mask(string $to, string $channel): string
    {
        if ($channel === 'email' && str_contains($to, '@')) {
            [$u, $d] = explode('@', $to, 2);

            return mb_substr($u, 0, 2).'***@'.$d;
        }

        return strlen($to) > 4 ? str_repeat('•', max(0, strlen($to) - 4)).substr($to, -4) : $to;
    }
}
