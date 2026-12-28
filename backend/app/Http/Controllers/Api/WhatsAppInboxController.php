<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantHierarchyClosure;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Domains\WhatsApp\Services\PhoneNumber;
use App\Domains\WhatsApp\Services\StageMessages;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The agents' WhatsApp inbox (wa.fyndmytrip.com, public/wa/). Platform
 * staff see every chat; a white-label partner's team sees only the chats
 * on its own WhatsApp number. Needs the "WhatsApp inbox" right.
 *
 * Customer text is stored and returned as plain text; the inbox page puts
 * it on screen as text, never as HTML.
 */
class WhatsAppInboxController extends Controller
{
    use \App\Http\Controllers\Concerns\WhatsAppAccess;

    public function __construct(protected Conversations $conversations)
    {
    }

    public function index(Request $request)
    {
        $user = $this->agent($request);
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...WhatsAppConversation::STATUSES, 'all', 'mine', 'unread'])],
            'q' => ['nullable', 'string', 'max:60'],
            'team_id' => ['nullable', 'integer'],
            'contact_type' => ['nullable', Rule::in([WhatsAppConversation::CONTACT_CUSTOMER, WhatsAppConversation::CONTACT_AGENT])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = $this->scope($user)->orderByDesc('last_message_at')->orderByDesc('id');
        $status = $data['status'] ?? 'all';
        if (in_array($status, WhatsAppConversation::STATUSES, true)) {
            $q->where('status', $status);
        } elseif ($status === 'mine') {
            $q->where('assigned_to_user_id', $user->id)->where('status', '!=', WhatsAppConversation::STATUS_CLOSED);
        } elseif ($status === 'unread') {
            $q->where('unread_count', '>', 0);
        }
        if (! empty($data['team_id'])) {
            $q->where('team_id', (int) $data['team_id']);
        }
        if (! empty($data['contact_type'])) {
            $q->where('contact_type', $data['contact_type']);
        }
        // Contacts added from a file have no chat yet: they show once a message goes or comes, or by search.
        if (trim((string) ($data['q'] ?? '')) === '') {
            $q->whereNotNull('last_message_at');
        }
        if ($term = trim((string) ($data['q'] ?? ''))) {
            $digits = preg_replace('/\D/', '', $term);
            $q->where(function (Builder $w) use ($term, $digits) {
                $w->where('profile_name', 'like', '%'.addcslashes($term, '%_\\').'%');
                if (strlen($digits) >= 4) {
                    $w->orWhere('wa_id', 'like', '%'.$digits.'%');
                }
                $bookingIds = Booking::withoutTenantScope()->where('booking_code', $term)->pluck('id');
                if ($bookingIds->isNotEmpty()) {
                    $w->orWhereIn('booking_id', $bookingIds);
                }
            });
        }

        $page = $q->paginate((int) ($data['per_page'] ?? 30));
        $agents = User::query()->whereIn('id', collect($page->items())->pluck('assigned_to_user_id')->filter()->unique())->pluck('name', 'id');

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => $this->row($c, $agents))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => [
                'waiting_agent' => $this->scope($user)->where('status', WhatsAppConversation::STATUS_WAITING_AGENT)->count(),
                'unread' => $this->scope($user)->where('unread_count', '>', 0)->count(),
                'mine' => $this->scope($user)->where('assigned_to_user_id', $user->id)->where('status', '!=', WhatsAppConversation::STATUS_CLOSED)->count(),
            ],
        ]);
    }

    public function show(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $before = (int) $request->query('before_id', 0);

        $messages = $conv->messages()->when($before > 0, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(100)->get()->reverse()->values();
        $senders = User::query()->whereIn('id', $messages->pluck('sent_by_user_id')->filter()->unique())->pluck('name', 'id');
        $templates = $this->templateLooks();

        return response()->json([
            'conversation' => $this->row($conv, User::query()->whereKey($conv->assigned_to_user_id)->pluck('name', 'id')),
            'messages' => $messages->map(fn (WhatsAppMessage $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'origin' => $m->origin ?? WhatsAppMessage::ORIGIN_CLOUD,
                'type' => $m->type,
                'body' => (string) $m->body,
                'event' => $m->event,
                'template_name' => $m->template_name,
                'status' => $m->status,
                'error' => $m->error,
                'has_media' => (bool) $m->media_id,
                'media_mime' => $m->media_mime,
                // How a template looked in WhatsApp: its picture/PDF on top and its buttons.
                'template' => $m->template_name ? ($templates[$m->template_name] ?? null) : null,
                'sent_by' => $m->sent_by_user_id ? ($senders[$m->sent_by_user_id] ?? 'Agent') : null,
                'at' => ($m->sent_at ?? $m->created_at)?->toIso8601String(),
            ]),
            'bookings' => $this->bookingsFor($conv),
            'stages' => collect(StageMessages::STAFF_STAGES)->map(fn ($s, $k) => ['key' => $k] + $s)->values(),
        ]);
    }

    public function reply(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate(['text' => ['required', 'string', 'max:4000']]);

        try {
            $msg = $this->conversations->sendText($conv, $data['text'], 'agent_reply', $user->id);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $conv->forceFill([
            'bot_active' => false,
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_to_user_id' => $conv->assigned_to_user_id ?? $user->id,
            'unread_count' => 0,
        ])->save();

        return response()->json(['data' => ['id' => $msg->id, 'status' => $msg->status]], 201);
    }

    /**
     * A picture or a PDF from an agent, with an optional caption. Pictures are
     * redrawn and PDFs checked (UploadGuard) before they go to Meta. Only
     * inside the 24-hour window.
     */
    public function attach(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240', \App\Support\Security\UploadGuard::rule(['image/jpeg', 'image/png', 'application/pdf'])],
            'caption' => ['nullable', 'string', 'max:1000'],
        ]);
        $file = $request->file('file');
        $mime = \App\Support\Security\UploadGuard::sniff($file->getRealPath());
        if ($mime !== 'application/pdf' && $file->getSize() > 5 * 1024 * 1024) {
            return response()->json(['message' => 'WhatsApp takes pictures up to 5 MB. Make it smaller and try again.'], 422);
        }
        $clean = \App\Support\Security\UploadGuard::clean($file);
        $name = preg_replace('/[^\w.\- ]/u', '', (string) $file->getClientOriginalName()) ?: ($mime === 'application/pdf' ? 'document.pdf' : 'picture.jpg');

        try {
            $msg = $mime === 'application/pdf'
                ? $this->conversations->sendDocument($conv, (string) file_get_contents($clean->getRealPath()), $mime, $name, (string) ($data['caption'] ?? ''), 'agent_file', null, $user->id)
                : $this->conversations->sendImage($conv, (string) file_get_contents($clean->getRealPath()), (string) $mime, $name, (string) ($data['caption'] ?? ''), 'agent_file', $user->id);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $conv->forceFill([
            'bot_active' => false,
            'status' => WhatsAppConversation::STATUS_OPEN,
            'assigned_to_user_id' => $conv->assigned_to_user_id ?? $user->id,
            'unread_count' => 0,
        ])->save();

        return response()->json(['data' => ['id' => $msg->id, 'status' => $msg->status]], 201);
    }

    /** Saved replies agents pick in a chat; managers edit them in Settings. */
    public function quickReplies(Request $request)
    {
        $user = $this->agent($request);

        return response()->json(['data' => $this->savedReplies($user), 'can_manage' => $this->canManageNumber($user)]);
    }

    public function saveQuickReplies(Request $request)
    {
        $user = $this->agent($request);
        abort_unless($this->canManageNumber($user), 403, 'Only a manager can change the saved replies.');
        $data = $request->validate([
            'replies' => ['present', 'array', 'max:40'],
            'replies.*.title' => ['required', 'string', 'max:40'],
            'replies.*.text' => ['required', 'string', 'max:1000'],
        ]);
        $key = 'tenant_'.($this->waConversationTenantId($user) ?? 0);
        $all = app(\App\Domains\Settings\Services\SettingsService::class)->get('whatsapp_quick_replies');
        $all[$key] = array_values(array_map(fn ($r) => ['title' => trim($r['title']), 'text' => trim($r['text'])], $data['replies']));
        app(\App\Domains\Settings\Services\SettingsService::class)->put('whatsapp_quick_replies', [$key => $all[$key]], $user->id);

        return response()->json(['data' => $all[$key], 'message' => 'Saved replies updated.']);
    }

    /** @return array<int, array{title: string, text: string}> */
    protected function savedReplies(User $user): array
    {
        $saved = app(\App\Domains\Settings\Services\SettingsService::class)->get('whatsapp_quick_replies')['tenant_'.($this->waConversationTenantId($user) ?? 0)] ?? null;

        return is_array($saved) ? $saved : self::DEFAULT_REPLIES;
    }

    public const DEFAULT_REPLIES = [
        ['title' => 'Greeting', 'text' => 'Hi, thank you for contacting us. How can I help you with your trip today?'],
        ['title' => 'Checking', 'text' => 'Thank you for waiting. I am checking this with the airline (or hotel) and will update you here shortly.'],
        ['title' => 'Booking ID please', 'text' => 'Could you please share your booking ID? It starts with FMT and is in your confirmation email and in My Trips.'],
        ['title' => 'Payment link sent', 'text' => 'I have sent you a secure payment link. It opens our payment page, and we never ask for card numbers, CVV or OTPs on WhatsApp.'],
        ['title' => 'Refund timeline', 'text' => 'Your refund has been started. It usually reaches your account in 5 to 7 working days, depending on your bank.'],
        ['title' => 'Thank you', 'text' => 'Thank you for choosing us. Have a wonderful trip! Reply here any time if you need help.'],
    ];

    protected function canManageNumber(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('notification_gateway.configure');
    }

    /** template name => what it looked like (header and buttons), from config/whatsapp_templates.php. */
    protected function templateLooks(): array
    {
        $cat = app(TemplateCatalogue::class);
        $out = [];
        foreach ($cat->all() as $key => $def) {
            $out[$cat->name($key)] = [
                'header' => $def['header'] ?? null,
                'buttons' => array_values(array_map(fn ($b) => ['type' => $b['type'], 'text' => $b['text']], array_filter($def['buttons'] ?? [], fn ($b) => $b['type'] !== 'PHONE_NUMBER' || TemplateCatalogue::callNumber() !== ''))),
            ];
        }

        return $out;
    }

    /** After 24 hours only an approved template may go: the follow-up, or a booking's stage. */
    public function followUp(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate(['booking_id' => ['nullable', 'integer']]);

        $booking = isset($data['booking_id']) ? $this->bookingIn($conv, (int) $data['booking_id']) : ($conv->booking_id ? $this->bookingIn($conv, $conv->booking_id) : null);
        $notify = app(NotificationService::class);
        $tenant = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;
        $vars = $booking ? $notify->bookingVars($booking) : $this->tenantVars($tenant);
        $vars['customer_name'] = $booking ? $vars['customer_name'] : ($conv->profile_name ?: 'there');
        $vars['booking_code'] = $booking?->booking_code ?? ('WA-'.$conv->id);

        $log = $notify->send('agent_followup', 'whatsapp', $conv->wa_id, $vars, $tenant, $booking?->id);
        if (! $log || $log->status !== 'sent') {
            return response()->json(['message' => 'The follow-up was not sent: '.($log?->error ?: 'no WhatsApp number is connected for this website.')], 422);
        }
        $conv->forceFill(['assigned_to_user_id' => $conv->assigned_to_user_id ?? $user->id, 'bot_active' => false])->save();

        return response()->json(['message' => 'Follow-up sent. You can write freely once the customer replies.']);
    }

    /** A booking stage message (visa steps, change request received) to the booking's own contact. */
    public function stage(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        abort_unless($user->hasPermission('booking.manage') || $user->isPlatformStaff(), 403, 'Missing required permission: booking.manage');
        $conv = $this->find($user, $conversation);
        $data = $request->validate([
            'booking_id' => ['required', 'integer'],
            'stage' => ['required', Rule::in(array_keys(StageMessages::STAFF_STAGES))],
            'reason' => ['nullable', 'string', 'max:300'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:today'],
            'driver_name' => ['nullable', 'string', 'max:60'],
            'driver_phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+() -]{6,20}$/'],
            'vehicle_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 -]{4,20}$/'],
            'new_timing' => ['nullable', 'string', 'max:120'],
        ]);
        $booking = $this->bookingIn($conv, (int) $data['booking_id']);
        abort_unless($booking, 404, 'That booking is not one of this customer\'s.');
        if (str_starts_with($data['stage'], 'visa_') && $booking->module !== Booking::MODULE_VISA) {
            return response()->json(['message' => 'Visa steps are only for visa bookings.'], 422);
        }
        $module = StageMessages::STAFF_STAGES[$data['stage']]['module'] ?? null;
        if ($module && $booking->module !== $module) {
            return response()->json(['message' => 'This step is only for '.$module.' bookings.'], 422);
        }
        foreach (StageMessages::STAFF_STAGES[$data['stage']]['needs'] as $field) {
            if (empty($data[$field])) {
                return response()->json(['message' => 'Please fill in: '.str_replace('_', ' ', $field).'.', 'errors' => [$field => ['Required for this step.']]], 422);
            }
        }

        app(StageMessages::class)->staffStage($booking, $data['stage'], $data, $user);
        $conv->forceFill(['booking_id' => $booking->id])->save();

        return response()->json(['message' => StageMessages::STAFF_STAGES[$data['stage']]['label'].': message sent.']);
    }

    public function update(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(WhatsAppConversation::STATUSES)],
            'bot_active' => ['sometimes', 'boolean'],
            'assigned_to_user_id' => ['sometimes', 'nullable', 'integer'],
            'booking_id' => ['sometimes', 'nullable', 'integer'],
            'team_id' => ['sometimes', 'nullable', 'integer'],
            'contact_type' => ['sometimes', Rule::in([WhatsAppConversation::CONTACT_CUSTOMER, WhatsAppConversation::CONTACT_AGENT])],
            // The customer told an agent they want offers on WhatsApp (Meta requires their agreement).
            'marketing_opt_in' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('team_id', $data) && $data['team_id'] !== null) {
            abort_unless(\App\Domains\WhatsApp\Models\WhatsAppTeam::query()->where('tenant_id', $conv->tenant_id)->whereKey($data['team_id'])->exists(), 422, 'That team is not in this inbox.');
        }
        if (array_key_exists('marketing_opt_in', $data)) {
            abort_if($data['marketing_opt_in'] && $conv->opted_out_at, 422, 'This customer sent STOP. Only they can turn offers back on by sending START.');
            $data['marketing_opt_in_at'] = $data['marketing_opt_in'] ? now() : null;
            unset($data['marketing_opt_in']);
        }

        if (array_key_exists('assigned_to_user_id', $data) && $data['assigned_to_user_id'] !== null) {
            abort_unless($this->agentsFor($user, $conv)->contains('id', $data['assigned_to_user_id']), 422, 'That person cannot use this inbox.');
        }
        if (array_key_exists('booking_id', $data) && $data['booking_id'] !== null) {
            abort_unless($this->bookingIn($conv, (int) $data['booking_id']), 422, 'That booking is not one of this customer\'s.');
        }
        if (($data['status'] ?? null) === WhatsAppConversation::STATUS_CLOSED) {
            $data['unread_count'] = 0;
            $data['bot_state'] = null;
        }
        $conv->forceFill($data)->save();

        return response()->json(['data' => $this->row($conv->fresh(), User::query()->whereKey($conv->assigned_to_user_id)->pluck('name', 'id'))]);
    }

    /** Who the chat is with and everything that ever happened with them. */
    public function timeline(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);

        return response()->json(app(\App\Domains\WhatsApp\Services\ContactTimeline::class)->for($conv));
    }

    /** Sends one of this customer's tickets, vouchers or policies into the chat as a PDF. */
    public function ticket(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate(['booking_id' => ['required', 'integer']]);
        $booking = $this->bookingIn($conv, (int) $data['booking_id']);
        abort_unless($booking, 404, 'That booking is not one of this customer\'s.');
        $pdf = app(\App\Domains\Booking\Services\BookingTicketPdf::class)->forBooking($booking);
        if (! $pdf) {
            return response()->json(['message' => 'This booking has no ticket, voucher or policy to send yet.'], 422);
        }
        try {
            $this->conversations->sendDocument($conv, $pdf['data'], $pdf['mime'], $pdf['name'], 'Your document for booking '.$booking->booking_code.'.', 'agent_ticket', $booking->id, $user->id);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $conv->forceFill(['booking_id' => $booking->id])->save();

        return response()->json(['message' => 'Sent '.$pdf['name'].'.'], 201);
    }

    /** Sends the customer a secure payment link for a held booking (no card details in the chat). */
    public function payLink(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $data = $request->validate(['booking_id' => ['required', 'integer']]);
        $booking = $this->bookingIn($conv, (int) $data['booking_id']);
        abort_unless($booking, 404, 'That booking is not one of this customer\'s.');
        try {
            $how = app(\App\Domains\WhatsApp\Services\PayLinks::class)->send($conv, $booking, $user->id);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $conv->forceFill(['booking_id' => $booking->id])->save();

        return response()->json(['message' => $how === 'message'
            ? 'Payment link sent in the chat.'
            : 'The chat window is closed, so the link went as the approved "payment pending" message.'], 201);
    }

    /**
     * A reply drafted by the travel assistant for the agent to check, edit and
     * send. Nothing goes to the customer from here.
     */
    public function suggest(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $engine = 'App\\Domains\\Assistant\\Services\\AssistantEngine';
        $finder = 'App\\Domains\\Assistant\\Services\\ConversationFinder';
        if (! class_exists($engine) || ! class_exists($finder)) {
            return response()->json(['message' => 'The travel assistant is not installed on this server.'], 422);
        }
        $last = $conv->messages()->where('direction', WhatsAppMessage::IN)->whereNotNull('body')->latest('id')->limit(3)->pluck('body')->reverse()->implode("\n");
        if (trim($last) === '') {
            return response()->json(['message' => 'The customer has not written anything to answer yet.'], 422);
        }
        try {
            $site = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;
            $chat = app($finder)->forExternal('whatsapp', 'suggest:'.$conv->wa_id, $site);
            $out = app($engine)->handle($chat, mb_substr($last, 0, 2000), ['site' => $site, 'contact' => ['phone' => '+'.$conv->wa_id]]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'The assistant could not draft a reply: '.$e->getMessage()], 422);
        }
        $reply = trim((string) ($out['reply'] ?? ''));
        foreach ((array) ($out['actions'] ?? []) as $a) {
            if (! empty($a['url']) && str_starts_with((string) $a['url'], 'https://')) {
                $reply .= "\n".mb_substr((string) ($a['label'] ?? 'Open'), 0, 40).': '.$a['url'];
            }
        }

        return response()->json(['draft' => mb_substr($reply, 0, 4000)]);
    }

    /** Opened by an agent: unread count to 0, blue ticks for the customer. */
    public function read(Request $request, int $conversation)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $conv->forceFill(['unread_count' => 0])->save();
        $last = $conv->messages()->where('direction', WhatsAppMessage::IN)->whereNotNull('wa_message_id')->latest('id')->first();
        if ($last) {
            try {
                app(MetaCloudClient::class)->markRead($this->conversations->gatewayOf($conv), $last->wa_message_id);
            } catch (Throwable) {
                // Ticks are a nicety; never block the agent on them.
            }
        }

        return response()->json(['ok' => true]);
    }

    public function agents(Request $request)
    {
        $user = $this->agent($request);

        return response()->json(['data' => $this->agentsFor($user, null)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()]);
    }

    /** A photo or document the customer sent (visa papers): streamed from Meta, never stored on the server. */
    public function media(Request $request, int $conversation, int $message)
    {
        $user = $this->agent($request);
        $conv = $this->find($user, $conversation);
        $msg = $conv->messages()->whereKey($message)->whereNotNull('media_id')->firstOrFail();
        try {
            $file = app(MetaCloudClient::class)->downloadMedia($this->conversations->gatewayOf($conv), $msg->media_id);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $mime = strtolower(trim(explode(';', $file['mime'])[0]));
        if (! in_array($mime, (array) config('whatsapp.media_mimes'), true)) {
            return response()->json(['message' => 'This kind of file cannot be opened here.'], 415);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf', 'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'video/mp4' => 'mp4'][$mime] ?? 'bin';

        return response($file['body'], 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="whatsapp-'.$msg->id.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    protected function agent(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ($user->isPlatformStaff() || $user->hasPermission('whatsapp.inbox')), 403, 'Missing required permission: whatsapp.inbox');

        return $user;
    }

    /** Chats this login may see: all for platform staff, else its own tenant's number. */
    protected function scope(User $user): Builder
    {
        $q = WhatsAppConversation::query();
        if (! $user->isPlatformStaff()) {
            $q->where('tenant_id', $user->tenant_id ?? -1);
        }

        return $q;
    }

    protected function find(User $user, int $id): WhatsAppConversation
    {
        return $this->scope($user)->whereKey($id)->firstOrFail();
    }

    /** One of this customer's bookings (booked with this WhatsApp number), within the number's own tenant tree. */
    protected function bookingIn(WhatsAppConversation $conv, int $bookingId): ?Booking
    {
        $b = $this->bookingsQuery($conv)->whereKey($bookingId)->first();

        return $b && (PhoneNumber::same($b->contact_phone, $conv->wa_id) || PhoneNumber::same($b->createdBy?->phone, $conv->wa_id)) ? $b : null;
    }

    protected function bookingsQuery(WhatsAppConversation $conv)
    {
        $q = Booking::withoutTenantScope()->with('createdBy')->where(PhoneNumber::matchesColumn('contact_phone', $conv->wa_id, 'created_by_user_id'));
        $tenant = $conv->tenant_id ? Tenant::query()->find($conv->tenant_id) : null;
        if ($tenant && $tenant->type !== Tenant::TYPE_MASTER) {
            $q->whereIn('tenant_id', TenantHierarchyClosure::query()->where('ancestor_tenant_id', $tenant->id)->select('descendant_tenant_id'));
        }

        return $q;
    }

    protected function bookingsFor(WhatsAppConversation $conv): array
    {
        $notify = app(NotificationService::class);

        return $this->bookingsQuery($conv)->orderByDesc('id')->limit(20)->get()
            ->filter(fn ($b) => PhoneNumber::same($b->contact_phone, $conv->wa_id) || PhoneNumber::same($b->createdBy?->phone, $conv->wa_id))
            ->take(10)->map(function (Booking $b) use ($notify) {
                $v = $notify->bookingVars($b);

                return ['id' => $b->id, 'code' => $b->booking_code, 'module' => $b->module, 'trip' => $v['trip'], 'travel_date' => $v['travel_date'], 'status' => $b->status, 'amount' => $v['amount']];
            })->values()->all();
    }

    protected function agentsFor(User $user, ?WhatsAppConversation $conv)
    {
        $tenantId = $conv?->tenant_id ?? ($user->isPlatformStaff() ? null : $user->tenant_id);
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id');

        return User::query()->where('status', User::STATUS_ACTIVE)
            ->when($tenantId && $tenantId !== $master, fn ($q) => $q->where('tenant_id', $tenantId)->whereIn('role', [User::ROLE_PARTNER_ADMIN, User::ROLE_STAFF_USER]),
                fn ($q) => $q->whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF]))
            ->orderBy('name')->limit(200)->get(['id', 'name', 'role', 'tenant_id'])
            ->filter(fn ($u) => $u->isPlatformStaff() || $u->hasPermission('whatsapp.inbox'))->values();
    }

    protected function tenantVars(?Tenant $tenant): array
    {
        $brand = \App\Support\TenantMailBranding::resolve($tenant);

        return [
            'brand_name' => $brand['brand_name'], 'support_email' => $brand['support_email'], 'support_phone' => $brand['support_phone'] ?? '',
            'manage_url' => rtrim((string) ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url')), '/').'/my-trips',
        ];
    }

    protected function row(WhatsAppConversation $c, $agents): array
    {
        return [
            'id' => $c->id,
            'number' => '+'.$c->wa_id,
            'name' => $c->profile_name,
            'status' => $c->status,
            'bot_active' => $c->bot_active,
            'assigned_to' => $c->assigned_to_user_id ? ['id' => $c->assigned_to_user_id, 'name' => $agents[$c->assigned_to_user_id] ?? null] : null,
            'booking_id' => $c->booking_id,
            'unread' => $c->unread_count,
            'preview' => $c->last_message_preview,
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'window_open' => $c->windowOpen(),
            'window_closes_at' => $c->windowClosesAt()?->toIso8601String(),
            'opted_out' => $c->opted_out_at !== null,
            'offers_ok' => $c->canReceiveMarketing(),
            'contact_type' => $c->contact_type,
            'user_id' => $c->user_id,
            'agent_tenant_id' => $c->agent_tenant_id,
            'team_id' => $c->team_id,
            'tenant_id' => $c->tenant_id,
        ];
    }
}
