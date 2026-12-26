<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Everything that ever happened with the person or agent in a chat, newest
 * first, for the inbox side panel: bookings and their steps, enquiries,
 * support tickets and the WhatsApp chat itself (first message, hand-overs).
 *
 * For an agent it covers the agent company's bookings; for a traveller the
 * bookings made by their account or with their mobile number.
 */
class ContactTimeline
{
    public const LIMIT = 80;

    /** @return array{contact: array, summary: array, items: array<int, array{at: ?string, kind: string, title: string, detail: ?string, booking_id: ?int}>} */
    public function for(WhatsAppConversation $conv): array
    {
        $user = $conv->user_id ? User::query()->find($conv->user_id) : null;
        $bookings = $this->bookings($conv)->orderByDesc('id')->limit(40)->get();
        $items = [];

        foreach ($bookings as $b) {
            $items[] = [
                'at' => $b->created_at?->toIso8601String(), 'kind' => 'booking',
                'title' => trim($b->booking_code.' · '.ucfirst((string) $b->module).' · '.str_replace('_', ' ', (string) $b->status)),
                'detail' => trim(($b->currency ?? '').' '.number_format((float) $b->total_amount, 2).($b->travel_date_start ? ' · travel '.$b->travel_date_start->format('d M Y') : '')),
                'booking_id' => $b->id,
            ];
        }
        if ($bookings->isNotEmpty()) {
            $events = BookingEvent::query()->whereIn('booking_id', $bookings->pluck('id'))->orderByDesc('created_at')->limit(40)->get();
            foreach ($events as $e) {
                $items[] = ['at' => $e->created_at?->toIso8601String(), 'kind' => 'booking_step', 'title' => str_replace('_', ' ', (string) $e->event_type), 'detail' => Str::limit((string) $e->message, 160), 'booking_id' => $e->booking_id];
            }
        }

        $tenants = app(ContactLinker::class)->tenantsUnder($conv->tenant_id);
        $limit = fn ($q) => $q->when($tenants !== null, fn ($w) => $w->whereIn('tenant_id', $tenants ?: [0]));
        $leads = Lead::query()->tap($limit)->where(fn ($q) => $q->where('subject_ref', 'wa:'.$conv->id)
            ->when($conv->user_id, fn ($qq) => $qq->orWhere('user_id', $conv->user_id))
            ->orWhereRaw(PhoneNumber::digitsSql('phone').' like ?', ['%'.PhoneNumber::tail($conv->wa_id)]))
            ->orderByDesc('id')->limit(20)->get()->filter(fn ($l) => $l->user_id === $conv->user_id && $conv->user_id || PhoneNumber::same((string) $l->phone, $conv->wa_id) || $l->subject_ref === 'wa:'.$conv->id);
        foreach ($leads as $l) {
            $items[] = ['at' => $l->created_at?->toIso8601String(), 'kind' => 'enquiry', 'title' => 'Enquiry ENQ-'.$l->id.' ('.$l->source.')', 'detail' => Str::limit((string) $l->subject, 160), 'booking_id' => null];
        }

        if ($conv->user_id) {
            foreach (SupportTicket::query()->tap($limit)->where('raised_by_user_id', $conv->user_id)->orderByDesc('id')->limit(15)->get() as $t) {
                $items[] = ['at' => $t->created_at?->toIso8601String(), 'kind' => 'ticket', 'title' => 'Support ticket #'.$t->id.' · '.$t->status, 'detail' => Str::limit((string) $t->subject, 160), 'booking_id' => $t->booking_id];
            }
        }

        $first = $conv->messages()->orderBy('id')->first();
        if ($first) {
            $items[] = ['at' => ($first->sent_at ?? $first->created_at)?->toIso8601String(), 'kind' => 'whatsapp', 'title' => 'First WhatsApp message', 'detail' => Str::limit((string) $first->body, 120), 'booking_id' => null];
        }
        foreach ($conv->messages()->where('event', 'bot_note')->orderByDesc('id')->limit(10)->get() as $note) {
            $items[] = ['at' => $note->created_at?->toIso8601String(), 'kind' => 'handover', 'title' => 'Passed to an agent', 'detail' => Str::limit((string) $note->body, 160), 'booking_id' => null];
        }

        usort($items, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return [
            'contact' => [
                'type' => $conv->contact_type,
                'name' => $user?->name ?? $conv->profile_name,
                'user_id' => $user?->id,
                'role' => $user?->role,
                'is_guest' => (bool) ($user?->is_guest),
                'agent_tenant_id' => $conv->agent_tenant_id,
                'agent_company' => $conv->agent_tenant_id ? \App\Domains\Tenancy\Models\Tenant::query()->whereKey($conv->agent_tenant_id)->value('name') : null,
                'customer_since' => $user?->created_at?->toDateString(),
                // Last 10 digits, as the CRM's bookings search matches numbers typed in any format.
                'search_phone' => substr(preg_replace('/\D/', '', (string) $conv->wa_id), -10) ?: null,
            ],
            'summary' => [
                'bookings' => $this->bookings($conv)->count(),
                'spent' => (float) $this->bookings($conv)->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED])->sum('total_amount'),
                'messages' => $conv->messages()->where('type', '!=', 'note')->count(),
                'enquiries' => $leads->count(),
            ],
            'items' => array_slice($items, 0, self::LIMIT),
        ];
    }

    protected function bookings(WhatsAppConversation $conv)
    {
        // Only bookings of this business and the companies under it: a partner never sees another partner's.
        $tenants = app(ContactLinker::class)->tenantsUnder($conv->tenant_id);
        $q = Booking::withoutTenantScope()->when($tenants !== null, fn ($w) => $w->whereIn('tenant_id', $tenants ?: [0]));
        if ($conv->contact_type === WhatsAppConversation::CONTACT_AGENT && $conv->agent_tenant_id) {
            return $q->where('tenant_id', $conv->agent_tenant_id);
        }

        return $q->where(function ($w) use ($conv) {
            $w->where(PhoneNumber::matchesColumn('contact_phone', $conv->wa_id, 'created_by_user_id'));
            if ($conv->user_id) {
                $w->orWhere('created_by_user_id', $conv->user_id);
            }
        });
    }
}
