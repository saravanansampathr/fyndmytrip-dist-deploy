<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantHierarchyClosure;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The automatic first reply on WhatsApp. It answers the common questions
 * itself (my bookings, booking status, refund status) and hands anything
 * else to a person in the inbox. It never changes a booking: change,
 * cancel and refund requests always go to an agent with the booking linked.
 *
 * Bookings are only shown to the number they were booked with: the
 * booking's contact mobile must be this WhatsApp number (WhatsApp itself
 * proves the customer owns that number).
 */
class WhatsAppBot
{
    public const STATE_BOOKING_CODE = 'awaiting_booking_code';
    public const STATE_CHANGE = 'awaiting_change_details';
    public const STATE_TRIP_SERVICE = 'awaiting_trip_service';
    public const STATE_TRIP_DETAILS = 'awaiting_trip_details';

    public const MENU = [
        'MENU_BOOKINGS' => ['My bookings', 'Status of my recent bookings'],
        'MENU_NEW_TRIP' => ['Plan a new trip', 'Flights, hotels, holidays, visa, insurance'],
        'MENU_CHANGE' => ['Change or cancel', 'Change dates or cancel a booking'],
        'MENU_REFUND' => ['Refund status', 'Where is my refund?'],
        'MENU_WEBSITE' => ['Book online', 'Search and book on our website'],
        'MENU_AGENT' => ['Talk to an agent', 'Chat with a travel expert'],
    ];

    public const SERVICES = [
        'TRIP_FLIGHT' => ['Flights'], 'TRIP_HOTEL' => ['Hotels'], 'TRIP_HOLIDAY' => ['Holiday package'],
        'TRIP_VISA' => ['Visa'], 'TRIP_INSURANCE' => ['Travel insurance'], 'TRIP_BUS' => ['Bus'],
        'TRIP_CAB' => ['Cab'], 'TRIP_CRUISE' => ['Cruise'], 'TRIP_ACTIVITY' => ['Activities and tours'],
        'TRIP_OTHER' => ['Something else'],
    ];

    public function __construct(protected Conversations $conversations, protected TeamRouter $teams)
    {
    }

    /** Reply to one customer message. Errors are logged, never thrown (the webhook must answer 200). */
    public function handle(WhatsAppConversation $conv, WhatsAppMessage $in, array $input): void
    {
        try {
            if (! $this->allowed($conv)) {
                return;
            }
            $this->route($conv, $input);
        } catch (Throwable $e) {
            Log::warning("WhatsApp bot reply for conversation {$conv->id} failed: ".$e->getMessage());
        }
    }

    /** @param array{text: string, id: ?string, payload: ?string} $input */
    protected function route(WhatsAppConversation $conv, array $input): void
    {
        $text = trim($input['text']);
        $lower = Str::lower($text);
        $choice = $input['id'] ?? null;          // list / button reply id
        $payload = $input['payload'] ?? null;    // template quick-reply payload

        // Offers on/off work whatever else is going on, even after an agent took over.
        if ($payload === 'STOP' || in_array($lower, ['stop', 'unsubscribe', 'stop offers'], true)) {
            $conv->forceFill(['opted_out_at' => now(), 'marketing_opt_in_at' => null])->save();
            $this->say($conv, 'Done. You will not get offers from us on WhatsApp any more. Messages about your bookings will still come here. Reply START to get offers again.', 'bot_opt_out');

            return;
        }
        if (in_array($lower, ['start', 'subscribe'], true)) {
            $conv->forceFill(['opted_out_at' => null, 'marketing_opt_in_at' => now()])->save();
            $this->say($conv, 'Thank you! You will now get our travel offers on WhatsApp. Reply STOP any time to stop them.', 'bot_opt_in');

            return;
        }

        // "Get my ticket here" on a booking message works even while an agent has the chat.
        if ($payload !== null && str_starts_with($payload, 'TICKET')) {
            $code = $this->bookingCodeIn(substr($payload, 7)) ?? '';
            $booking = $code !== '' ? $this->bookingsQuery($conv)->where('booking_code', $code)->first() : null;
            $this->sendTicket($conv, $booking && $this->belongsToNumber($booking, $conv) ? $booking : null);

            return;
        }

        if (! $conv->bot_active) {
            return; // an agent is handling this chat
        }

        if ($payload === 'HANDOVER' || $payload === 'CONTINUE' || $choice === 'MENU_AGENT'
            || (str_word_count($lower) <= 10 && preg_match('/\b(agent|human|person|call me|talk to|executive|expert|support)\b/', $lower))) {
            $this->handover($conv, 'Customer asked for a person.');

            return;
        }

        // "Pay" for a held booking: a secure link to the gateway's page, never card details in the chat.
        if (str_word_count($lower) <= 12 && preg_match('/\b(pay|payment|pay now|payment link)\b/', $lower)) {
            $held = $this->bookingsQuery($conv)->where('status', Booking::STATUS_HELD)->orderByDesc('id')->limit(5)->get()
                ->filter(fn ($b) => $this->belongsToNumber($b, $conv));
            $code = $this->bookingCodeIn($text);
            $booking = $code ? $held->first(fn ($b) => $b->booking_code === $code) : ($held->count() === 1 ? $held->first() : null);
            if ($booking) {
                app(PayLinks::class)->send($conv, $booking);

                return;
            }
            if ($held->count() > 1) {
                $this->say($conv, "You have more than one booking waiting for payment:\n".$held->map(fn ($b) => '- '.$this->summary($b))->implode("\n")."\n\nReply PAY and the booking ID (for example PAY {$held->first()->booking_code}) and we will send the secure payment page. ".PayLinks::SAFETY, 'bot_pay_choose');

                return;
            }
        }

        switch ($choice) {
            case 'MENU_BOOKINGS':
                $this->listBookings($conv);

                return;
            case 'MENU_NEW_TRIP':
                $conv->forceFill(['bot_state' => self::STATE_TRIP_SERVICE])->save();
                $this->conversations->sendList($conv, 'What would you like to book?', 'Choose', self::SERVICES, 'bot_trip_service');

                return;
            case 'MENU_CHANGE':
                $conv->forceFill(['bot_state' => self::STATE_CHANGE])->save();
                $this->say($conv, 'Please send your booking ID (for example FMTFL27011201) and what you would like to change or cancel. A travel expert will take it from there.', 'bot_change');

                return;
            case 'MENU_REFUND':
                $this->refundStatus($conv);

                return;
            case 'MENU_TICKET':
                $booking = $conv->booking_id ? $this->bookingsQuery($conv)->whereKey($conv->booking_id)->first() : null;
                $this->sendTicket($conv, $booking && $this->belongsToNumber($booking, $conv) ? $booking : null);

                return;
            case 'MENU_WEBSITE':
                $this->say($conv, 'You can search and book flights, hotels, buses, holidays and visas here: '.$this->site($conv)."\n\nReply MENU to see the options again.", 'bot_website');

                return;
        }

        if ($choice && isset(self::SERVICES[$choice])) {
            $conv->forceFill(['bot_state' => self::STATE_TRIP_DETAILS.':'.$choice])->save();
            $this->say($conv, 'Great. Please tell us where and when, how many travellers, and anything else we should know. For example: "Chennai to Dubai, 12 to 18 January, 2 adults".', 'bot_trip_details');

            return;
        }

        $state = (string) $conv->bot_state;

        if (str_starts_with($state, self::STATE_TRIP_DETAILS) && $text !== '' && ! $this->isGreeting($lower)) {
            $service = self::SERVICES[substr($state, strlen(self::STATE_TRIP_DETAILS) + 1)][0] ?? 'Trip';
            $lead = $this->recordLead($conv, $service, $text);
            $this->handover($conv, "New {$service} enquiry: ".Str::limit($text, 300), 'Thank you! Your enquiry reference is ENQ-'.$lead->id.'. A travel expert will message you here shortly with options.');

            return;
        }

        if ($state === self::STATE_CHANGE && $text !== '' && ! $this->isGreeting($lower)) {
            $booking = $this->findBookingInText($conv, $text);
            if ($booking) {
                $conv->forceFill(['booking_id' => $booking->id])->save();
            }
            $this->handover($conv, 'Change or cancel request'.($booking ? " for {$booking->booking_code}" : '').': '.Str::limit($text, 300),
                'Thank you. We have passed your request'.($booking ? " for {$booking->booking_code}" : '').' to a travel expert, who will reply here with the options and any charges before anything is changed.');

            return;
        }

        if ($code = $this->bookingCodeIn($text)) {
            $this->bookingDetails($conv, $code);

            return;
        }

        if ($state === self::STATE_BOOKING_CODE && $text !== '' && ! $this->isGreeting($lower)) {
            $this->say($conv, "We couldn't find a booking ID in that message. It looks like FMTFL27011201 and is in your confirmation email. Reply AGENT to chat with a person.", 'bot_no_code');

            return;
        }

        // A question in the customer's own words: the travel assistant answers
        // it when it is switched on for WhatsApp (Admin → Travel assistant).
        if ($text !== '' && ! $this->isGreeting($lower) && $lower !== 'menu' && $this->tryAssistant($conv, $text)) {
            return;
        }

        // A greeting, MENU, the first message in a while, or anything the bot
        // doesn't understand right after showing the menu.
        $menuShownRecently = $conv->messages()->where('event', 'bot_menu')->where('created_at', '>', now()->subMinutes(10))->exists();
        if ($text !== '' && $menuShownRecently && ! $this->isGreeting($lower) && $lower !== 'menu') {
            $this->handover($conv, 'Message the menu did not cover: '.Str::limit($text, 300));

            return;
        }

        $this->menu($conv);
    }

    /**
     * The travel assistant (docs/assistant), when it is installed and switched
     * on for WhatsApp. Returns false when it isn't, so the menu answers.
     */
    protected function tryAssistant(WhatsAppConversation $conv, string $text): bool
    {
        $engine = 'App\\Domains\\Assistant\\Services\\AssistantEngine';
        $finder = 'App\\Domains\\Assistant\\Services\\ConversationFinder';
        if (! class_exists($engine) || ! class_exists($finder)) {
            return false;
        }
        $settings = app(\App\Domains\Settings\Services\SettingsService::class);
        if (! $settings->value('assistant', 'enabled', false) || empty(((array) $settings->value('assistant', 'channels', []))['whatsapp'])) {
            return false;
        }
        $site = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;
        $chat = app($finder)->forExternal('whatsapp', $conv->wa_id, $site);
        $out = app($engine)->handle($chat, $text, ['site' => $site, 'contact' => ['phone' => '+'.$conv->wa_id]]);

        $reply = trim((string) ($out['reply'] ?? ''));
        foreach ((array) ($out['actions'] ?? []) as $a) {
            if (! empty($a['url']) && str_starts_with((string) $a['url'], 'https://')) {
                $reply .= "\n".Str::limit((string) ($a['label'] ?? 'Open'), 40).': '.$a['url'];
            }
        }
        if (! empty($out['handoff'])) {
            $this->handover($conv, 'The travel assistant passed this chat on: '.Str::limit($text, 300), $reply !== '' ? $reply : null);

            return true;
        }
        if ($reply === '') {
            return false;
        }
        $this->say($conv, $reply."\n\nReply MENU for options, or AGENT to chat with a person.", 'bot_assistant');

        return true;
    }

    public function menu(WhatsAppConversation $conv): void
    {
        $conv->forceFill(['bot_state' => null])->save();
        $brand = $this->brand($conv)['brand_name'];
        $name = $conv->profile_name ? ' '.Str::limit($conv->profile_name, 40, '') : '';
        $this->conversations->sendList($conv, "Hi{$name}, welcome to {$brand}! How can we help you today?", 'Menu', self::MENU, 'bot_menu');
    }

    public function handover(WhatsAppConversation $conv, string $note, ?string $reply = null): void
    {
        $conv->forceFill([
            'bot_active' => false,
            'bot_state' => null,
            'status' => WhatsAppConversation::STATUS_WAITING_AGENT,
        ])->save();
        $this->say($conv, $reply ?? (string) config('whatsapp.bot.handover_text'), 'bot_handover');
        $this->teams->assign($conv);
        // A note for the agents, shown in the chat but never sent to the customer.
        $conv->messages()->create([
            'tenant_id' => $conv->tenant_id, 'direction' => WhatsAppMessage::OUT, 'type' => 'note',
            'body' => $note, 'event' => 'bot_note', 'status' => 'note',
        ]);
    }

    protected function listBookings(WhatsAppConversation $conv): void
    {
        $bookings = $this->bookingsQuery($conv)->orderByDesc('id')->limit(15)->get()
            ->filter(fn ($b) => $this->belongsToNumber($b, $conv))->take(5);
        if ($bookings->isEmpty()) {
            $this->say($conv, 'We could not find bookings made with this WhatsApp number. If you booked with another mobile number, send the booking ID (for example FMTFL27011201) and a travel expert will help. Reply AGENT to chat with a person.', 'bot_no_bookings');
            $conv->forceFill(['bot_state' => self::STATE_BOOKING_CODE])->save();

            return;
        }
        $lines = $bookings->map(fn (Booking $b) => '• '.$this->summary($b))->implode("\n");
        $conv->forceFill(['bot_state' => self::STATE_BOOKING_CODE])->save();
        $this->say($conv, "Your recent bookings:\n\n{$lines}\n\nSend a booking ID for details, or reply AGENT to chat with a person.", 'bot_bookings');
    }

    protected function bookingDetails(WhatsAppConversation $conv, string $code): void
    {
        $booking = $this->bookingsQuery($conv)->where(fn ($q) => $q->where('booking_code', $code)->orWhere('booking_reference', $code))->first();
        if (! $booking || ! $this->belongsToNumber($booking, $conv)) {
            // Same answer whether the booking exists or not: no way to probe other people's bookings.
            $this->say($conv, "We couldn't find {$code} for this WhatsApp number. For your privacy we only share bookings made with this number. Reply AGENT and a travel expert will help.", 'bot_not_found');

            return;
        }
        $conv->forceFill(['booking_id' => $booking->id, 'bot_state' => null])->save();
        $vars = app(NotificationService::class)->bookingVars($booking);
        $text = $this->summary($booking)
            .($vars['ticket_numbers'] && $vars['ticket_numbers'] !== $booking->booking_code ? "\nReference: {$vars['ticket_numbers']}" : '')
            ."\nAmount: {$vars['amount']}\n\nTickets, vouchers and invoices are in My Trips: {$vars['manage_url']}";
        $buttons = isset(\App\Domains\Booking\Services\BookingTicketPdf::DOCUMENTS[$booking->module]) && ! $booking->isAwaitingPayment()
            ? ['MENU_TICKET' => 'Get my ticket', 'MENU_CHANGE' => 'Change or cancel', 'MENU_AGENT' => 'Talk to an agent']
            : ['MENU_CHANGE' => 'Change or cancel', 'MENU_AGENT' => 'Talk to an agent'];
        $this->conversations->sendButtons($conv, $text, $buttons, 'bot_booking');
    }

    /**
     * The booking's ticket, voucher or policy as a PDF in the chat (the same
     * file as in My Trips). Only for a booking made with this number.
     */
    public function sendTicket(WhatsAppConversation $conv, ?Booking $booking): void
    {
        if (! $booking) {
            $this->say($conv, 'We could not find that booking for this WhatsApp number. For your privacy we only send tickets for bookings made with this number. Reply AGENT and a travel expert will help.', 'bot_ticket_not_found');

            return;
        }
        $pdf = app(\App\Domains\Booking\Services\BookingTicketPdf::class)->forBooking($booking);
        if (! $pdf) {
            $vars = app(NotificationService::class)->bookingVars($booking);
            $this->say($conv, "The document for {$booking->booking_code} is not ready to send here yet. You can find it in My Trips: {$vars['manage_url']}\n\nReply AGENT if you need help.", 'bot_ticket_not_ready');

            return;
        }
        $this->conversations->sendDocument($conv, $pdf['data'], $pdf['mime'], $pdf['name'], 'Your document for booking '.$booking->booking_code.'.', 'bot_ticket', $booking->id);
    }

    protected function refundStatus(WhatsAppConversation $conv): void
    {
        $bookings = $this->bookingsQuery($conv)
            ->whereIn('status', [Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED, Booking::STATUS_CANCELLED])
            ->orderByDesc('id')->limit(10)->get()->filter(fn ($b) => $this->belongsToNumber($b, $conv))->take(3);
        if ($bookings->isEmpty()) {
            $this->say($conv, 'We could not find a cancelled or refunded booking for this WhatsApp number. Reply AGENT and a travel expert will check for you.', 'bot_refund');

            return;
        }
        $lines = $bookings->map(function (Booking $b) {
            $refund = \App\Domains\Booking\Models\RefundTransaction::query()->where('booking_id', $b->id)->latest('id')->first();
            $state = match (true) {
                $refund?->status === 'completed' => 'refunded '.$refund->currency.' '.number_format((float) $refund->requested_amount, 2).' on '.$refund->updated_at?->format('d M Y').' (banks take 5 to 7 working days to show it)',
                $refund?->status === 'processing' => 'refund of '.$refund->currency.' '.number_format((float) $refund->requested_amount, 2).' in progress',
                default => 'cancelled; any refund due is being worked out as per the cancellation policy',
            };

            return "• {$b->booking_code}: {$state}";
        })->implode("\n");
        $this->say($conv, "Refund status:\n\n{$lines}\n\nReply AGENT if you have a question.", 'bot_refund');
    }

    protected function recordLead(WhatsAppConversation $conv, string $service, string $text): Lead
    {
        $lead = Lead::query()->create([
            'tenant_id' => $conv->tenant_id,
            'source' => Lead::SOURCE_WHATSAPP,
            'subject' => Str::limit($service.': '.$text, 188, ''),
            'subject_ref' => 'wa:'.$conv->id,
            'name' => Str::limit($conv->profile_name ?: 'WhatsApp +'.$conv->wa_id, 188, ''),
            'email' => '',
            'phone' => '+'.$conv->wa_id,
            'marketing_consent' => false,
            'user_id' => $conv->user_id,
        ]);
        $conv->forceFill(['lead_id' => $lead->id])->save();

        return $lead;
    }

    protected function bookingsQuery(WhatsAppConversation $conv)
    {
        $query = Booking::withoutTenantScope()->where(PhoneNumber::matchesColumn('contact_phone', $conv->wa_id, 'created_by_user_id'));

        // A partner's own number only answers for the partner's own bookings.
        $tenant = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;
        if ($tenant && $tenant->type !== Tenant::TYPE_MASTER) {
            $query->whereIn('tenant_id', TenantHierarchyClosure::query()->where('ancestor_tenant_id', $tenant->id)->select('descendant_tenant_id'));
        }

        return $query;
    }

    protected function belongsToNumber(Booking $b, WhatsAppConversation $conv): bool
    {
        return PhoneNumber::same($b->contact_phone, $conv->wa_id)
            || ($b->contact_phone === null && PhoneNumber::same($b->createdBy?->phone, $conv->wa_id));
    }

    protected function summary(Booking $b): string
    {
        $vars = app(NotificationService::class)->bookingVars($b);
        $status = match ($b->status) {
            Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED => 'Confirmed',
            Booking::STATUS_HELD => 'Waiting for payment',
            Booking::STATUS_CANCELLED => 'Cancelled',
            Booking::STATUS_REFUND_PROCESSING => 'Refund in progress',
            Booking::STATUS_REFUNDED => 'Refunded',
            Booking::STATUS_FAILED => 'Not completed (our team is checking)',
            default => ucfirst(str_replace('_', ' ', (string) $b->status)),
        };

        return trim("{$b->booking_code} · {$vars['service']} · {$vars['trip']}".($vars['travel_date'] ? ' · '.$vars['travel_date'] : '')." · {$status}");
    }

    protected function findBookingInText(WhatsAppConversation $conv, string $text): ?Booking
    {
        $code = $this->bookingCodeIn($text);
        if (! $code) {
            return null;
        }
        $b = $this->bookingsQuery($conv)->where(fn ($q) => $q->where('booking_code', $code)->orWhere('booking_reference', $code))->first();

        return $b && $this->belongsToNumber($b, $conv) ? $b : null;
    }

    public function bookingCodeIn(string $text): ?string
    {
        // FMTFL27011201 (FMT + service + yymmdd + number); older imported ones look like ABC-FL-000123.
        return preg_match('/\b(FMT[A-Z]{2}\d{8,12}|[A-Z]{2,6}-[A-Z]{2,3}-\d{3,10})\b/i', $text, $m) ? strtoupper($m[1]) : null;
    }

    protected function isGreeting(string $lower): bool
    {
        return (bool) preg_match('/^(hi+|hello|hey|hii+|namaste|vanakkam|menu|start over|good (morning|afternoon|evening))\W*$/u', $lower);
    }

    /** Loop guard: at most a few bot replies a minute per chat. */
    protected function allowed(WhatsAppConversation $conv): bool
    {
        if (! config('whatsapp.bot.enabled') || ! app(Automations::class)->botOn($conv->tenant_id)) {
            return false; // off on the server, or switched off in the inbox's Automations tab
        }
        $key = 'wa-bot:'.$conv->id.':'.now()->format('YmdHi');
        $count = Cache::increment($key);
        if ($count === 1) {
            Cache::put($key, 1, 120);
        }

        return $count <= (int) config('whatsapp.bot.max_replies_per_minute', 6);
    }

    protected function say(WhatsAppConversation $conv, string $text, string $event): void
    {
        $this->conversations->sendText($conv, $text, $event);
    }

    protected function brand(WhatsAppConversation $conv): array
    {
        return TenantMailBranding::resolve($conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null);
    }

    protected function site(WhatsAppConversation $conv): string
    {
        $tenant = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;

        return rtrim((string) ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url')), '/');
    }
}
