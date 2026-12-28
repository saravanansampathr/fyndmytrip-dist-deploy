<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Models\WhatsAppBroadcast;
use App\Domains\WhatsApp\Models\WhatsAppBroadcastRecipient;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Offers and announcements to many chats at once (Broadcasts in the inbox).
 *
 * Rules that keep the number in good standing with Meta:
 *  - only MARKETING templates that Meta has approved for this number;
 *  - only people who agreed to get offers on WhatsApp and have not sent STOP;
 *  - each person once per broadcast, sent steadily (php artisan
 *    whatsapp:broadcasts runs every minute) rather than all at once;
 *  - a broadcast is a draft until a manager starts it, and can be cancelled;
 *  - a regular offer (repeat weekly or monthly) schedules its next round when
 *    a round has gone out, for whoever matches the filters then. Cancelling
 *    the scheduled round stops the series;
 *  - nobody gets more than one offer every few days (whatsapp.broadcasts.min_days_between_offers);
 *  - a broadcast can send a small test batch first, then waits for Continue;
 *  - it pauses itself when Meta's quality rating for the number is not green,
 *    or when too many messages fail, and says why.
 */
class Broadcasts
{
    public const AUDIENCE_KEYS = ['contact_type', 'active_days', 'booked'];

    /** Meta's error when a person has turned off offers from businesses in WhatsApp. */
    public const META_USER_STOPPED_OFFERS = '131050';

    public const FAILURE_LABELS = [
        '131026' => 'Not on WhatsApp, or an old WhatsApp version',
        '131049' => 'Meta held it back: this person got many offers lately',
        '131050' => 'This person turned off offers from businesses',
        '131047' => 'More than 24 hours since they last wrote',
        '131042' => 'Payment problem on the Meta account',
        '131056' => 'Too many messages to this person at once',
        '130472' => 'Meta is testing: this person is in a test group',
        '131000' => 'Meta error, try again later',
    ];

    public function __construct(protected TemplateCatalogue $catalogue, protected MetaCloudClient $meta, protected Conversations $conversations, protected WhatsAppSpend $spend, protected NumberHealth $health)
    {
    }

    /** Where uploaded flyer pictures are served from (only these go in a broadcast). */
    public static function flyerBase(): string
    {
        return rtrim((string) config('app.url'), '/').'/storage/wa-flyers/';
    }

    /** What managers see in the broadcast's message list. */
    public const LABELS = [
        'offer_flyer' => 'Offer with a picture (flyer), voucher and buttons',
        'offer_brochure' => 'Offer with a PDF brochure to download',
        'promotion' => 'Short text offer with a voucher',
        'fare_drop' => 'Fare drop on a searched trip',
        'abandoned_search' => 'Still planning your trip? (searched, did not book)',
        'review_request' => 'Ask for a review after the trip',
    ];

    public static function brochureBase(): string
    {
        return rtrim((string) config('app.url'), '/').'/storage/wa-brochures/';
    }

    /** Saves a brochure PDF (already checked by UploadGuard) and returns its public https address. */
    public function storeBrochure(\Illuminate\Http\UploadedFile $file, ?int $tenantId): string
    {
        $path = $file->storeAs('wa-brochures/'.($tenantId ?? 0), Str::random(24).'.pdf', 'public');
        $url = rtrim((string) config('app.url'), '/').'/storage/'.$path;
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('The brochure was saved, but the site address is not https, so Meta cannot fetch it. Set APP_URL to the https address.');
        }

        return $url;
    }

    /** The picture or PDF on top of a broadcast's template, for sendTemplate. */
    public static function headerFor(?array $def, array $vars): ?array
    {
        return match ($def['header'] ?? null) {
            'IMAGE' => ['type' => 'image', 'link' => (string) ($vars['flyer_url'] ?? '')],
            'DOCUMENT' => ['type' => 'document', 'link' => (string) ($vars['brochure_url'] ?? ''), 'filename' => Str::slug((string) ($vars['brochure_title'] ?? 'brochure')).'.pdf'],
            default => null,
        };
    }

    /** Saves a flyer picture (JPEG or PNG, checked and redrawn) and returns its public https address. */
    public function storeFlyer(\Illuminate\Http\UploadedFile $file, ?int $tenantId): string
    {
        $clean = \App\Support\Security\UploadGuard::clean($file);
        $ext = \App\Support\Security\UploadGuard::extensionFor($clean->getRealPath());
        if (! in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            throw new RuntimeException('The flyer must be a JPEG or PNG picture.');
        }
        $path = $clean->storeAs('wa-flyers/'.($tenantId ?? 0), Str::random(24).'.'.($ext === 'jpeg' ? 'jpg' : $ext), 'public');
        $url = rtrim((string) config('app.url'), '/').'/storage/'.$path; // public disk, linked at public/storage
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('The flyer was saved, but the site address is not https, so Meta cannot fetch it. Set APP_URL to the https address.');
        }

        return $url;
    }

    /** Broadcast templates: approved MARKETING ones. */
    public function templates(): array
    {
        return collect($this->catalogue->all())->filter(fn ($d) => $d['category'] === 'MARKETING')
            ->map(fn ($d, $k) => ['key' => $k, 'name' => $this->catalogue->name($k), 'label' => self::LABELS[$k] ?? ucfirst(str_replace('_', ' ', $k)), 'body' => $d['body'], 'fields' => $this->fields($k),
                'header' => $d['header'] ?? null, 'buttons' => array_values(array_map(fn ($b) => ['type' => $b['type'], 'text' => $b['text']], array_filter($d['buttons'] ?? [], fn ($b) => $b['type'] !== 'PHONE_NUMBER' || TemplateCatalogue::callNumber() !== '')))])->values()->all();
    }

    /** Placeholders the manager fills once for everyone (the name and brand are filled per person). */
    public function fields(string $key): array
    {
        $def = $this->catalogue->all()[$key] ?? null;

        if (! $def) {
            return [];
        }
        $fields = array_values(array_diff($this->catalogue->placeholders($def['body']), ['customer_name', 'brand_name']));
        foreach ($def['buttons'] ?? [] as $b) {
            if ($b['type'] === 'URL' && ! empty($b['url_placeholder']) && ! in_array($b['url_placeholder'], $fields, true)) {
                $fields[] = $b['url_placeholder']; // the page "Book now" opens
            }
        }
        if (($def['header'] ?? null) === 'IMAGE') {
            $fields[] = 'flyer_url'; // the picture on top
        }
        if (($def['header'] ?? null) === 'DOCUMENT') {
            $fields[] = 'brochure_url'; // the PDF on top
        }

        return $fields;
    }

    public function audienceQuery(int|null $tenantId, array $audience)
    {
        $q = WhatsAppConversation::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('opted_out_at')
            ->whereNotNull('marketing_opt_in_at');

        $type = $audience['contact_type'] ?? 'any';
        if (in_array($type, [WhatsAppConversation::CONTACT_CUSTOMER, WhatsAppConversation::CONTACT_AGENT], true)) {
            $q->where('contact_type', $type);
        }
        $days = (int) ($audience['active_days'] ?? 0);
        if ($days > 0) {
            $q->where('last_message_at', '>=', now()->subDays(min($days, 3650)));
        }
        $booked = $audience['booked'] ?? 'any';
        if (in_array($booked, ['yes', 'no'], true)) {
            $has = fn ($b) => $b->select(DB::raw(1))->from('bookings')->whereColumn('bookings.created_by_user_id', 'whatsapp_conversations.user_id');
            $booked === 'yes' ? $q->whereExists($has) : $q->whereNotExists($has);
        }

        return $q;
    }

    public function create(User $by, ?int $tenantId, NotificationGatewayConfig $gateway, array $data): WhatsAppBroadcast
    {
        $key = (string) $data['template_key'];
        if (! collect($this->templates())->firstWhere('key', $key)) {
            throw new RuntimeException('Broadcasts can only use an offer (marketing) template.');
        }
        $values = [];
        foreach ($this->fields($key) as $f) {
            $v = trim((string) ($data['values'][$f] ?? ''));
            if ($v === '') {
                throw new RuntimeException("Fill in \"{$f}\" for this message.");
            }
            if ($f === 'flyer_url' && ! str_starts_with($v, self::flyerBase())) {
                throw new RuntimeException('Upload the flyer picture here first, then send.');
            }
            if ($f === 'brochure_url' && ! str_starts_with($v, self::brochureBase())) {
                throw new RuntimeException('Upload the brochure PDF here first, then send.');
            }
            if (str_ends_with($f, '_url') && ! in_array($f, ['flyer_url', 'brochure_url'], true) && ! preg_match('#^https://[^\s]+$#', $v)) {
                throw new RuntimeException("\"{$f}\" must be a link starting with https:// on your website.");
            }
            $values[$f] = Str::limit(preg_replace('/\s+/u', ' ', strip_tags($v)), 300, '');
        }
        $audience = array_intersect_key((array) ($data['audience'] ?? []), array_flip(self::AUDIENCE_KEYS));
        $repeat = in_array($data['repeat'] ?? 'none', WhatsAppBroadcast::REPEATS, true) ? ($data['repeat'] ?? 'none') : 'none';
        $at = isset($data['send_at']) ? \Illuminate\Support\Carbon::parse($data['send_at']) : null;

        return WhatsAppBroadcast::query()->create([
            'tenant_id' => $tenantId,
            'gateway_config_id' => $gateway->id,
            'name' => Str::limit(strip_tags((string) $data['name']), 120, ''),
            'template_key' => $key,
            'audience' => $audience,
            'values' => $values,
            'repeat' => $repeat,
            'scheduled_at' => $at && $at->isFuture() ? $at : null,
            'status' => WhatsAppBroadcast::STATUS_DRAFT,
            'total' => $this->audienceQuery($tenantId, $audience)->count(),
            'created_by_user_id' => $by->id,
        ]);
    }

    /** Fixes the list of people and lets the every-minute run send it. */
    public function start(WhatsAppBroadcast $b, User $by, ?\Carbon\CarbonInterface $at = null, bool $checkSpend = true, ?int $testSize = null): WhatsAppBroadcast
    {
        if ($b->status !== WhatsAppBroadcast::STATUS_DRAFT) {
            throw new RuntimeException('Only a draft can be started.');
        }
        $name = $this->catalogue->name($b->template_key);
        $approved = WhatsAppTemplateApproval::query()->where('gateway_config_id', $b->gateway_config_id)->where('name', $name)->where('status', 'approved')->exists();
        if (! $approved) {
            throw new RuntimeException("Meta has not approved \"{$name}\" for this number yet. Check the Templates tab.");
        }
        // The monthly spend limit (Settings). A regular offer's later round is checked when it sends instead.
        if ($checkSpend && $why = $this->spend->refuseBroadcast((int) $b->gateway_config_id, $this->audienceQuery($b->tenant_id, (array) $b->audience)->count())) {
            throw new RuntimeException($why);
        }

        $at ??= $b->scheduled_at;

        DB::transaction(function () use ($b, $by, $at, $testSize) {
            $rows = [];
            $this->audienceQuery($b->tenant_id, (array) $b->audience)->select(['id', 'wa_id'])->orderBy('id')
                ->chunk(500, function ($chunk) use ($b, &$rows) {
                    foreach ($chunk as $c) {
                        $rows[] = ['broadcast_id' => $b->id, 'conversation_id' => $c->id, 'wa_id' => $c->wa_id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
                    }
                    WhatsAppBroadcastRecipient::query()->insertOrIgnore($rows);
                    $rows = [];
                });
            $b->forceFill([
                'test_size' => $testSize && $testSize > 0 ? $testSize : null,
                'status' => WhatsAppBroadcast::STATUS_SCHEDULED,
                'scheduled_at' => $at && $at->isFuture() ? $at : now(),
                'total' => WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->count(),
                'started_by_user_id' => $by->id,
            ])->save();
        });

        return $b->fresh();
    }

    /** Goes on after a test batch or a pause, if the number's quality allows offers again. */
    public function resume(WhatsAppBroadcast $b): WhatsAppBroadcast
    {
        if ($b->status !== WhatsAppBroadcast::STATUS_PAUSED) {
            throw new RuntimeException('Only a paused broadcast can continue.');
        }
        $gateway = NotificationGatewayConfig::query()->find($b->gateway_config_id);
        if (! $gateway || ! $this->health->allowsOffers($gateway)) {
            throw new RuntimeException('Meta rates this number below High right now, so offers stay paused. Try again when the rating is High.');
        }
        $b->forceFill([
            'status' => WhatsAppBroadcast::STATUS_SENDING,
            'paused_reason' => null,
            'test_passed_at' => $b->test_size ? ($b->test_passed_at ?? now()) : null,
        ])->save();

        return $b->fresh();
    }

    protected function pause(WhatsAppBroadcast $b, string $reason): void
    {
        $b->forceFill(['status' => WhatsAppBroadcast::STATUS_PAUSED, 'paused_reason' => Str::limit($reason, 245)])->save();
        Log::info("WhatsApp broadcast {$b->id} paused: {$reason}");
    }

    /**
     * What happened to a broadcast's messages. Meta reports sent, delivered,
     * read and failed per message; replies and STOPs come from the chats.
     * Meta does not say who blocked the number or reported it as spam: that
     * only shows in the number's quality rating.
     */
    public function report(WhatsAppBroadcast $b): array
    {
        $rows = WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)
            ->leftJoin('whatsapp_messages as m', 'm.wa_message_id', '=', 'whatsapp_broadcast_recipients.wa_message_id')
            ->get(['whatsapp_broadcast_recipients.conversation_id', 'whatsapp_broadcast_recipients.status as r_status', 'whatsapp_broadcast_recipients.error as r_error',
                'whatsapp_broadcast_recipients.sent_at', 'm.id as m_id', 'm.status as m_status', 'm.error as m_error']);
        $out = ['sent' => 0, 'delivered' => 0, 'read' => 0, 'failed' => 0, 'skipped' => 0, 'pending' => 0, 'replied' => 0, 'stopped' => 0, 'reasons' => []];
        $reasons = [];
        $sentConvs = [];
        foreach ($rows as $r) {
            if ($r->r_status === 'pending' || $r->r_status === 'skipped') {
                $out[$r->r_status]++;
                if ($r->r_status === 'skipped' && $r->r_error) {
                    $reasons[$r->r_error] = ($reasons[$r->r_error] ?? 0) + 1;
                }

                continue;
            }
            $state = $r->r_status === 'failed' ? 'failed' : ($r->m_status ?: 'sent');
            if ($state === 'failed') {
                $out['failed']++;
                $why = $this->failureLabel((string) ($r->m_error ?: $r->r_error));
                $reasons[$why] = ($reasons[$why] ?? 0) + 1;

                continue;
            }
            $out['sent']++;
            if (in_array($state, ['delivered', 'read'], true)) {
                $out['delivered']++;
            }
            if ($state === 'read') {
                $out['read']++;
            }
            $sentConvs[$r->conversation_id] = ['msg' => (int) $r->m_id, 'at' => $r->sent_at];
        }
        // A reply is a message the person wrote after the offer, within 3 days.
        foreach (array_chunk(array_keys($sentConvs), 500) as $ids) {
            $since = collect($ids)->map(fn ($id) => $sentConvs[$id]['at'])->filter()->min() ?? $b->started_at ?? now();
            WhatsAppMessage::query()->whereIn('conversation_id', $ids)->where('direction', WhatsAppMessage::IN)
                ->where('created_at', '>=', $since)->get(['id', 'conversation_id', 'created_at'])
                ->groupBy('conversation_id')
                ->each(function ($msgs, $convId) use ($sentConvs, &$out) {
                    $sent = $sentConvs[$convId];
                    $until = \Illuminate\Support\Carbon::parse($sent['at'] ?? now())->addDays(3);
                    if ($msgs->contains(fn ($m) => $m->id > $sent['msg'] && $m->created_at <= $until)) {
                        $out['replied']++;
                    }
                });
            $out['stopped'] += WhatsAppConversation::query()->whereIn('id', $ids)
                ->whereNotNull('opted_out_at')->where('opted_out_at', '>=', $since)->count();
        }
        arsort($reasons);
        $out['reasons'] = collect($reasons)->take(5)->map(fn ($n, $why) => ['reason' => $why, 'count' => $n])->values()->all();

        return $out;
    }

    public function failureLabel(string $error): string
    {
        if (preg_match('/\((\d{5,6})\)/', $error, $m) || preg_match('/\b(13\d{4})\b/', $error, $m)) {
            return self::FAILURE_LABELS[$m[1]] ?? 'Meta error '.$m[1];
        }

        return $error !== '' ? Str::limit($error, 80) : 'Not delivered';
    }

    public function cancel(WhatsAppBroadcast $b): WhatsAppBroadcast
    {
        if (in_array($b->status, [WhatsAppBroadcast::STATUS_DONE, WhatsAppBroadcast::STATUS_CANCELLED], true)) {
            return $b;
        }
        DB::transaction(function () use ($b) {
            WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->where('status', 'pending')->update(['status' => 'skipped', 'error' => 'Broadcast cancelled']);
            $b->forceFill(['status' => WhatsAppBroadcast::STATUS_CANCELLED, 'finished_at' => now()])->save();
        });

        return $b->fresh();
    }

    /**
     * The monthly spend limit was reached part way: the people not yet sent to
     * are skipped (with the reason), and the round counts as finished so a
     * regular offer still schedules its next round.
     */
    protected function stopForLimit(WhatsAppBroadcast $b): void
    {
        WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->where('status', 'pending')
            ->update(['status' => 'skipped', 'error' => 'Monthly WhatsApp spend limit reached', 'updated_at' => now()]);
        $b->forceFill(['status' => WhatsAppBroadcast::STATUS_DONE, 'finished_at' => now()])->save();
        Log::info("WhatsApp broadcast {$b->id} stopped: monthly spend limit reached.");
        $this->scheduleNextRound($b);
    }

    /** One pass of the every-minute run. Returns how many messages went out. */
    public function sendDue(int $limit = 600): int
    {
        $sent = 0;
        $due = WhatsAppBroadcast::query()->whereIn('status', [WhatsAppBroadcast::STATUS_SCHEDULED, WhatsAppBroadcast::STATUS_SENDING])
            ->where('scheduled_at', '<=', now())->orderBy('id')->get();
        foreach ($due as $b) {
            if ($sent >= $limit) {
                break;
            }
            $sent += $this->sendSome($b, $limit - $sent);
        }

        return $sent;
    }

    protected function sendSome(WhatsAppBroadcast $b, int $limit): int
    {
        $gateway = NotificationGatewayConfig::query()->find($b->gateway_config_id);
        if (! $gateway || ! $gateway->is_active || $gateway->provider !== MetaCloudClient::PROVIDER) {
            $this->cancel($b);

            return 0;
        }
        if ($b->status === WhatsAppBroadcast::STATUS_SCHEDULED) {
            $b->forceFill(['status' => WhatsAppBroadcast::STATUS_SENDING, 'started_at' => now()])->save();
        }
        if (! $this->spend->allowsMarketing($gateway->id)) {
            $this->stopForLimit($b);

            return 0;
        }
        if (! $this->health->allowsOffers($gateway)) {
            $this->pause($b, 'Paused because Meta rates this number below High. Continue when the rating is High again.');

            return 0;
        }
        if ($this->testBatchDone($b)) {
            return 0;
        }
        $gapDays = (int) config('whatsapp.broadcasts.min_days_between_offers', 3);

        $brand = TenantMailBranding::resolve($b->tenant_id ? \App\Domains\Tenancy\Models\Tenant::query()->find($b->tenant_id) : null)['brand_name'];
        $def = $this->catalogue->all()[$b->template_key] ?? null;
        $name = $this->catalogue->name($b->template_key);
        $count = 0;
        $tenant = $b->tenant_id ? \App\Domains\Tenancy\Models\Tenant::query()->find($b->tenant_id) : null;
        $site = rtrim((string) ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url')), '/');

        if ($b->test_size && ! $b->test_passed_at) {
            $limit = max(0, min($limit, $b->test_size - $b->sent - $b->failed));
        }
        $batch = WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->where('status', 'pending')->orderBy('id')->limit($limit)->get();
        foreach ($batch as $r) {
            $conv = WhatsAppConversation::query()->find($r->conversation_id);
            if (! $conv || ! $conv->canReceiveMarketing() || ! $def) {
                $r->forceFill(['status' => 'skipped', 'error' => 'No longer agreed to offers'])->save();

                continue;
            }
            if ($gapDays > 0 && WhatsAppBroadcastRecipient::query()->where('conversation_id', $conv->id)->where('broadcast_id', '!=', $b->id)
                ->where('status', 'sent')->where('sent_at', '>=', now()->subDays($gapDays))->exists()) {
                $r->forceFill(['status' => 'skipped', 'error' => "Got another offer in the last {$gapDays} days"])->save();

                continue;
            }
            $vars = (array) $b->values + [
                'customer_name' => Str::limit($conv->profile_name ?: (User::query()->whereKey($conv->user_id)->value('name') ?: 'there'), 40, ''),
                'brand_name' => $brand,
            ];
            $body = array_map(fn ($k) => (string) ($vars[$k] ?? ''), $this->catalogue->placeholders($def['body']));
            $buttons = $this->catalogue->sendButtons($def, $vars + ['manage_url' => $site.'/my-trips']);
            try {
                $id = $this->meta->sendTemplate($gateway, $conv->wa_id, $name, $this->catalogue->language(), $body, $buttons, false, self::headerFor($def, $vars));
                $text = $def['body'];
                foreach ($vars as $k => $v) {
                    $text = str_replace('{{'.$k.'}}', (string) $v, $text);
                }
                $this->conversations->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'template', 'body' => $text, 'template_name' => $name, 'event' => 'broadcast']);
                $r->forceFill(['status' => 'sent', 'wa_message_id' => $id, 'sent_at' => now()])->save();
                $b->increment('sent');
                $count++;
            } catch (Throwable $e) {
                $r->forceFill(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 290)])->save();
                $b->increment('failed');
                if (str_contains($e->getMessage(), self::META_USER_STOPPED_OFFERS)) {
                    $conv->forceFill(['opted_out_at' => now(), 'marketing_opt_in_at' => null])->save();
                }
                Log::info("WhatsApp broadcast {$b->id} to one chat failed: ".Str::limit($e->getMessage(), 200));
            }
            usleep((int) config('whatsapp.broadcasts.pause_microseconds', 100000)); // about 10 a second
            if ($count % 50 === 0 && $count > 0 && ! $this->spend->allowsMarketing($gateway->id)) {
                $this->stopForLimit($b);

                return $count;
            }
            $tried = $b->sent + $b->failed;
            if ($tried >= 50 && $b->failed / $tried > 0.2) {
                $this->pause($b, "Paused because {$b->failed} of {$tried} messages failed. Check the reasons below before you continue.");

                return $count;
            }
        }
        if ($this->testBatchDone($b->fresh())) {
            return $count;
        }

        if (! WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->where('status', 'pending')->exists()) {
            $b->forceFill(['status' => WhatsAppBroadcast::STATUS_DONE, 'finished_at' => now()])->save();
            $this->scheduleNextRound($b);
        }

        return $count;
    }

    /** After the test batch: pause and wait for a manager to press Continue. */
    protected function testBatchDone(WhatsAppBroadcast $b): bool
    {
        if (! $b->test_size || $b->test_passed_at || ($b->sent + $b->failed) < $b->test_size
            || ! WhatsAppBroadcastRecipient::query()->where('broadcast_id', $b->id)->where('status', 'pending')->exists()) {
            return false;
        }
        $this->pause($b, "Test batch of {$b->test_size} sent. Check that they were delivered and nobody sent STOP, then press Continue for the rest.");

        return true;
    }

    /**
     * A regular offer's next round: a copy with the same message and filters,
     * started by whoever started this round, at the next week or month. If
     * Meta has since stopped approving the template, the series ends here.
     */
    public function scheduleNextRound(WhatsAppBroadcast $b): ?WhatsAppBroadcast
    {
        $at = $b->nextRoundAt();
        $by = User::query()->find($b->started_by_user_id);
        if (! $at || ! $by || $by->status !== User::STATUS_ACTIVE) {
            return null;
        }
        $seriesId = $b->repeat_of_id ?? $b->id;
        if (WhatsAppBroadcast::query()->where('repeat_of_id', $seriesId)->where('id', '>', $b->id)->exists()) {
            return null; // already scheduled
        }
        // A round that ran late (server down) never lets the series pile up rounds in the past.
        $step = $b->replicate()->forceFill(['scheduled_at' => $at]);
        while ($at->isPast()) {
            $at = $step->nextRoundAt();
            $step->scheduled_at = $at;
        }
        $next = WhatsAppBroadcast::query()->create([
            'tenant_id' => $b->tenant_id,
            'gateway_config_id' => $b->gateway_config_id,
            'name' => $b->name,
            'template_key' => $b->template_key,
            'audience' => $b->audience,
            'values' => $b->values,
            'repeat' => $b->repeat,
            'repeat_of_id' => $seriesId,
            'status' => WhatsAppBroadcast::STATUS_DRAFT,
            'total' => 0,
            'created_by_user_id' => $b->created_by_user_id,
        ]);
        try {
            return $this->start($next, $by, $at, false);
        } catch (Throwable $e) {
            $next->forceFill(['status' => WhatsAppBroadcast::STATUS_CANCELLED, 'finished_at' => now()])->save();
            Log::info("WhatsApp regular offer {$seriesId} stopped: ".Str::limit($e->getMessage(), 200));

            return null;
        }
    }
}
