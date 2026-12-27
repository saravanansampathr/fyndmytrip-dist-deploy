<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Assistant\Guards\InjectionGuard;
use App\Domains\Assistant\Guards\SensitiveDataGuard;
use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Models\AssistantMessage;
use App\Domains\Assistant\Tools\BookingLookup;
use App\Domains\Assistant\Tools\FaqLookup;
use App\Domains\Assistant\Tools\Handoff;
use App\Domains\Assistant\Tools\KnowledgeBase;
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
        protected ?KnowledgeBase $knowledge = null,
    ) {
        $this->knowledge ??= new KnowledgeBase;
    }

    /**
     * @param  array{user?: ?User, site?: ?Tenant, language?: ?string, contact?: array}  $ctx
     *                                                                                         contact: what the channel already knows (WhatsApp/voice caller number).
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
        $rules = $this->withLastSearch($c, $text, $this->router->route($text));
        $plan = $rules + ['language' => null, 'reply' => null];
        $s = $rules['slots'] ?? [];

        $sure = match ($rules['intent']) {
            'money', 'human', 'greeting', 'thanks', 'insurance_info', 'search_cab', 'search_cruise', 'search_activity' => true,
            'booking_status' => ! empty($s['code']),
            'search_flight' => (! empty($s['from_code']) && ! empty($s['to_code']) && empty($s['guessed'])) || ! empty($rules['followup']),
            'search_bus' => ! empty($s['from']) && ! empty($s['to']),
            'search_hotel' => ! empty($s['city']),
            'search_holiday', 'faq' => true,
            'visa_info' => (bool) $this->visa->countryCode($s['country'] ?? null),
            default => false,
        };
        // Script languages other than English: the rules know only a few words.
        if (! in_array($lang, ['en', 'hi-Latn'], true) && in_array($rules['intent'], ['unknown', 'faq', 'visa_info'], true)) {
            $sure = false;
        }
        if ($sure || ! $this->planner->enabled()) {
            return $plan;
        }

        $ai = $this->planner->plan($text, $c->recentTurns(6), $this->brand($c), $c->channel, $c->state['last'] ?? null);
        if (! $ai) {
            return $plan;
        }
        // Money words found by the rules win over anything the AI says.
        if ($rules['intent'] === 'money') {
            return $plan;
        }
        // Keep what the rules found when the AI left a slot out.
        $ai['slots'] = $ai['slots'] + array_filter($s, fn ($v) => $v !== null && $v !== true);
        unset($ai['slots']['guessed']);

        return $ai;
    }

    /**
     * Read a message in the light of the customer's last search:
     *  - "tomorrow", "make it 11 jan", "for 2 people", "from chennai" change that search;
     *  - "what about by bus" keeps the cities and date;
     *  - "and flights from Mumbai" after hotels in Goa flies to Goa.
     */
    protected function withLastSearch(AssistantConversation $c, string $text, array $rules): array
    {
        $last = $c->state['last'] ?? null;
        if (! $last || empty($last['intent'])) {
            return $rules;
        }
        $li = $last['intent'];
        $ls = (array) ($last['slots'] ?? []);
        $intent = $rules['intent'];
        $s = $rules['slots'] ?? [];
        $prevTo = $ls['to'] ?? $ls['city'] ?? $ls['destination'] ?? null;

        if (in_array($intent, ['search_flight', 'search_bus'], true)) {
            if (empty($s['from']) && empty($s['to']) && ! empty($ls['from']) && ! empty($ls['to'])) {
                $s['from'] = $ls['from'];
                $s['to'] = $ls['to'];
                $s['date'] ??= $ls['date'] ?? null;
            } elseif (! empty($s['from']) && empty($s['to']) && $prevTo && $prevTo !== $s['from']) {
                $s['to'] = $prevTo;
                $s['date'] ??= $ls['date'] ?? null;
            } elseif (empty($s['from']) && ! empty($s['to']) && ! empty($ls['from']) && $ls['from'] !== $s['to']) {
                $s['from'] = $ls['from'];
            }
            unset($s['guessed']);

            return ['intent' => $intent, 'slots' => $this->withCodes($s)];
        }
        if ($intent === 'search_hotel' && empty($s['city']) && $prevTo) {
            $s['city'] = $prevTo;
            $s['date'] ??= $ls['date'] ?? null;

            return ['intent' => $intent, 'slots' => $s];
        }
        if ($intent === 'unknown' && in_array($li, IntentRouter::SEARCH_INTENTS, true)) {
            $f = $this->router->followUp($text, $li);
            unset($f['_change'], $f['from_code'], $f['to_code']);
            if (! $f) {
                return $rules;
            }
            if (isset($f['date']) && ! isset($f['check_out'])) {
                unset($ls['check_out']);
            }
            if (isset($f['date']) && isset($ls['return_date']) && $f['date'] > $ls['return_date']) {
                unset($ls['return_date']);
            }

            return ['intent' => $li, 'slots' => $this->withCodes(array_merge($ls, $f)), 'followup' => true];
        }

        return $rules;
    }

    /** Airport codes for the from/to names (Places list first, then the airports table). */
    protected function withCodes(array $s): array
    {
        foreach (['from', 'to'] as $k) {
            if (! empty($s[$k]) && empty($s[$k.'_code'])) {
                $s[$k.'_code'] = $this->search->airportCode($s[$k]);
            }
        }

        return $s;
    }

    protected function dispatch(AssistantConversation $c, array $plan, string $text, string $lang, ?User $user, ?Tenant $site, array $ctx): array
    {
        $intent = $plan['intent'];
        $slots = $plan['slots'] ?? [];
        $voice = $c->channel === AssistantConversation::CHANNEL_VOICE;
        $out = fn (string $reply, array $extra = []) => ['intent' => $intent, 'reply' => $reply] + $extra;

        switch ($intent) {
            case 'greeting':
                $name = $this->assistantName($c);
                $hello = str_ends_with($name, ' assistant') ? $this->replies->say('greeting', $lang, ['brand' => $this->brand($c)])
                    : $this->replies->say('greeting_named', $lang, ['brand' => $this->brand($c), 'name' => $name]);

                return $out($hello, ['quick_replies' => $this->starterChips()]);

            case 'thanks':
                return $out($this->replies->say('thanks', $lang));

            case 'money':
                $action = $slots['action'] ?? 'other';
                if (! empty($slots['code']) && ! $c->verified_booking_id) {
                    // Prove the booking first, so the team gets a ticket on it.
                    $this->setState($c, ['awaiting' => 'booking_contact', 'code' => $slots['code'], 'then' => 'handoff', 'reason' => $action]);

                    return $out($this->replies->say('money_handoff', $lang).' '.$this->replies->say('ask_booking_contact', $lang, ['code' => $slots['code']]), ['handoff' => true]);
                }

                return $this->startHandoff($c, $action, $lang, $user, $ctx, $this->replies->say('money_handoff', $lang).' ', $intent);

            case 'human':
                return $this->startHandoff($c, 'human', $lang, $user, $ctx, $this->replies->say('human', $lang).' ', $intent);

            case 'booking_status':
                if (empty($slots['code'])) {
                    $this->setState($c, ['awaiting' => 'booking_code']);

                    return $out($this->replies->say('ask_booking_code', $lang));
                }

                return $this->bookingStatus($c, $slots['code'], $lang, $user, $site, null);

            case 'search_flight':
            case 'search_bus':
                $slots = $intent === 'search_flight' ? $this->withCodes($slots) : $slots;
                $from = $slots['from'] ?? null;
                $to = $slots['to'] ?? null;
                $haveFrom = $intent === 'search_flight' ? ! empty($slots['from_code']) : (bool) $from;
                $haveTo = $intent === 'search_flight' ? ! empty($slots['to_code']) : (bool) $to;
                if (! empty($slots['guessed']) && (! $haveFrom || ! $haveTo)) {
                    return $this->fallback($c, $text, $lang, $plan);
                }
                if (! $haveFrom || ! $haveTo) {
                    $this->setState($c, ['awaiting' => 'slot', 'intent' => $intent, 'slots' => array_filter($slots, fn ($v) => $v !== null)]);
                    $key = match (true) {
                        $haveTo && ! $haveFrom => 'ask_from',
                        $haveFrom && ! $haveTo => 'ask_to',
                        default => 'ask_route',
                    };

                    return $out($this->replies->say($key, $lang, ['from' => $from, 'to' => $to, 'service' => $intent === 'search_flight' ? 'flying' : 'travelling']));
                }
                if ($intent === 'search_flight') {
                    $from = $this->search->cityName($slots['from_code'], $from);
                    $to = $this->search->cityName($slots['to_code'], $to);
                }
                $this->rememberSearch($c, $intent, $slots);
                if ($voice) {
                    return $out($this->replies->say('voice_search', $lang, ['service' => $intent === 'search_flight' ? 'flights' : 'buses']));
                }
                $date = ! empty($slots['date']) ? $this->replies->say('on_date', $lang, ['date' => date('d M', strtotime($slots['date']))]) : '';
                $extra = $this->tripExtras($slots, $lang);

                return $out($this->replies->say($intent === 'search_flight' ? 'flights_link' : 'buses_link', $lang, ['from' => $from, 'to' => $to, 'date' => $date]).$extra,
                    ['actions' => [$this->search->link($intent, $slots, $this->linkBase($c, $site))]]);

            case 'search_hotel':
                if (empty($slots['city'])) {
                    $this->setState($c, ['awaiting' => 'slot', 'intent' => $intent, 'slots' => array_filter($slots, fn ($v) => $v !== null)]);

                    return $out($this->replies->say('ask_hotel_city', $lang));
                }
                $slots['city'] = $this->search->placeName($slots['city']);
                $this->rememberSearch($c, $intent, $slots);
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
                $this->rememberSearch($c, $intent, $slots);
                $label = SearchLinks::SERVICES[$intent]['label'];
                if ($voice) {
                    return $out($this->replies->say('voice_search', $lang, ['service' => $label]));
                }

                return $out($this->replies->say('service_link', $lang, ['service' => $label]), ['actions' => [$this->search->link($intent, $slots, $this->linkBase($c, $site))]]);

            case 'insurance_info':
                return $out($this->replies->say('insurance_info', $lang), $voice ? [] : ['actions' => [$this->search->link($intent, [], $this->linkBase($c, $site))]]);

            case 'visa_info':
                // A general visa question ("is the visa fee refundable?") with no country we know.
                if (! $this->visa->countryCode($slots['country'] ?? null) && ! $this->visa->findIn($text) && count($this->knowledge->terms($text)) >= 3 && ($open = $this->openAnswer($c, $text, $lang, $site, $voice, 0.6))) {
                    return $out($open['reply'], $open['extra']);
                }

                return $this->visaAnswer($c, $slots['country'] ?? null, $lang, $site, $voice, $text);

            case 'faq':
                $hit = $this->faq->find($text, $site, $slots['topic'] ?? null);
                // The site's own FAQ answer first; then our standard answer for common questions.
                $topic = $slots['topic'] ?? null;
                if (! ($hit['answer'] ?? null) && in_array($topic, ['baggage', 'web_checkin', 'payment_methods', 'documents', 'safety', 'invoice'], true)) {
                    $chips = $topic === 'invoice' ? ['quick_replies' => [['label' => 'Talk to a person', 'text' => 'Talk to a person']]] : [];

                    return $out($this->replies->say('faq_'.$topic, $lang), $chips);
                }
                if ($hit && $hit['answer']) {
                    return $out($voice ? strip_tags($hit['answer']) : $hit['answer']);
                }
                // Our own FAQ, policy pages and built-in answers, worded by the AI when one is connected.
                if ($open = $this->openAnswer($c, $text, $lang, $site, $voice)) {
                    return $out($open['reply'], $open['extra']);
                }
                if ($hit && $hit['link'] && ! $voice) {
                    $hit['link']['url'] = $this->linkBase($c, $site).$hit['link']['url'];

                    return $out($this->replies->say('service_link', $lang, ['service' => mb_strtolower($hit['link']['label'])]), ['actions' => [$hit['link']]]);
                }

                return $this->fallback($c, $text, $lang, $plan, $site, false);

            case 'smalltalk':
                if (! empty($plan['reply'])) {
                    return $out($plan['reply']);
                }

                return $this->fallback($c, $text, $lang, $plan, $site);

            default:
                return $this->fallback($c, $text, $lang, $plan, $site);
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
            $this->setState($c, null);
            if (preg_match(IntentRouter::BOOKING_CODE, $text, $m)) {
                return $this->bookingStatus($c, strtoupper($m[0]), $lang, $user, $site, null);
            }

            return null;
        }

        if ($awaiting === 'booking_contact') {
            if (! $looksLikeContact) {
                $this->setState($c, null);

                return null;
            }

            return $this->bookingStatus($c, (string) $state['code'], $lang, $user, $site, $text, $state);
        }

        if ($awaiting === 'handoff_contact') {
            $contact = $this->handoff->parseContact($text);
            if (empty($contact['phone']) && empty($contact['email'])) {
                if (! in_array($newIntent, ['unknown', 'greeting', 'thanks'], true)) {
                    $this->setState($c, null);

                    return null;
                }
                $tries = (int) ($state['tries'] ?? 0) + 1;
                $this->setState($c, $tries >= 2 ? null : $state + ['tries' => $tries]);

                return ['intent' => 'handoff', 'reply' => $this->replies->say('handoff_bad_contact', $lang), 'handoff' => true];
            }
            $this->setState($c, null);
            $done = $this->handoff->create($c, (string) ($state['reason'] ?? 'other'), $contact);

            return ['intent' => 'handoff', 'reply' => $this->replies->say('handoff_done', $lang, [
                'ref' => $done['ref'], 'contact' => $contact['phone'] ?? $contact['email'],
            ]), 'handoff' => true, 'transfer' => $c->channel === AssistantConversation::CHANNEL_VOICE];
        }

        if ($awaiting === 'slot') {
            $this->setState($c, null);
            $intent = (string) ($state['intent'] ?? '');
            if ($newIntent !== 'unknown' && $newIntent !== $intent && ! in_array($newIntent, ['search_flight', 'search_bus', 'search_hotel', 'visa_info'], true)) {
                return null;
            }
            $bare = trim(preg_replace('/[^\p{L}\s.-]/u', '', $text) ?? '');
            if ($intent === 'visa_info') {
                $rules = $this->router->route($text);

                return $this->visaAnswer($c, $rules['slots']['country'] ?? ($bare ?: null), $lang, $site, $c->channel === AssistantConversation::CHANNEL_VOICE, $text);
            }
            // What they say now, added to what they said before ("flight to delhi" → "from chennai").
            $had = (array) ($state['slots'] ?? []);
            $now = $this->router->followUp($text, $intent);
            unset($now['_change']);
            if (in_array($intent, ['search_flight', 'search_bus'], true)) {
                $places = $this->router->details($this->router->normalise($text), $intent);
                // A single city answers whichever end was missing.
                if (empty($places['from']) xor empty($places['to'])) {
                    $city = $places['from'] ?? $places['to'];
                    $before = preg_match('/\bfrom\b/u', mb_strtolower($text)) ? 'from' : (preg_match('/\b(to|for)\b/u', mb_strtolower($text)) ? 'to' : null);
                    unset($now['from'], $now['to'], $now['from_code'], $now['to_code']);
                    if ($before === 'from' || ($before === null && empty($had['from']) && ! empty($had['to']))) {
                        $now['from'] = $city;
                    } else {
                        $now['to'] = $city;
                    }
                }
                $slots = $this->withCodes(array_merge(array_diff_key($had, array_flip(['from_code', 'to_code'])), array_filter($now, fn ($v) => $v !== null)));
                if (empty($slots['from']) || empty($slots['to'])) {
                    if (! $now) {
                        return null;
                    }
                }

                return $this->dispatch($c, ['intent' => $intent, 'slots' => $slots, 'language' => null, 'reply' => null], $text, $lang, $user, $site, $ctx);
            }
            if ($intent === 'search_hotel') {
                $slots = array_merge($had, array_filter($now, fn ($v) => $v !== null));
                if (empty($slots['city'])) {
                    $slots['city'] = $this->search->placeName($bare) ?: null;
                }
                if (empty($slots['city'])) {
                    return null;
                }

                return $this->dispatch($c, ['intent' => $intent, 'slots' => $slots, 'language' => null, 'reply' => null], $text, $lang, $user, $site, $ctx);
            }

            return null;
        }

        return null;
    }

    protected function bookingStatus(AssistantConversation $c, string $code, string $lang, ?User $user, ?Tenant $site, ?string $contactAnswer, array $state = []): array
    {
        if ($c->failed_lookups >= BookingLookup::MAX_FAILED) {
            $this->setState($c, null);

            return ['intent' => 'booking_status', 'reply' => $this->replies->say('booking_locked', $lang), 'quick_replies' => [['label' => 'Talk to a person', 'text' => 'Talk to a person']]];
        }

        $booking = $this->bookings->find($code, $site);
        $verified = $booking && ($this->bookings->ownedBy($booking, $user) || (int) $c->verified_booking_id === (int) $booking->id);

        if (! $verified && $contactAnswer === null) {
            // Ask for the email or mobile even when the code is wrong, so a
            // guesser can't tell which codes exist.
            $this->setState($c, ['awaiting' => 'booking_contact', 'code' => $code] + array_intersect_key($state, array_flip(['then', 'reason'])));

            return ['intent' => 'booking_status', 'reply' => $this->replies->say('ask_booking_contact', $lang, ['code' => $code])];
        }
        if (! $verified) {
            $verified = $booking && $this->bookings->contactMatches($booking, $contactAnswer);
            if (! $verified) {
                $c->update(['failed_lookups' => $c->failed_lookups + 1]);
                $this->setState($c, null);

                return ['intent' => 'booking_status', 'reply' => $this->replies->say($c->failed_lookups >= BookingLookup::MAX_FAILED ? 'booking_locked' : 'booking_not_found', $lang)];
            }
        }

        $c->update(['verified_booking_id' => $booking->id]);
        $this->setState($c, null);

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
            $this->setState($c, ['awaiting' => 'slot', 'intent' => 'visa_info']);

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
        $this->setState($c, ['awaiting' => 'handoff_contact', 'reason' => $reason]);

        return ['intent' => $intent, 'reply' => $prefix.$this->replies->say('ask_handoff_contact', $lang), 'handoff' => true];
    }

    /** " For 2 adults, 1 child, business class. Return on 17 Jan." when given. */
    protected function tripExtras(array $s, string $lang): string
    {
        $who = [];
        if (! empty($s['adults']) && ((int) $s['adults'] > 1 || ! empty($s['children']) || ! empty($s['infants']))) {
            $who[] = $s['adults'].' '.((int) $s['adults'] === 1 ? 'adult' : 'adults');
        }
        if (! empty($s['children'])) {
            $who[] = $s['children'].' '.((int) $s['children'] === 1 ? 'child' : 'children');
        }
        if (! empty($s['infants'])) {
            $who[] = $s['infants'].' '.((int) $s['infants'] === 1 ? 'infant' : 'infants');
        }
        $class = ['business' => 'business class', 'premium_economy' => 'premium economy', 'first' => 'first class'][$s['cabin_class'] ?? ''] ?? null;
        $parts = array_filter([$who ? implode(', ', $who) : null, $class]);
        $out = $parts ? ' '.$this->replies->say('trip_for', $lang, ['who' => implode(', ', $parts)]) : '';
        if (! empty($s['return_date'])) {
            $out .= ' '.$this->replies->say('trip_return', $lang, ['date' => date('d M', strtotime($s['return_date']))]);
        }

        return $out;
    }

    /**
     * Save what the bot waits for next, keeping the customer's last search
     * (state['last']) so "tomorrow" or "for 2 people" can change it later.
     */
    protected function setState(AssistantConversation $c, ?array $state): void
    {
        $last = $c->state['last'] ?? null;
        if ($last && ! array_key_exists('last', (array) $state)) {
            $state = (array) $state + ['last' => $last];
        }
        $c->update(['state' => $state ?: null]);
    }

    /** Remember a search the customer just made, for follow-ups. */
    protected function rememberSearch(AssistantConversation $c, string $intent, array $slots): void
    {
        $keep = array_intersect_key($slots, array_flip(['from', 'to', 'from_code', 'to_code', 'date', 'return_date', 'trip_type',
            'adults', 'children', 'infants', 'cabin_class', 'city', 'check_out', 'destination']));
        $state = (array) ($c->state ?? []);
        unset($state['unclear']);
        $state['last'] = ['intent' => $intent, 'slots' => array_filter($keep, fn ($v) => $v !== null && $v !== '')];
        $c->update(['state' => $state]);
    }

    /**
     * An answer to a question the tools don't cover: from the site's FAQ,
     * policy pages and built-in answers; with an AI connected, any traveller
     * question, using those as the only facts about the company.
     *
     * @return array{reply: string, extra: array}|null
     */
    protected function openAnswer(AssistantConversation $c, string $text, string $lang, ?Tenant $site, bool $voice, float $minScore = 0.0): ?array
    {
        $facts = $this->knowledge->search($text, $site);
        if ($minScore > 0 && ($facts[0]['score'] ?? 0) < $minScore) {
            return null;
        }
        $link = null;
        foreach ($facts as $f) {
            if ($f['link'] && $f['score'] >= 0.45) {
                $link = $f['link'];
                break;
            }
        }
        $extra = [];
        if ($link && ! $voice) {
            $link['url'] = $this->linkBase($c, $site).$link['url'];
            $extra['actions'] = [$link];
        }
        if ($this->planner->enabled()) {
            $reply = $this->planner->answer($text, $c->recentTurns(6), $this->brand($c), $this->assistantName($c), $c->channel, $facts, $lang);
            if ($reply) {
                return ['reply' => $reply, 'extra' => $extra + ['intent' => 'ai_answer']];
            }
        }
        $ready = $this->knowledge->answer($text, $site);
        if ($ready && in_array($lang, ['en', 'hi-Latn'], true)) {
            if ($ready['link'] && ! $voice) {
                $l = $ready['link'];
                $l['url'] = $this->linkBase($c, $site).$l['url'];
                $extra['actions'] = [$l];
            }

            return ['reply' => $ready['text'], 'extra' => $extra];
        }

        return null;
    }

    protected function fallback(AssistantConversation $c, string $text, string $lang, array $plan, ?Tenant $site = null, bool $tryOpen = true): array
    {
        if ($tryOpen && ($open = $this->openAnswer($c, $text, $lang, $site, $c->channel === 'voice'))) {
            return ['intent' => $open['extra']['intent'] ?? 'faq', 'reply' => $open['reply']] + array_diff_key($open['extra'], ['intent' => 1]);
        }
        $unclear = (int) ($c->state['unclear'] ?? 0) + 1;
        $chips = $this->starterChips();
        if ($unclear >= 3) {
            // Three misses in a row: offer a person rather than looping.
            $chips = [['label' => 'Talk to a person', 'text' => 'Talk to a person']];
        }
        $this->setState($c, ['unclear' => $unclear]);

        return ['intent' => 'unknown', 'reply' => $this->replies->say('fallback', $lang), 'quick_replies' => $chips];
    }

    protected function answer(AssistantConversation $c, AssistantMessage $userMsg, string $intent, string $reply, string $lang, array $out = []): array
    {
        if ($intent !== 'unknown' && ($c->state['unclear'] ?? null)) {
            $state = $c->state;
            unset($state['unclear']);
            $this->setState($c, $state ?: null);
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

    /**
     * The assistant's own name: the site's own name where a partner set one,
     * the platform's name (Admin → Travel assistant) on the main site, else
     * "<brand> assistant".
     */
    public function assistantName(AssistantConversation $c): string
    {
        $tenant = $c->tenant_id ? Tenant::query()->find($c->tenant_id) : null;
        $own = trim((string) ($tenant?->config['assistant_name'] ?? ''));
        if ($own !== '') {
            return $own;
        }
        $platform = trim((string) (app(AssistantSettings::class)->all()['name'] ?? ''));
        if ($platform !== '' && (! $tenant || $tenant->type === Tenant::TYPE_MASTER)) {
            return $platform;
        }

        return $this->brand($c).' assistant';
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
