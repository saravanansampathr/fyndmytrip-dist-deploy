<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Assistant\Guards\InjectionGuard;
use App\Domains\Assistant\Guards\SensitiveDataGuard;
use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Models\AssistantMessage;
use App\Domains\Assistant\Tools\BookingLookup;
use App\Domains\Assistant\Tools\FaqLookup;
use App\Domains\Assistant\Tools\Handoff;
use App\Domains\Assistant\Tools\SearchLinks;
use App\Domains\Assistant\Tools\VisaInfo;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * The travel assistant's brain, shared by every channel: the website widget,
 * the phone app, WhatsApp (wa.fyndmytrip.com) and voice calls. A channel
 * adapter only has to turn its input into text, call handle(), and show or
 * speak the reply.
 *
 * Order of every turn:
 *  1. SensitiveDataGuard masks card numbers, CVV, OTP, PINs, passwords and ID
 *     numbers. A card, CVV, OTP, PIN or password stops the turn with a safety
 *     note; the masked text is all that is ever stored.
 *  2. InjectionGuard flags attempts to re-program the bot (for staff review).
 *  3. A question the bot asked last time (booking email, contact for the
 *     team, a missing city) is answered first.
 *  4. IntentRouter (free rules) decides; the AI (if connected) is asked only
 *     when the rules are unsure. Money words found by the rules always win.
 *  5. The intent runs in our own code: search links, booking status (only
 *     after the email or mobile matches), visa facts, FAQ, or hand-off.
 *     Cancellations, refunds, changes and payments are always handed to a
 *     person; no tool here can move money or change a booking.
 */
class AssistantEngine
{
    public const MAX_INPUT = 600;

    public function __construct(
        protected SensitiveDataGuard $secrets,
        protected InjectionGuard $injection,
        protected LanguageDetector $languages,
        protected IntentRouter $router,
        protected AiPlanner $planner,
        protected Replies $replies,
        protected SearchLinks $search,
        protected BookingLookup $bookings,
        protected VisaInfo $visa,
        protected FaqLookup $faq,
        protected Handoff $handoff,
    ) {}

    /**
     * @param  array{user?: ?User, site?: ?Tenant, language?: ?string, contact?: array}  $ctx
     *         contact: what the channel already knows (WhatsApp/voice caller number).
     * @return array{conversation_id: string, reply: string, actions: array, quick_replies: array, handoff: bool, transfer: bool, language: string, intent: string, user_text: string}
     */
    public function handle(AssistantConversation $c, string $text, array $ctx = []): array
    {
        $text = trim(mb_substr($text, 0, self::MAX_INPUT));
        $user = $ctx['user'] ?? null;
        $site = $ctx['site'] ?? null;

        $scan = $this->secrets->scan($text);
        $clean = $this->injection->neutralise($scan['text']);
        $flagged = $this->injection->suspicious($text);
        $lang = $this->pickLanguage($c, $clean, $ctx['language'] ?? null);

        $userMsg = $this->store($c, 'user', $scan['text'], null, array_filter([
            'masked' => $scan['kinds'] ?: null, 'injection' => $flagged ?: null,
        ]));

        if ($scan['blocking']) {
            return $this->answer($c, $userMsg, 'blocked_secret', $this->replies->say('blocked_secret', $lang), $lang);
        }

        $out = $this->awaited($c, $clean, $lang, $user, $site, $ctx);
        if ($out === null) {
            $plan = $this->understand($c, $clean, $lang);
            if ($plan['language'] && ! ($ctx['language'] ?? null)) {
                $lang = $plan['language'];
                $c->update(['language' => $lang]);
            }
            $out = $this->dispatch($c, $plan, $clean, $lang, $user, $site, $ctx);
        }

        if ($scan['kinds'] && ! $scan['blocking']) {
            $out['reply'] = $this->replies->say('id_masked', $lang).' '.$out['reply'];
        }

        return $this->answer($c, $userMsg, $out['intent'], $out['reply'], $lang, $out);
    }

    /** Rules first; the AI only when the rules are unsure. */
    protected function understand(AssistantConversation $c, string $text, string $lang): array
    {
        $rules = $this->router->route($text);
        $plan = $rules + ['language' => null, 'reply' => null];

        $sure = match ($rules['intent']) {
            'money', 'human', 'greeting', 'thanks', 'insurance_info', 'search_cab', 'search_cruise', 'search_activity' => true,
            'booking_status' => ! empty($rules['slots']['code']),
            'search_flight' => ! empty($rules['slots']['from']) && ! empty($rules['slots']['to']) && empty($rules['slots']['guessed']),
            'search_bus' => ! empty($rules['slots']['from']) && ! empty($rules['slots']['to']),
            'search_hotel' => ! empty($rules['slots']['city']),
            'search_holiday' => true,
            'visa_info' => (bool) $this->visa->countryCode($rules['slots']['country'] ?? null),
            default => false,
        };
        // Script languages other than English: the rules know only a few words.
        if (! in_array($lang, ['en', 'hi-Latn'], true) && in_array($rules['intent'], ['unknown', 'faq', 'search_flight', 'search_bus', 'search_hotel', 'visa_info'], true)) {
            $sure = false;
        }
        if ($sure || ! $this->planner->enabled()) {
            return $plan;
        }

        $ai = $this->planner->plan($text, $c->recentTurns(5), $this->brand($c), $c->channel);
        if (! $ai) {
            return $plan;
        }
        // Money words found by the rules win over anything the AI says.
        if ($rules['intent'] === 'money') {
            return $plan;
        }
        // Keep what the rules found when the AI left a slot out.
        $ai['slots'] = $ai['slots'] + array_filter($rules['slots'] ?? [], fn ($v) => $v !== null && $v !== true);
        unset($ai['slots']['guessed']);

        return $ai;
    }

    protected function dispatch(AssistantConversation $c, array $plan, string $text, string $lang, ?User $user, ?Tenant $site, array $ctx): array
    {
        $intent = $plan['intent'];
        $slots = $plan['slots'] ?? [];
        $voice = $c->channel === AssistantConversation::CHANNEL_VOICE;
        $out = fn (string $reply, array $extra = []) => ['intent' => $intent, 'reply' => $reply] + $extra;

        switch ($intent) {
            case 'greeting':
                return $out($this->replies->say('greeting', $lang, ['brand' => $this->brand($c)]), ['quick_replies' => $this->starterChips()]);

            case 'thanks':
                return $out($this->replies->say('thanks', $lang));

            case 'money':
                $action = $slots['action'] ?? 'other';
                if (! empty($slots['code']) && ! $c->verified_booking_id) {
                    // Prove the booking first, so the team gets a ticket on it.
                    $c->update(['state' => ['awaiting' => 'booking_contact', 'code' => $slots['code'], 'then' => 'handoff', 'reason' => $action]]);

                    return $out($this->replies->say('money_handoff', $lang).' '.$this->replies->say('ask_booking_contact', $lang, ['code' => $slots['code']]), ['handoff' => true]);
                }

                return $this->startHandoff($c, $action, $lang, $user, $ctx, $this->replies->say('money_handoff', $lang).' ', $intent);

            case 'human':
                return $this->startHandoff($c, 'human', $lang, $user, $ctx, $this->replies->say('human', $lang).' ', $intent);

            case 'booking_status':
                if (empty($slots['code'])) {
                    $c->update(['state' => ['awaiting' => 'booking_code']]);

                    return $out($this->replies->say('ask_booking_code', $lang));
                }

                return $this->bookingStatus($c, $slots['code'], $lang, $user, $site, null);

            case 'search_flight':
            case 'search_bus':
                $from = $slots['from'] ?? null;
                $to = $slots['to'] ?? null;
                if ($intent === 'search_flight') {
                    $fa = $this->search->airport($from);
                    $ta = $this->search->airport($to);
                    if (! empty($slots['guessed']) && (! $fa || ! $ta)) {
                        return $this->fallback($c, $text, $lang, $plan);
                    }
                    if (! $fa || ! $ta) {
                        $c->update(['state' => ['awaiting' => 'slot', 'intent' => $intent]]);

                        return $out($this->replies->say('ask_route', $lang));
                    }
                    $slots['from_code'] = $fa->code;
                    $slots['to_code'] = $ta->code;
                    $from = $fa->city;
                    $to = $ta->city;
                } elseif (! $from || ! $to) {
                    $c->update(['state' => ['awaiting' => 'slot', 'intent' => $intent]]);

                    return $out($this->replies->say('ask_route', $lang));
                }
                if ($voice) {
                    return $out($this->replies->say('voice_search', $lang, ['service' => $intent === 'search_flight' ? 'flights' : 'buses']));
                }
                $date = ! empty($slots['date']) ? $this->replies->say('on_date', $lang, ['date' => date('d M', strtotime($slots['date']))]) : '';

                return $out($this->replies->say($intent === 'search_flight' ? 'flights_link' : 'buses_link', $lang, ['from' => $from, 'to' => $to, 'date' => $date]),
                    ['actions' => [$this->search->link($intent, $slots, $this->linkBase($c, $site))]]);

            case 'search_hotel':
                if (empty($slots['city'])) {
                    $c->update(['state' => ['awaiting' => 'slot', 'intent' => $intent]]);

                    return $out($this->replies->say('ask_hotel_city', $lang));
                }
                if ($voice) {
                    return $out($this->replies->say('voice_search', $lang, ['service' => 'hotels']));
                }
                $date = ! empty($slots['date']) ? $this->replies->say('on_date', $lang, ['date' => date('d M', strtotime($slots['date']))]) : '';

                return $out($this->replies->say('hotels_link', $lang, ['city' => ucwords($slots['city']), 'date' => $date]),
                    ['actions' => [$this->search->link($intent, $slots, $this->linkBase($c, $site))]]);

            case 'search_cab':
            case 'search_holiday':
            case 'search_cruise':
            case 'search_activity':
                $label = SearchLinks::SERVICES[$intent]['label'];
                if ($voice) {
                    return $out($this->replies->say('voice_search', $lang, ['service' => $label]));
                }

                return $out($this->replies->say('service_link', $lang, ['service' => $label]), ['actions' => [$this->search->link($intent, $slots, $this->linkBase($c, $site))]]);

            case 'insurance_info':
                return $out($this->replies->say('insurance_info', $lang), $voice ? [] : ['actions' => [$this->search->link($intent, [], $this->linkBase($c, $site))]]);

            case 'visa_info':
                return $this->visaAnswer($c, $slots['country'] ?? null, $lang, $site, $voice, $text);

            case 'faq':
                $hit = $this->faq->find($text, $site, $slots['topic'] ?? null);
                if ($hit && $hit['answer']) {
                    return $out($voice ? strip_tags($hit['answer']) : $hit['answer']);
                }
                if ($hit && $hit['link'] && ! $voice) {
                    $hit['link']['url'] = $this->linkBase($c, $site).$hit['link']['url'];

                    return $out($this->replies->say('service_link', $lang, ['service' => mb_strtolower($hit['link']['label'])]), ['actions' => [$hit['link']]]);
                }

                return $this->fallback($c, $text, $lang, $plan);

            case 'smalltalk':
                if (! empty($plan['reply'])) {
                    return $out($plan['reply']);
                }

                return $this->fallback($c, $text, $lang, $plan);

            default:
                return $this->fallback($c, $text, $lang, $plan);
        }
    }

    /** What the bot asked for last turn. Null = nothing awaited (or the customer moved on). */
    protected function awaited(AssistantConversation $c, string $text, string $lang, ?User $user, ?Tenant $site, array $ctx): ?array
    {
        $state = $c->state ?? [];
        $awaiting = $state['awaiting'] ?? null;
        if (! $awaiting) {
            return null;
        }
        $looksLikeContact = (bool) preg_match('/@|\d{10}|\d{5}[\s-]\d{5}/', $text);
        $newIntent = $this->router->route($text)['intent'];

        if ($awaiting === 'booking_code') {
            $c->update(['state' => null]);
            if (preg_match(IntentRouter::BOOKING_CODE, $text, $m)) {
                return $this->bookingStatus($c, strtoupper($m[0]), $lang, $user, $site, null);
            }

            return null;
        }

        if ($awaiting === 'booking_contact') {
            if (! $looksLikeContact) {
                $c->update(['state' => null]);

                return null;
            }

            return $this->bookingStatus($c, (string) $state['code'], $lang, $user, $site, $text, $state);
        }

        if ($awaiting === 'handoff_contact') {
            $contact = $this->handoff->parseContact($text);
            if (empty($contact['phone']) && empty($contact['email'])) {
                if (! in_array($newIntent, ['unknown', 'greeting', 'thanks'], true)) {
                    $c->update(['state' => null]);

                    return null;
                }
                $tries = (int) ($state['tries'] ?? 0) + 1;
                $c->update(['state' => $tries >= 2 ? null : $state + ['tries' => $tries]]);

                return ['intent' => 'handoff', 'reply' => $this->replies->say('handoff_bad_contact', $lang), 'handoff' => true];
            }
            $c->update(['state' => null]);
            $done = $this->handoff->create($c, (string) ($state['reason'] ?? 'other'), $contact);

            return ['intent' => 'handoff', 'reply' => $this->replies->say('handoff_done', $lang, [
                'ref' => $done['ref'], 'contact' => $contact['phone'] ?? $contact['email'],
            ]), 'handoff' => true, 'transfer' => $c->channel === AssistantConversation::CHANNEL_VOICE];
        }

        if ($awaiting === 'slot') {
            $c->update(['state' => null]);
            $intent = (string) ($state['intent'] ?? '');
            if ($newIntent !== 'unknown' && $newIntent !== $intent && ! in_array($newIntent, ['search_flight', 'search_bus', 'search_hotel', 'visa_info'], true)) {
                return null;
            }
            $rules = $this->router->route($text);
            $slots = $rules['slots'];
            unset($slots['guessed']);
            if ($intent === 'visa_info') {
                return $this->visaAnswer($c, $slots['country'] ?? (trim(preg_replace('/[^\p{L}\s.-]/u', '', $text) ?? '') ?: null), $lang, $site, $c->channel === AssistantConversation::CHANNEL_VOICE, $text);
            }
            if ($intent === 'search_hotel' && empty($slots['city'])) {
                $slots['city'] = trim(preg_replace('/[^\p{L}\s.-]/u', '', $text) ?? '') ?: null;
            }
            if (in_array($intent, ['search_flight', 'search_bus'], true) && (empty($slots['from']) || empty($slots['to']))) {
                return null;
            }

            return $this->dispatch($c, ['intent' => $intent, 'slots' => $slots, 'language' => null, 'reply' => null], $text, $lang, $user, $site, $ctx);
        }

        return null;
    }

    protected function bookingStatus(AssistantConversation $c, string $code, string $lang, ?User $user, ?Tenant $site, ?string $contactAnswer, array $state = []): array
    {
        if ($c->failed_lookups >= BookingLookup::MAX_FAILED) {
            $c->update(['state' => null]);

            return ['intent' => 'booking_status', 'reply' => $this->replies->say('booking_locked', $lang), 'quick_replies' => [['label' => 'Talk to a person', 'text' => 'Talk to a person']]];
        }

        $booking = $this->bookings->find($code, $site);
        $verified = $booking && ($this->bookings->ownedBy($booking, $user) || (int) $c->verified_booking_id === (int) $booking->id);

        if (! $verified && $contactAnswer === null) {
            // Ask for the email or mobile even when the code is wrong, so a
            // guesser can't tell which codes exist.
            $c->update(['state' => ['awaiting' => 'booking_contact', 'code' => $code] + array_intersect_key($state, array_flip(['then', 'reason']))]);

            return ['intent' => 'booking_status', 'reply' => $this->replies->say('ask_booking_contact', $lang, ['code' => $code])];
        }
        if (! $verified) {
            $verified = $booking && $this->bookings->contactMatches($booking, $contactAnswer);
            if (! $verified) {
                $c->update(['failed_lookups' => $c->failed_lookups + 1, 'state' => null]);

                return ['intent' => 'booking_status', 'reply' => $this->replies->say($c->failed_lookups >= BookingLookup::MAX_FAILED ? 'booking_locked' : 'booking_not_found', $lang)];
            }
        }

        $c->update(['verified_booking_id' => $booking->id, 'state' => null]);

        // A money request that waited for the booking check now goes to the team as a ticket.
        if (($state['then'] ?? null) === 'handoff') {
            $done = $this->handoff->create($c, (string) ($state['reason'] ?? 'other'));

            return ['intent' => 'handoff', 'reply' => $this->replies->say('handoff_done_ticket', $lang, ['ref' => $done['ref'], 'code' => $booking->booking_code]), 'handoff' => true, 'transfer' => $c->channel === AssistantConversation::CHANNEL_VOICE];
        }

        $s = $this->bookings->summary($booking);
        $reply = $this->replies->say('booking_status', $lang, [
            'code' => $s['code'], 'service' => $s['service'], 'status' => $s['status'],
            'travel' => $s['travel_date'] ? $this->replies->say('travel_on', $lang, ['date' => $s['travel_date']]) : '',
            'refund' => $s['refund'] ? $this->replies->say('refund_line', $lang, ['amount' => $s['refund']['amount'], 'refund_status' => $s['refund']['status']]) : '',
        ]);
        $actions = $c->channel === AssistantConversation::CHANNEL_VOICE ? [] : [['label' => 'Open My trips', 'url' => $this->linkBase($c, $site).'/my-bookings']];

        return ['intent' => 'booking_status', 'reply' => $reply, 'actions' => $actions];
    }

    protected function visaAnswer(AssistantConversation $c, ?string $country, string $lang, ?Tenant $site, bool $voice, string $text = ''): array
    {
        // The words after "visa" may not be the country ("dubai visa fee"): look through the whole message too.
        $found = $text !== '' && ! ($country && $this->visa->countryCode($country)) ? $this->visa->findIn($text) : null;
        if ($found) {
            $country = $found;
        }
        if (! $country) {
            $c->update(['state' => ['awaiting' => 'slot', 'intent' => 'visa_info']]);

            return ['intent' => 'visa_info', 'reply' => $this->replies->say('visa_ask_country', $lang)];
        }
        $code = $this->visa->countryCode($country);
        if (! $code) {
            return ['intent' => 'visa_info', 'reply' => $this->replies->say('visa_unknown', $lang, ['country' => ucwords($country)]),
                'quick_replies' => [['label' => 'Talk to a person', 'text' => 'Talk to a person']]];
        }
        $f = $this->visa->facts($code);
        $money = fn (?float $v) => $v === null ? $this->replies->say('fee_on_request', $lang) : '₹'.number_format($v, 0);
        $reply = $this->replies->say('visa_info', $lang, [
            'country' => $f['country'], 'types' => $f['types'], 'fee' => $money($f['fee']), 'service' => $money($f['service']),
            'processing' => $f['processing'] ? $this->replies->say('visa_processing', $lang, ['processing' => $f['processing']]) : '',
        ]);

        return ['intent' => 'visa_info', 'reply' => $reply, 'actions' => $voice ? [] : [$this->search->link('visa_info', ['country_code' => $code], $this->linkBase($c, $site))]];
    }

    protected function startHandoff(AssistantConversation $c, string $reason, string $lang, ?User $user, array $ctx, string $prefix, string $intent): array
    {
        $voice = $c->channel === AssistantConversation::CHANNEL_VOICE;
        if ($c->status === AssistantConversation::STATUS_HANDOFF && ($c->lead_id || $c->support_ticket_id)) {
            return ['intent' => $intent, 'reply' => $this->replies->say('closed', $lang), 'handoff' => true, 'transfer' => $voice];
        }
        $known = array_filter((array) ($ctx['contact'] ?? []));
        if ($user && ! $user->is_guest) {
            $known += array_filter(['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone]);
        }
        if ($c->verified_booking_id || ! empty($known['phone']) || ! empty($known['email'])) {
            $done = $this->handoff->create($c, $reason, $known);
            $key = $done['type'] === 'ticket' ? 'handoff_done_ticket' : 'handoff_done';

            return ['intent' => $intent, 'reply' => $prefix.$this->replies->say($key, $lang, [
                'ref' => $done['ref'], 'code' => $done['code'] ?? '', 'contact' => $known['phone'] ?? $known['email'] ?? '',
            ]), 'handoff' => true, 'transfer' => $voice];
        }
        $c->update(['state' => ['awaiting' => 'handoff_contact', 'reason' => $reason]]);

        return ['intent' => $intent, 'reply' => $prefix.$this->replies->say('ask_handoff_contact', $lang), 'handoff' => true];
    }

    protected function fallback(AssistantConversation $c, string $text, string $lang, array $plan): array
    {
        $unclear = (int) ($c->state['unclear'] ?? 0) + 1;
        $chips = $this->starterChips();
        if ($unclear >= 3) {
            // Three misses in a row: offer a person rather than looping.
            $chips = [['label' => 'Talk to a person', 'text' => 'Talk to a person']];
        }
        $c->update(['state' => ['unclear' => $unclear]]);

        return ['intent' => 'unknown', 'reply' => $this->replies->say('fallback', $lang), 'quick_replies' => $chips];
    }

    protected function answer(AssistantConversation $c, AssistantMessage $userMsg, string $intent, string $reply, string $lang, array $out = []): array
    {
        if ($intent !== 'unknown' && ($c->state['unclear'] ?? null)) {
            $state = $c->state;
            unset($state['unclear']);
            $c->update(['state' => $state ?: null]);
        }
        $userMsg->update(['intent' => $intent]);
        $actions = array_values(array_filter((array) ($out['actions'] ?? [])));
        $this->store($c, 'assistant', $reply, $intent, array_filter(['actions' => $actions ?: null, 'handoff' => ($out['handoff'] ?? false) ?: null]));

        return [
            'conversation_id' => $c->uuid,
            'reply' => $reply,
            'actions' => $actions,
            'quick_replies' => array_values((array) ($out['quick_replies'] ?? [])),
            'handoff' => (bool) ($out['handoff'] ?? false),
            'transfer' => (bool) ($out['transfer'] ?? false),
            'language' => $lang,
            'intent' => $intent,
            // What was stored for the customer's own message (secrets masked), so the chat can show that.
            'user_text' => $userMsg->text,
        ];
    }

    protected function store(AssistantConversation $c, string $role, string $text, ?string $intent, array $meta = []): AssistantMessage
    {
        $m = AssistantMessage::query()->create(['conversation_id' => $c->id, 'role' => $role, 'text' => $text, 'intent' => $intent, 'meta' => $meta ?: null]);
        $c->forceFill(['message_count' => $c->message_count + 1, 'last_message_at' => now()])->save();

        return $m;
    }

    protected function pickLanguage(AssistantConversation $c, string $text, ?string $requested): string
    {
        $lang = ($requested && array_key_exists($requested, LanguageDetector::SUPPORTED))
            ? $requested
            : $this->languages->detect($text, $c->language ?: 'en');
        if ($lang !== $c->language) {
            $c->update(['language' => $lang]);
        }

        return $lang;
    }

    public function brand(AssistantConversation $c): string
    {
        $tenant = $c->tenant_id ? Tenant::query()->find($c->tenant_id) : null;
        $name = $tenant && $tenant->type !== Tenant::TYPE_MASTER ? (string) $tenant->name : (string) config('app.name');

        return trim(preg_replace('/\s*\((master|default)\)\s*$/i', '', $name) ?? $name) ?: 'FyndMyTrip';
    }

    /** Web and app get links on the customer's own site; WhatsApp needs full links too. */
    protected function linkBase(AssistantConversation $c, ?Tenant $site): string
    {
        if ($c->channel === AssistantConversation::CHANNEL_WEB) {
            return '';
        }
        $site ??= $c->tenant_id ? Tenant::query()->find($c->tenant_id) : null;
        $domain = $site?->custom_domain;

        return $domain ? 'https://'.$domain : rtrim((string) config('app.frontend_url'), '/');
    }

    public function starterChips(): array
    {
        return [
            ['label' => 'Search flights', 'text' => 'I want to search flights'],
            ['label' => 'Check my booking', 'text' => 'Check my booking status'],
            ['label' => 'Visa help', 'text' => 'I need a visa'],
            ['label' => 'Talk to a person', 'text' => 'Talk to a person'],
        ];
    }
}
