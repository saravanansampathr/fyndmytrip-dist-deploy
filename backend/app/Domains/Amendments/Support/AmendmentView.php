<?php

namespace App\Domains\Amendments\Support;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Models\AmendmentNote;
use App\Domains\Amendments\Services\AmendmentMoneyService;
use App\Domains\Amendments\Services\AmendmentSettings;
use App\Domains\Amendments\Services\SupplierAmendmentService;
use App\Domains\Booking\Models\Booking;

/**
 * What the screens get for an amendment. The customer view leaves out
 * supplier figures, our fee split, internal notes and staff names other
 * than "FyndMyTrip team"; the staff view has everything.
 */
final class AmendmentView
{
    public static function customer(Amendment $a, bool $withNotes = false): array
    {
        $b = $a->booking;
        $out = [
            'reference' => $a->reference, 'type' => $a->type, 'type_label' => AmendmentTypes::label($a->type),
            'status' => $a->status, 'status_label' => Amendment::STATUS_LABELS[$a->status] ?? $a->status, 'is_open' => $a->isOpen(),
            'booking_id' => $a->booking_id, 'booking_code' => $b?->booking_code, 'module' => $b?->module,
            'travellers' => self::travellers($a), 'legs' => self::legs($a), 'details' => self::publicDetails($a), 'reason' => $a->reason,
            'currency' => $a->currency,
            'quote' => in_array($a->status, [Amendment::STATUS_AWAITING_CUSTOMER, Amendment::STATUS_ACCEPTED, Amendment::STATUS_PROCESSING, Amendment::STATUS_COMPLETED, Amendment::STATUS_DECLINED], true) ? [
                'you_pay' => (string) ($a->customer_pays ?? '0.00'), 'you_get_back' => (string) ($a->customer_refund ?? '0.00'),
                'airline_or_supplier_charges' => (string) ($a->supplier_charges ?? '0.00'),
                'our_fee' => (string) ($a->our_fee ?? '0.00'), 'gst_on_fee' => (string) ($a->our_fee_gst ?? '0.00'),
                'note' => $a->quote_note, 'valid_until' => $a->quote_expires_at?->toIso8601String(),
            ] : null,
            'can_decide' => $a->status === Amendment::STATUS_AWAITING_CUSTOMER,
            'can_withdraw' => in_array($a->status, [Amendment::STATUS_REQUESTED, Amendment::STATUS_WITH_SUPPLIER, Amendment::STATUS_QUOTE_READY, Amendment::STATUS_AWAITING_CUSTOMER], true),
            'closed_reason' => in_array($a->status, [Amendment::STATUS_REJECTED, Amendment::STATUS_DECLINED], true) ? $a->closed_reason : null,
            'debit_note' => $a->debit_note_id ? true : false, 'credit_note' => $a->credit_note_id ? true : false,
            'asked_at' => $a->created_at?->toIso8601String(), 'updated_at' => $a->updated_at?->toIso8601String(), 'completed_at' => $a->completed_at?->toIso8601String(),
        ];
        if ($withNotes) {
            $out['messages'] = $a->notes()->where('visibility', AmendmentNote::VISIBLE_CUSTOMER)->with('user:id,name,role')->get()->map(fn ($n) => [
                'at' => $n->created_at?->toIso8601String(), 'kind' => $n->kind, 'body' => $n->body,
                'by' => $n->user ? ($n->user->isPlatformStaff() ? 'FyndMyTrip team' : $n->user->name) : 'FyndMyTrip',
            ])->values()->all();
        }

        return $out;
    }

    public static function staff(Amendment $a, bool $full = false): array
    {
        $b = $a->booking;
        $out = self::customer($a) + [];
        $out += [
            'id' => $a->id, 'source' => $a->source, 'tenant_id' => $a->tenant_id,
            'booking_status' => $b?->status, 'travel_date' => $b?->travel_date_start?->toDateString(), 'booking_total' => $b ? (string) $b->total_amount : null,
            'channel' => $b?->channel, 'supplier_code' => $a->supplier_code, 'supplier_channel' => $a->supplier_channel, 'supplier_ref' => $a->supplier_ref,
            'supplier_sent_at' => $a->supplier_sent_at?->toIso8601String(), 'supplier_chase_count' => (int) $a->supplier_chase_count,
            'supplier_replied_at' => $a->supplier_replied_at?->toIso8601String(), 'escalated_at' => $a->escalated_at?->toIso8601String(),
            'requested_by' => $a->requestedBy ? ['id' => $a->requestedBy->id, 'name' => $a->requestedBy->name, 'role' => $a->requestedBy->role] : null,
            'assigned_to' => $a->assignedTo ? ['id' => $a->assignedTo->id, 'name' => $a->assignedTo->name] : null,
            'money' => [
                'supplier_charges' => $a->supplier_charges !== null ? (string) $a->supplier_charges : null,
                'supplier_refund' => $a->supplier_refund !== null ? (string) $a->supplier_refund : null,
                'our_fee' => $a->our_fee !== null ? (string) $a->our_fee : null, 'our_fee_gst' => $a->our_fee_gst !== null ? (string) $a->our_fee_gst : null,
                'customer_pays' => $a->customer_pays !== null ? (string) $a->customer_pays : null, 'customer_refund' => $a->customer_refund !== null ? (string) $a->customer_refund : null,
                'charge_method' => $a->charge_method, 'charge_reference' => $a->charge_reference,
                'refund_transaction_id' => $a->refund_transaction_id, 'debit_note_id' => $a->debit_note_id, 'credit_note_id' => $a->credit_note_id,
            ],
            'customer_decision' => $a->customer_decision, 'customer_decided_at' => $a->customer_decided_at?->toIso8601String(),
            'passenger_cancellation_id' => $a->passenger_cancellation_id, 'closed_reason' => $a->closed_reason,
            'waiting_hours' => $a->isOpen() ? round($a->created_at->diffInMinutes(now()) / 60, 1) : null,
        ];
        if ($full) {
            $money = app(AmendmentMoneyService::class);
            $out['refund_cap'] = (string) $money->refundCap($a);
            $out['booked_share'] = $money->bookedShare($a);
            $out['scope'] = in_array($a->type, [AmendmentTypes::CANCELLATION, AmendmentTypes::VOID, AmendmentTypes::FULL_REFUND], true) ? AmendmentMoneyService::scopeOf($a) : null;
            $out['paid_from_wallet'] = $b ? (bool) $money->payingWallet($b) : false;
            $out['supplier_api'] = app(SupplierAmendmentService::class)->apiTypeFor($a);
            $out['supplier_email'] = app(AmendmentSettings::class)->supplierEmail($a->supplier_code);
            $out['all_details'] = $a->details;
            $out['notes'] = $a->notes()->with('user:id,name')->get()->map(fn ($n) => [
                'id' => $n->id, 'at' => $n->created_at?->toIso8601String(), 'kind' => $n->kind, 'visibility' => $n->visibility, 'body' => $n->body, 'by' => $n->user?->name,
            ])->values()->all();
            $out['other_open'] = Amendment::query()->where('booking_id', $a->booking_id)->where('id', '!=', $a->id)->whereIn('status', Amendment::OPEN)
                ->get(['reference', 'type', 'status'])->map(fn ($o) => ['reference' => $o->reference, 'type_label' => AmendmentTypes::label($o->type), 'status' => $o->status])->all();
        }

        return $out;
    }

    /** What the request screen needs for one booking: the change types, travellers and journeys. */
    public static function options(Booking $b, bool $staff, bool $holdsAllowed): array
    {
        $journeys = app(SupplierAmendmentService::class)->journeys($b->segments()->get());

        return [
            'types' => AmendmentTypes::forBooking($b, $staff, $holdsAllowed),
            'travellers' => $b->passengers()->orderBy('id')->get()->map(fn ($p) => [
                'id' => $p->id, 'name' => trim(($p->title ? $p->title.' ' : '').($p->first_name ?: $p->name).' '.$p->last_name), 'first_name' => $p->first_name, 'last_name' => $p->last_name,
                'type' => $p->passenger_type, 'cancelled' => $p->cancelled_at !== null, 'busy' => $p->cancellation_id !== null && $p->cancelled_at === null,
            ])->values()->all(),
            'journeys' => $journeys->map(fn ($legs) => [
                'segment_ids' => $legs->pluck('id')->values()->all(),
                'label' => $legs->first()->origin.' to '.$legs->last()->destination.($legs->first()->departure_at ? ', '.$legs->first()->departure_at->format('d M Y') : ''),
            ])->values()->all(),
        ];
    }

    public static function travellers(Amendment $a): array
    {
        return $a->passengers()->map(fn ($p) => trim(($p->first_name ?: $p->name).' '.$p->last_name))->values()->all();
    }

    public static function legs(Amendment $a): array
    {
        return $a->segments()->map(fn ($s) => $s->origin.'-'.$s->destination.($s->departure_at ? ' '.$s->departure_at->format('d M') : ''))->values()->all();
    }

    protected static function publicDetails(Amendment $a): array
    {
        $d = (array) $a->details;
        unset($d['supplier_status'], $d['quote_expired_noted']);

        return $d;
    }
}
