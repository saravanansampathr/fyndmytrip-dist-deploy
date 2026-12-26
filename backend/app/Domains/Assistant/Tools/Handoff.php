<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Support\Models\SupportTicket;
use Illuminate\Support\Str;

/**
 * Passes a conversation to the team. With a booking the customer proved is
 * theirs, it becomes a support ticket on that booking (Support desk);
 * otherwise a lead (CRM → Leads, source "AI assistant"). The bot never acts
 * on money itself: cancellations, refunds, changes and payments always end
 * here for a person to handle.
 */
class Handoff
{
    public const REASONS = [
        'cancel' => 'Cancellation request',
        'refund' => 'Refund question',
        'change' => 'Change request (date, name or other)',
        'payment' => 'Payment problem',
        'wallet' => 'Wallet or credit question',
        'human' => 'Asked to talk to a person',
        'visa' => 'Visa enquiry',
        'other' => 'Assistant could not help',
    ];

    /** @return array{type: string, ref: string} */
    public function create(AssistantConversation $c, string $reason, array $contact = []): array
    {
        $reason = array_key_exists($reason, self::REASONS) ? $reason : 'other';
        $transcript = $c->messages()->getQuery()->orderByDesc('id')->limit(10)->get(['role', 'text'])->reverse()
            ->map(fn ($m) => ucfirst($m->role).': '.Str::limit($m->text, 400))->implode("\n");

        $booking = $c->verified_booking_id ? Booking::withoutTenantScope()->find($c->verified_booking_id) : null;
        if ($booking) {
            $ticket = SupportTicket::query()->create([
                'tenant_id' => $booking->tenant_id,
                'booking_id' => $booking->id,
                'category' => $reason === 'change' ? SupportTicket::CATEGORY_DATE_CHANGE : SupportTicket::CATEGORY_OTHER,
                'subject' => Str::limit('Assistant ('.$c->channel.'): '.self::REASONS[$reason], 188, ''),
                'description' => "Raised by the travel assistant for the customer (booking verified by email or mobile).\nChannel: {$c->channel}\n\nLast messages:\n".$transcript,
                'status' => SupportTicket::STATUS_OPEN,
                'priority' => in_array($reason, ['refund', 'payment', 'cancel'], true) ? 'high' : 'normal',
                'raised_by_user_id' => $booking->created_by_user_id,
            ]);
            $c->update(['status' => AssistantConversation::STATUS_HANDOFF, 'handoff_reason' => $reason, 'support_ticket_id' => $ticket->id]);

            return ['type' => 'ticket', 'ref' => (string) $ticket->id, 'code' => $booking->booking_code];
        }

        $lead = Lead::query()->create([
            'tenant_id' => $c->tenant_id,
            'source' => Lead::SOURCE_ASSISTANT,
            'subject' => Str::limit(self::REASONS[$reason].' ('.$c->channel.')', 188, ''),
            'subject_ref' => $c->uuid,
            'name' => Str::limit(trim((string) ($contact['name'] ?? '')) ?: 'Assistant visitor', 188, ''),
            'email' => Str::lower(trim((string) ($contact['email'] ?? ''))),
            'phone' => isset($contact['phone']) ? Str::limit((string) $contact['phone'], 30, '') : null,
            'marketing_consent' => false,
            'user_id' => $c->user_id,
            'ip' => $c->ip,
        ]);
        $c->update(['status' => AssistantConversation::STATUS_HANDOFF, 'handoff_reason' => $reason, 'lead_id' => $lead->id]);

        return ['type' => 'lead', 'ref' => 'L'.$lead->id];
    }

    /** Name, mobile and email from free text ("Ravi, 98765 43210"). */
    public function parseContact(string $text): array
    {
        $out = [];
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $m)) {
            $out['email'] = $m[0];
            $text = str_replace($m[0], ' ', $text);
        }
        if (preg_match('/(?:\+?91[\s-]?|0)?([6-9]\d{4}[\s-]?\d{5})\b/', $text, $m)) {
            $out['phone'] = '+91'.preg_replace('/\D/', '', $m[1]);
            $text = str_replace($m[0], ' ', $text);
        }
        $name = trim(preg_replace('/\b(my name is|name|i am|this is|mobile|phone|email|number|is|and|call me on|contact)\b|[^\p{L}\s.]/iu', ' ', $text) ?? '');
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name !== '' && mb_strlen($name) <= 60 && str_word_count($name) <= 4) {
            $out['name'] = ucwords($name);
        }

        return $out;
    }
}
