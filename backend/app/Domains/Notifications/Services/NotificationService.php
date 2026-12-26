<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Models\NotificationTemplate;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Domains\WhatsApp\Services\PhoneNumber;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends booking messages by email, SMS and WhatsApp using the texts admins
 * edit (Admin settings → Messages) and the providers they connect
 * (Notification gateways). A channel with no provider connected is skipped
 * quietly, except email, which falls back to the server's own mail
 * settings. Nothing here can make a booking fail: every error is logged
 * to notification_logs instead.
 */
class NotificationService
{
    public function __construct(protected ChannelSender $sender, protected SettingsService $settings)
    {
    }

    /** @return array<string, array{label: string, audience: string, channels: string[]}> */
    public static function events(): array
    {
        $out = [];
        foreach (config('notification_templates.events') as $key => $def) {
            $out[$key] = [
                'label' => $def['label'],
                'audience' => $def['audience'],
                'channels' => array_values(array_intersect(['email', 'sms', 'whatsapp'], array_keys($def))),
            ];
        }

        return $out;
    }

    /**
     * The template in force for this tenant: its own, else the nearest
     * parent's (a white-label partner's agents get the partner's texts),
     * else the platform's edited one, else the built-in default.
     */
    public function templateFor(string $event, string $channel, ?Tenant $tenant): ?array
    {
        $chain = [];
        for ($t = $tenant, $guard = 0; $t && $guard < 10; $t = $t->parent, $guard++) {
            $chain[] = $t->id;
        }

        $rows = NotificationTemplate::query()->where('event', $event)->where('channel', $channel)
            ->where(fn ($q) => $q->whereIn('tenant_id', $chain ?: [0])->orWhereNull('tenant_id'))->get();

        foreach ([...$chain, null] as $tid) {
            $row = $rows->first(fn ($r) => $r->tenant_id === $tid);
            if ($row) {
                return $row->is_active ? ['subject' => $row->subject, 'body' => $row->body, 'provider_template_id' => $row->provider_template_id, 'source' => $tid ? 'tenant' : 'platform'] : null;
            }
        }

        $default = config("notification_templates.events.{$event}.{$channel}");

        return $default ? ['subject' => $default['subject'] ?? null, 'body' => $default['body'], 'provider_template_id' => null, 'source' => 'default'] : null;
    }

    /**
     * Values people type (names, remarks, company names) can reach other
     * people's inboxes and phones through our templates. Those values (names,
     * phones, a traveller's message) lose line breaks and web links, so nobody
     * can put a phishing link or a fake second line into an email or SMS that
     * carries our brand. Links we build (manage_url, pay_url...) are untouched.
     */
    public static function defang(array $vars): array
    {
        foreach ($vars as $k => $v) {
            // Values typed by travellers, agents or visitors: names, phones, their messages.
            if (! is_string($v) || ! preg_match('/^(customer_.*|.*_name|name|company.*|.*_message|message|.*_phone|phone|item|trip)$/', (string) $k) || $k === 'brand_name') {
                continue;
            }
            $v = preg_replace('/[\r\n\t]+/', ' ', $v);
            $v = preg_replace('~\b(?:https?|ftp)://\S+|\bwww\.\S+~i', '[link removed]', (string) $v);
            $vars[$k] = $v;
        }

        return $vars;
    }

    public static function render(?string $text, array $vars): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), (string) $text);
    }

    public function bookingVars(Booking $booking, array $extra = []): array
    {
        $tenant = $booking->tenant;
        $brand = TenantMailBranding::resolve($tenant);
        $meta = $booking->metadata ?? [];
        $lead = $meta['travelers'][0]['name'] ?? $booking->passengers()->value('name') ?? null;
        $trip = $meta['package_name'] ?? $meta['product_name'] ?? $meta['hotel_name'] ?? $meta['route_summary']
            ?? trim(($meta['origin'] ?? '').(! empty($meta['destination']) ? ' → '.$meta['destination'] : ''))
            ?: ucfirst($booking->module);
        $tickets = $meta['ticket_numbers'] ?? [];

        return array_merge([
            'customer_name' => $lead ?: ($booking->createdBy?->name ?? 'Traveller'),
            'booking_code' => $booking->booking_code ?? $booking->booking_reference,
            'service' => ucfirst($booking->module),
            'trip' => $trip,
            'travel_date' => $booking->travel_date_start?->format('d M Y') ?? '',
            'amount' => $booking->currency.' '.number_format((float) $booking->total_amount, 2),
            'refund_amount' => '',
            'ticket_numbers' => is_array($tickets) && $tickets ? implode(', ', $tickets) : ($booking->supplier_booking_ref ?? $booking->booking_code ?? ''),
            'status' => $booking->status,
            'reason' => '',
            'brand_name' => $brand['brand_name'],
            'support_email' => $brand['support_email'],
            'support_phone' => $brand['support_phone'] ?? '',
            'manage_url' => rtrim((string) ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url')), '/')
                .($booking->createdBy?->is_guest ? '/manage-booking?booking='.rawurlencode((string) ($booking->booking_code ?? $booking->booking_reference)) : '/my-trips'),
            'policy_number' => is_array($tickets) && $tickets ? implode(', ', $tickets) : ($booking->supplier_booking_ref ?? $booking->booking_code ?? ''),
            'cover_dates' => trim(($booking->travel_date_start?->format('d M Y') ?? '').($booking->travel_date_end ? ' to '.$booking->travel_date_end->format('d M Y') : '')),
            'visa_country' => $meta['country_name'] ?? $meta['destination_country'] ?? $meta['country'] ?? $trip,
            'new_travel_date' => $booking->travel_date_start?->format('d M Y') ?? '',
            'refund_days' => '5 to 7 working days',
        ], $extra);
    }

    /**
     * WhatsApp has its own message for some events (Meta approves one text
     * per template): an insurance booking's confirmation is the policy.
     */
    protected function channelEvent(string $event, string $channel, Booking $booking): string
    {
        if ($channel === 'whatsapp' && $event === 'booking_confirmed' && $booking->module === Booking::MODULE_INSURANCE) {
            return 'insurance_policy_issued';
        }
        // Flyers get one message the day before: web check-in is open.
        if ($channel === 'whatsapp' && $event === 'trip_reminder' && $booking->module === Booking::MODULE_FLIGHT) {
            return 'web_checkin_reminder';
        }

        return $event;
    }

    /** Sends one booking event on every channel that has a template and a recipient. */
    public function sendForBooking(string $event, Booking $booking, array $extra = []): void
    {
        try {
            $vars = $this->bookingVars($booking, $extra);
            $email = $booking->contact_email ?: $booking->createdBy?->email;
            // The confirmation email carries the ticket, voucher or policy as a PDF.
            $pdf = ($event === 'booking_confirmed' && $email) ? app(\App\Domains\Booking\Services\BookingTicketPdf::class)->forBooking($booking) : null;
            $phone = $booking->contact_phone ?: $booking->createdBy?->phone;

            foreach (['email' => $email, 'sms' => $phone, 'whatsapp' => $phone] as $channel => $to) {
                if ($to) {
                    $this->send($this->channelEvent($event, $channel, $booking), $channel, $to, $channel === 'email' && $pdf ? [...$vars, '__attachments' => [$pdf]] : $vars, $booking->tenant, $booking->id);
                }
            }
        } catch (Throwable $e) {
            Log::warning("Notification {$event} for booking {$booking->id} failed: ".$e->getMessage());
        }
    }

    /** Emails the alert list set in Admin settings → Monitoring. */
    public function alertStaff(string $event, array $vars, ?int $bookingId = null): void
    {
        foreach ((array) $this->settings->value('monitoring', 'alert_emails', []) as $to) {
            if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->send($event, 'email', $to, $vars, null, $bookingId);
            }
        }
    }

    public function send(string $event, string $channel, string $to, array $vars, ?Tenant $tenant, ?int $bookingId = null): ?NotificationLog
    {
        $template = $this->templateFor($event, $channel, $tenant);
        if (! $template) {
            return null;
        }
        if ($channel === 'whatsapp' && ! $this->whatsappAutomationOn($event, $tenant)) {
            return null; // switched off in the inbox's Automations tab
        }

        return $this->deliver($event, $template, $channel, $to, $vars, $tenant, $bookingId);
    }

    /**
     * Sends one message with the given text (subject/body with {{placeholders}})
     * instead of a saved template — used by AI & automation workflow rules.
     *
     * @param  array{subject:?string, body:string, provider_template_id?:?string}  $template
     */
    public function deliver(string $event, array $template, string $channel, string $to, array $vars, ?Tenant $tenant, ?int $bookingId = null): ?NotificationLog
    {
        $gateway = $this->gatewayFor($channel, $tenant);
        if (! $gateway && $channel !== 'email') {
            return null; // no SMS/WhatsApp provider connected yet
        }

        $whatsappDef = $channel === 'whatsapp' ? app(TemplateCatalogue::class)->forEvent($event) : null;
        if ($channel === 'whatsapp' && ! $this->whatsappAllowed($whatsappDef, $gateway, $to)) {
            return null; // offers only to people who opted in on WhatsApp
        }
        if ($whatsappDef && $gateway?->provider === MetaCloudClient::PROVIDER) {
            // Meta delivers only the exact text it approved.
            $template['body'] = $whatsappDef['body'];
        }
        $vars['__event'] = $event;

        $log = NotificationLog::query()->create([
            'tenant_id' => $tenant?->id ?? Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id'),
            'booking_id' => $bookingId,
            'channel' => $channel,
            'provider' => $gateway?->provider ?? 'mail',
            'recipient' => $to,
            'template_key' => $event,
            'status' => 'queued',
        ]);

        $vars = self::defang($vars);

        // Provider templates (WhatsApp/DLT) take values by position: the
        // order the placeholders appear in the text.
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', (string) $template['body'], $m);
        $vars['__ordered'] = array_map(fn ($k) => (string) ($vars[$k] ?? ''), $m[1]);

        $brand = EmailRenderer::brand($tenant, TenantMailBranding::resolve($tenant));
        if ($channel === 'email') {
            try {
                $vars['__html'] = app(EmailRenderer::class)->render($event, self::render($template['subject'], $vars), self::render($template['body'], $vars), $vars, $brand);
            } catch (Throwable $e) {
                Log::warning("Email layout for {$event} failed, sending plain text: ".$e->getMessage());
            }
        }

        try {
            $messageId = $this->sender->send(
                $channel,
                $gateway,
                $to,
                self::render($template['subject'], $vars),
                self::render($template['body'], $vars),
                $template['provider_template_id'] ?? ($gateway?->dlt_template_ids[$event] ?? null),
                $vars,
                $brand,
            );
            $log->forceFill(['status' => 'sent', 'provider_message_id' => $messageId ? substr($messageId, 0, 100) : null, 'sent_at' => now()])->save();
            if ($channel === 'whatsapp') {
                // The WhatsApp inbox shows every booking message with the chat.
                app(Conversations::class)->recordNotification($gateway, $to, $event, self::render($template['body'], $vars),
                    $whatsappDef ? app(TemplateCatalogue::class)->name($whatsappDef['key']) : ($template['provider_template_id'] ?? null), $messageId, $bookingId);
                // Then the ticket, voucher or policy PDF, to download from the chat.
                app(\App\Domains\WhatsApp\Services\DocumentMessages::class)->queueAfter($event, $bookingId, $gateway, $to);
            }
        } catch (Throwable $e) {
            $log->forceFill(['status' => 'failed', 'error' => substr($e->getMessage(), 0, 2000)])->save();
            Log::warning("Notification {$event}/{$channel} failed: ".$e->getMessage());
        }

        return $log;
    }

    /**
     * Marketing on WhatsApp (offers, fare drops, abandoned searches) only goes
     * to people who opted in on WhatsApp and have not replied STOP. Booking
     * messages always go.
     */
    protected function whatsappAutomationOn(string $event, ?Tenant $tenant): bool
    {
        $gateway = $this->gatewayFor('whatsapp', $tenant);

        return ! $gateway || app(\App\Domains\WhatsApp\Services\Automations::class)->isOn(Conversations::tenantIdFor($gateway), $event);
    }

    protected function whatsappAllowed(?array $def, ?NotificationGatewayConfig $gateway, string $to): bool
    {
        if (($def['category'] ?? 'UTILITY') !== 'MARKETING') {
            return true;
        }
        $conv = WhatsAppConversation::query()->where('tenant_id', Conversations::tenantIdFor($gateway))
            ->where('wa_id', PhoneNumber::digits($to))->first();

        return (bool) $conv?->canReceiveMarketing();
    }

    protected function gatewayFor(string $channel, ?Tenant $tenant): ?NotificationGatewayConfig
    {
        $ids = [];
        for ($t = $tenant, $guard = 0; $t && $guard < 10; $t = $t->parent, $guard++) {
            $ids[] = $t->id;
        }
        $rows = NotificationGatewayConfig::query()->where('channel', $channel)->where('is_active', true)
            ->where(fn ($q) => $q->whereIn('tenant_id', $ids ?: [0])->orWhereNull('tenant_id'))->get();

        // Each partner level chose "platform" (skip its own rows and look
        // further up) or "own" (only its own tested keys are used).
        $settings = app(\App\Domains\Payments\Services\PartnerGatewaySettings::class);
        $levels = [];
        for ($t = $tenant, $guard = 0; $t && $guard < 10; $t = $t->parent, $guard++) {
            $levels[$t->id] = $t;
        }
        foreach ([...$ids, null] as $tid) {
            $level = $tid !== null ? ($levels[$tid] ?? null) : null;
            if ($level && $settings->isPartner($level)) {
                if (! $settings->usesOwn($level, $channel)) {
                    continue;
                }
                if ($own = $rows->first(fn ($r) => $r->tenant_id === $tid && $r->verified_at !== null
                    && in_array($r->provider, \App\Domains\Payments\Services\PartnerGatewaySettings::OWN_PROVIDERS[$channel] ?? [], true))) {
                    return $own;
                }

                continue;
            }
            if ($row = $rows->first(fn ($r) => $r->tenant_id === $tid)) {
                return $row;
            }
        }

        return null;
    }
}
