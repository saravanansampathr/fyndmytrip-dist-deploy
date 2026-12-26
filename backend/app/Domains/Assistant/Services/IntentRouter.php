<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Assistant\Tools\Places;
use Carbon\Carbon;

/**
 * Free, rule-based understanding (no AI needed): English with typos,
 * Hinglish, and the common Hindi and Tamil words. The AI planner (AiPlanner)
 * returns the same shape, so the engine treats both the same way and every
 * action still goes through our own checks.
 *
 * Steps for each message:
 *  1. normalise(): lower case, common misspellings and short forms fixed
 *     ("fligt" → flight, "tmrw" → tomorrow, "tkt" → ticket).
 *  2. Money actions and "talk to a person" are checked first; they always
 *     go to the team.
 *  3. The service (flight, bus, hotel...) is decided from its words.
 *  4. Details are read: cities and airports (Places), dates, return date,
 *     travellers, cabin class, hotel nights.
 *
 * Result: ['intent' => string, 'slots' => array]
 */
class IntentRouter
{
    public const INTENTS = [
        'greeting', 'thanks', 'human', 'money', 'booking_status',
        'search_flight', 'search_hotel', 'search_bus', 'search_cab', 'search_holiday',
        'search_cruise', 'search_activity', 'insurance_info', 'visa_info', 'faq', 'smalltalk', 'unknown',
    ];

    public const SEARCH_INTENTS = ['search_flight', 'search_bus', 'search_hotel', 'search_holiday', 'search_cab', 'search_cruise', 'search_activity'];

    public const BOOKING_CODE = '/\bFMT[A-Z]{2}\d{8,}\b/i';

    /** Short forms and misspellings customers type, fixed before anything else. */
    private const FIXES = [
        'tmrw' => 'tomorrow', 'tmr' => 'tomorrow', 'tmrow' => 'tomorrow', 'tomm' => 'tomorrow', 'tommorow' => 'tomorrow',
        'tommorrow' => 'tomorrow', 'tomorow' => 'tomorrow', '2moro' => 'tomorrow', '2mrw' => 'tomorrow', 'tomarrow' => 'tomorrow',
        'tkt' => 'ticket', 'tkts' => 'tickets', 'tix' => 'tickets', 'flt' => 'flight', 'flts' => 'flights', 'pls' => 'please',
        'plz' => 'please', 'ppl' => 'people', 'pax' => 'people', 'bkng' => 'booking', 'htl' => 'hotel', 'viza' => 'visa',
        'vissa' => 'visa', 'visaa' => 'visa', 'wanna' => 'want to', 'u' => 'you', 'ur' => 'your', 'r' => 'are', 'thx' => 'thanks',
        'thnx' => 'thanks', 'thanku' => 'thank you', 'ty' => 'thanks', 'hostel' => 'hotel', 'homestay' => 'hotel',
        'lugage' => 'luggage', 'bagage' => 'baggage', 'baggages' => 'baggage', 'luggages' => 'luggage',
    ];

    /** Words checked for one wrong letter (two for long words): "fligt", "hotal", "cancle", "insurence". */
    private const VOCAB = ['flight', 'flights', 'hotel', 'hotels', 'ticket', 'tickets', 'booking', 'bookings', 'cancel',
        'cancellation', 'refund', 'insurance', 'baggage', 'luggage', 'tomorrow', 'status', 'payment', 'package', 'packages',
        'holiday', 'holidays', 'resort', 'cruise', 'airport', 'passport', 'reschedule', 'invoice'];

    /** Real words that must not be "corrected" into a vocabulary word. */
    private const KEEP = ['flights', 'right', 'night', 'light', 'might', 'sight', 'eight', 'height', 'weight', 'tight',
        'fright', 'hotels', 'hostels', 'motel', 'cancer', 'camel', 'rebound', 'refine', 'statue', 'stats', 'state',
        'states', 'pocket', 'rocket', 'picket', 'cricket', 'bookin', 'looking', 'cooking', 'baggy', 'cruiser'];

    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9];

    public function __construct(protected ?Places $places = null)
    {
        $this->places ??= new Places;
    }

    public function route(string $text): array
    {
        $t = $this->normalise($text);
        $code = preg_match(self::BOOKING_CODE, $text, $m) ? strtoupper($m[0]) : null;

        // Money actions on a booking always go to a person. A question about
        // the policy itself ("what is your cancellation policy") is an FAQ.
        $money = $this->moneyAction($t);
        $policyQuestion = (bool) preg_match('/\b(policy|policies|rules?|charges?|fees?|how (much|long|many|do|does|can)|when will|kitna|kitne|niyam)\b|नियम|शुल्क|கட்டணம்|விதி/u', $t);
        $personal = (bool) preg_match('/\b(my|mera|meri|mere|i want|i need|please|want to|status|not (received|got|come)|where is|karo|kar do|chahiye)\b|मेरा|मेरी|என்|எனது/u', $t);
        if ($money && (! $policyQuestion || $code || $personal)) {
            return ['intent' => 'money', 'slots' => ['action' => $money, 'code' => $code]];
        }
        if ($this->wantsPerson($t)) {
            return ['intent' => 'human', 'slots' => []];
        }
        if (! $code && preg_match('/\binsurance\b|बीमा|इंश्योरेंस|காப்பீடு/u', $t)) {
            return ['intent' => 'insurance_info', 'slots' => []];
        }
        if ($code || preg_match('/\b(booking|ticket|pnr|trip|e-?ticket)\b.{0,25}\b(status|confirmed|confirm|where|kya hua|kahan|details?|email|mail|not (received|got))\b|\bstatus\b.{0,20}\b(booking|ticket|pnr|trip)\b|\b(my|mera|meri) (booking|ticket|trip|e-?ticket)s?\b|\bwhere is my\b|\bcheck (my )?booking\b|\b(is|has|was) my (flight|bus|hotel|booking|ticket|trip|room)\b.{0,25}\b(confirmed|booked|done|cancelled|on time)\b|बुकिंग|टिकट (कहाँ|स्टेटस)|முன்பதிவு/u', $t)) {
            return ['intent' => 'booking_status', 'slots' => ['code' => $code]];
        }

        if ($policyQuestion && $money) {
            return ['intent' => 'faq', 'slots' => ['topic' => $money === 'cancel' ? 'cancellation' : 'refund']];
        }

        if (preg_match('/\bvisa\b|वीज़ा|वीजा|விசா/u', $t)) {
            return ['intent' => 'visa_info', 'slots' => ['country' => $this->afterWord($t, ['visa for', 'visa to', 'for', 'to', 'visa'])]];
        }
        if (preg_match('/\binsurance\b|बीमा|इंश्योरेंस|காப்பீடு/u', $t)) {
            return ['intent' => 'insurance_info', 'slots' => []];
        }

        $faq = $this->faqTopic($t);
        if ($faq) {
            return ['intent' => 'faq', 'slots' => ['topic' => $faq]];
        }

        $service = $this->service($t);
        if ($service) {
            return ['intent' => $service, 'slots' => $this->details($t, $service)];
        }

        // "Delhi to Mumbai" with no service word: most people mean flights.
        $d = $this->details($t, 'search_flight');
        if (! empty($d['from']) && ! empty($d['to'])) {
            return ['intent' => 'search_flight', 'slots' => $d + ['guessed' => true]];
        }

        if (preg_match('/^(hi+|hello+|hey+|helo|namaste|namaskar|namaskaram|vanakk?am|vanakom|good (morning|afternoon|evening)|hai)\b|^नमस्ते|^வணக்கம்/u', $t)) {
            return ['intent' => 'greeting', 'slots' => []];
        }
        if (preg_match('/^(ok |okay |great |)?(thanks|thank you|thank u|dhanyavad|dhanyawad|shukriya|nandri|nanri)\b|धन्यवाद|शुक्रिया|நன்றி/u', $t)) {
            return ['intent' => 'thanks', 'slots' => []];
        }

        return ['intent' => 'unknown', 'slots' => []];
    }

    /**
     * Details in a message that is not a new request on its own: "tomorrow",
     * "for 2 people", "from chennai", "return on 15th". The engine adds them
     * to the search the customer just made.
     */
    public function followUp(string $text, string $intent): array
    {
        $t = $this->normalise($text);
        $d = array_filter($this->details($t, $intent), fn ($v) => $v !== null && $v !== []);
        if (preg_match('/\b(make it|change it to|instead|what about|how about|and|also|same)\b/u', $t)) {
            $d['_change'] = true;
        }

        return $d;
    }

    /** Lower case, short forms and one-letter typos in key words fixed. */
    public function normalise(string $text): string
    {
        $t = $this->places->norm($text);
        $t = preg_replace('/\b(\d+)(st|nd|rd|th)\b/u', '$1', $t) ?? $t;
        $t = preg_replace('/\bweb ?check ?-?in\b/u', 'web check-in', $t) ?? $t;

        return preg_replace_callback('/[a-z0-9]+/u', function ($m) {
            $w = $m[0];
            if (isset(self::FIXES[$w])) {
                return self::FIXES[$w];
            }
            $len = strlen($w);
            if ($len < 5 || in_array($w, self::KEEP, true) || in_array($w, self::VOCAB, true) || ctype_digit($w)) {
                return $w;
            }
            $max = $len >= 8 ? 2 : 1;
            foreach (self::VOCAB as $v) {
                if ((abs(strlen($v) - $len) <= $max && levenshtein($w, $v) <= $max) || $this->swapped($w, $v)) {
                    return $v;
                }
            }

            return $w;
        }, $t) ?? $t;
    }

    /** Two neighbouring letters swapped: "cancle" for cancel, "hotle" for hotel. */
    protected function swapped(string $a, string $b): bool
    {
        if (strlen($a) !== strlen($b) || $a === $b) {
            return false;
        }
        $diff = [];
        for ($i = 0; $i < strlen($a); $i++) {
            if ($a[$i] !== $b[$i]) {
                $diff[] = $i;
            }
        }

        return count($diff) === 2 && $diff[1] === $diff[0] + 1 && $a[$diff[0]] === $b[$diff[1]] && $a[$diff[1]] === $b[$diff[0]];
    }

    /** cancel | refund | change | payment | wallet | null */
    public function moneyAction(string $t): ?string
    {
        return match (true) {
            (bool) preg_match('/\b(refund|refunds|money back|paise? wapas|paisa wapas|chargeback)\b|रिफ़ंड|रिफंड|पैसे वापस|பணத்திருப்பம்|பணம் திரும்ப/u', $t) => 'refund',
            (bool) preg_match('/\b(cancel|cancellation|cancelled)\b|रद्द|कैंसिल|ரத்து/u', $t) => 'cancel',
            (bool) preg_match('/\b(reschedule|change (the |my )?(date|flight|name|travel|time|booking|passenger)|change .{0,20}\bname|date change|name (correction|change)|correct (my |the )?name|spelling mistake|postpone|prepone)\b|तारीख बदल|தேதி மாற்ற/u', $t) => 'change',
            (bool) preg_match('/\b(payment (failed|issue|problem|declined|pending|stuck)|money (deducted|debited|cut)|amount (deducted|debited)|charged (twice|two times|double)|double charged|paid but|pay (for|my) booking)\b|पैसे कट|பணம் கழிந்த/u', $t) => 'payment',
            (bool) preg_match('/\b(wallet|top ?up|recharge my wallet|credit limit|add money)\b|वॉलेट/u', $t) => 'wallet',
            default => null,
        };
    }

    protected function wantsPerson(string $t): bool
    {
        return (bool) preg_match(
            '/\b(talk|speak|chat|connect|baat)\b.{0,25}\b(human|person|agent|executive|someone|somebody|team|staff|customer care|support|insaan|real)\b'
            .'|\b(human|person|agent|insaan|executive)\b.{0,15}\b(se )?(baat|talk|speak)\b|\b(call me|call back|callback|customer care|customer support|real person|live agent|baat karao|baat karni)\b'
            .'|एजेंट|किसी से बात|बात करनी|பேச வேண்டும்|பேசணும்|முகவர்|அழைக்கவும்/u',
            $t
        );
    }

    protected function faqTopic(string $t): ?string
    {
        return match (true) {
            (bool) preg_match('/\b(baggage|luggage|cabin bag|check-?in bag|kg allowed|how many kg)\b/u', $t) => 'baggage',
            (bool) preg_match('/\bweb check-in\b|\bcheck in online\b|\bonline check-?in\b|\bboarding pass\b/u', $t) => 'web_checkin',
            (bool) preg_match('/\b(payment (methods?|options?|modes?)|pay (by|with|using|through)|upi|emi|credit cards?|debit cards?|(accept|take) cards?|net ?banking|gpay|phonepe|paytm|amex|rupay)\b/u', $t) => 'payment_methods',
            (bool) preg_match('/\b(documents?|id proof|id card|aadhaa?r|what (id|proof))\b/u', $t) && ! preg_match('/\bvisa\b/u', $t) => 'documents',
            (bool) preg_match('/\b(gst|invoice|tax bill|bill copy)\b/u', $t) => 'invoice',
            (bool) preg_match('/\b(genuine|legit|legitimate|fraud|scam|fake)\b/u', $t),
            (bool) preg_match('/\b(safe|secure|trust(ed)?|reliable)\b/u', $t) && preg_match('/\b(pay|payment|site|website|app|you|book|booking|company)\b/u', $t) => 'safety',
            (bool) preg_match('/\b(contact|phone number|email address|your (number|email|address)|office address|where are you located)\b/u', $t) => 'contact',
            (bool) preg_match('/\b(privacy|personal data)\b/u', $t) => 'privacy',
            (bool) preg_match('/\b(terms|conditions)\b/u', $t) => 'terms',
            default => null,
        };
    }

    /** Which search the message is about, from its words, or null. */
    protected function service(string $t): ?string
    {
        $bus = '/\b(bus|buses|volvo|sleeper|seater|ksrtc|tnstc|setc|redbus)\b|बस|பேருந்து|பஸ்/u';
        $flight = '/\b(flights?|fly|flying|air ?tickets?|airfare|plane|aeroplane|airline|udaan)\b|फ्लाइट|फ़्लाइट|विमान|हवाई|விமான/u';

        return match (true) {
            (bool) preg_match($flight, $t) => 'search_flight',
            (bool) preg_match($bus, $t) => 'search_bus',
            (bool) preg_match('/\b(hotels?|stay|rooms?|resorts?|accommodation|lodge|villa|star hotel)\b|होटल|ஹோட்டல்|தங்கும்/u', $t) => 'search_hotel',
            (bool) preg_match('/\b(cabs?|taxi|car rental|rent a car|airport (pickup|drop|transfer)|outstation|chauffeur)\b|टैक्सी|கேப்|டாக்ஸி/u', $t) => 'search_cab',
            (bool) preg_match('/\b(cruise|cruises|ship)\b|क्रूज/u', $t) => 'search_cruise',
            (bool) preg_match('/\b(activity|activities|things to do|sightseeing|safari|theme park|water park|scuba|snorkell?ing|skydiving|burj khalifa|show tickets|entry tickets?|tickets? for|studios|museum|zoo|aquarium|attractions?|amusement park|disneyland|ferrari world)\b/u', $t) => 'search_activity',
            (bool) preg_match('/\b(holiday|holidays|package|packages|tour|tours|honeymoon|vacation|getaway|itinerary)\b|हॉलिडे|पैकेज|சுற்றுலா/u', $t) => 'search_holiday',
            // "ticket from Delhi to Dubai": a ticket between two airports is a flight.
            (bool) preg_match('/\btickets?\b/u', $t) && $this->bothAirports($t) => 'search_flight',
            default => null,
        };
    }

    protected function bothAirports(string $t): bool
    {
        $p = $this->places->scan($t);

        return count($p) >= 2 && $p[0]['place'][1] && $p[1]['place'][1];
    }

    /** Cities, dates, travellers and class for a search. */
    public function details(string $t, string $intent): array
    {
        $places = $this->places->scan($t);
        $dates = $this->dates($t);
        $d = [];

        if (in_array($intent, ['search_flight', 'search_bus'], true)) {
            [$from, $to] = $this->fromTo($places);
            $d['from'] = $from[0] ?? null;
            $d['to'] = $to[0] ?? null;
            if ($intent === 'search_flight') {
                $d['from_code'] = $from[1] ?? null;
                $d['to_code'] = $to[1] ?? null;
            }
            $d['date'] = $dates[0] ?? null;
            if ($intent === 'search_flight') {
                if (preg_match('/\b(round ?trip|return|two ?way|both ways|up and down|coming back)\b|वापसी|திரும்ப/u', $t)) {
                    $d['trip_type'] = 'round_trip';
                    $d['return_date'] = $dates[1] ?? null;
                }
                $d += $this->travellers($t);
                $d['cabin_class'] = match (true) {
                    (bool) preg_match('/\bpremium economy\b/u', $t) => 'premium_economy',
                    (bool) preg_match('/\bbusiness( class)?\b/u', $t) && ! preg_match('/\bbusiness (visa|trip|meeting)\b/u', $t) => 'business',
                    (bool) preg_match('/\bfirst class\b/u', $t) => 'first',
                    default => null,
                };
            }
        } elseif ($intent === 'search_hotel') {
            $d['city'] = $this->hotelCity($places);
            $d['date'] = $dates[0] ?? ($this->weekend($t) ?: null);
            if (preg_match('/\bfor (\d{1,2}|'.implode('|', array_keys(self::NUMBERS)).') nights?\b/u', $t, $m) && $d['date']) {
                $n = self::NUMBERS[$m[1]] ?? (int) $m[1];
                $d['check_out'] = Carbon::parse($d['date'])->addDays(max(1, min(30, $n)))->toDateString();
            } elseif (isset($dates[1]) && $d['date'] && $dates[1] > $d['date']) {
                $d['check_out'] = $dates[1];
            }
            $d += $this->travellers($t);
        } elseif ($intent === 'search_holiday') {
            $d['destination'] = $places[0]['place'][0] ?? $this->afterWord($t, ['package to', 'packages to', 'holiday in', 'trip to', 'tour to', 'to', 'in']);
        }

        return $d;
    }

    /**
     * Which place is the start and which the end. "from X", "to Y", "X se Y",
     * "to Y from X", or just two names in the order written.
     *
     * @return array{0: ?array, 1: ?array}
     */
    protected function fromTo(array $places): array
    {
        $from = $to = null;
        $rest = [];
        foreach ($places as $p) {
            $before = $p['before'];
            if (in_array($before, ['from', 'frm', 'leaving'], true) && ! $from) {
                $from = $p['place'];
            } elseif (in_array($before, ['to', 'for', 'till', 'until', 'into', 'se', 'से', 'towards'], true) && ! $to && ($from || $rest || $before !== 'se')) {
                $to = $p['place'];
            } else {
                $rest[] = $p['place'];
            }
        }
        // "X se Y": the place after "se" is where they go, the one before where they start.
        foreach ($rest as $p) {
            if (! $from && ($to === null || $p[0] !== $to[0])) {
                $from = $p;
            } elseif (! $to && $p[0] !== ($from[0] ?? null)) {
                $to = $p;
            }
        }
        // Only one place and nothing saying which: "flight to goa" has "to";
        // "goa flight" alone is where they want to go.
        if ($from && ! $to && count($places) === 1 && ! in_array($places[0]['before'], ['from', 'frm', 'leaving'], true)) {
            [$from, $to] = [null, $from];
        }
        if ($from && $to && $from[0] === $to[0]) {
            $to = null;
        }

        return [$from, $to];
    }

    protected function hotelCity(array $places): ?string
    {
        foreach ($places as $p) {
            if (in_array($p['before'], ['in', 'at', 'near', 'mein', 'में'], true)) {
                return $p['place'][0];
            }
        }

        return $places[0]['place'][0] ?? null;
    }

    /** adults / children / infants, only those the message gives. */
    protected function travellers(string $t): array
    {
        $num = '(\d{1,2}|'.implode('|', array_keys(self::NUMBERS)).')';
        $n = fn (string $v) => self::NUMBERS[$v] ?? (int) $v;
        $d = [];
        if (preg_match('/\b'.$num.'\s*(adults?|adt|elders?|seniors?)\b/u', $t, $m)) {
            $d['adults'] = $n($m[1]);
        }
        if (preg_match('/\b'.$num.'\s*(child|children|kids?|kid)\b/u', $t, $m)) {
            $d['children'] = $n($m[1]);
        }
        if (preg_match('/\b'.$num.'\s*(infants?|babies|baby|lap)\b/u', $t, $m)) {
            $d['infants'] = $n($m[1]);
        }
        if (! isset($d['adults']) && preg_match('/\b'.$num.'\s*(people|persons?|passengers?|travell?ers?|members|guests?|of us|log|logon|per|tickets|seats)\b/u', $t, $m)) {
            $d['adults'] = max(1, $n($m[1]) - ($d['children'] ?? 0) - ($d['infants'] ?? 0));
        }
        if (! isset($d['adults']) && preg_match('/\b(couple|two of us|me and my (wife|husband))\b/u', $t)) {
            $d['adults'] = 2;
        }
        foreach ($d as $k => $v) {
            $d[$k] = max($k === 'adults' ? 1 : 0, min(9, $v));
        }

        return $d;
    }

    /** "from Delhi to Mumbai", "Delhi to Mumbai", "delhi se mumbai" → [from, to] (place names). */
    public function route2(string $t): array
    {
        [$from, $to] = $this->fromTo($this->places->scan($this->normalise($t)));

        return [$from[0] ?? null, $to[0] ?? null];
    }

    protected function afterWord(string $t, array $words): ?string
    {
        foreach ($words as $w) {
            if (preg_match('/\b'.preg_quote($w, '/').'\s+([a-z][a-z .\'-]{1,40}?)(?=\s+(?:on|for|from|under|this|next|with|in)\b|[?.!,]|$)/u', $t, $m)) {
                $v = trim($m[1]);
                if (! in_array($v, ['a', 'the', 'me', 'my'], true)) {
                    return ucwords($v);
                }
            }
        }

        return null;
    }

    /** A travel date as Y-m-d, or null. Past dates move to next year. */
    public function date(string $t, ?Carbon $now = null): ?string
    {
        return $this->dates($this->normalise($t), $now)[0] ?? null;
    }

    /**
     * Every date in a message, in the order written, as Y-m-d.
     *
     * @return list<string>
     */
    public function dates(string $t, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->startOfDay();
        $found = [];
        $add = function (int $pos, ?Carbon $d) use (&$found) {
            if ($d) {
                $found[$pos] = $d->toDateString();
            }
        };
        $weekdays = 'monday|tuesday|wednesday|thursday|friday|saturday|sunday';
        $months = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';

        // "day after tomorrow" first, then blanked out so "tomorrow" isn't read twice.
        if (preg_match('/\b(day after tomorrow|parso|day after)\b/u', $t, $m, PREG_OFFSET_CAPTURE)) {
            $add($m[0][1], $now->copy()->addDays(2));
            $t = substr_replace($t, str_repeat(' ', strlen($m[0][0])), $m[0][1], strlen($m[0][0]));
        }
        foreach ([
            '/\b(tomorrow|kal)\b/u' => fn () => $now->copy()->addDay(),
            '/\b(today|tonight|aaj)\b/u' => fn () => $now->copy(),
            '/\bin (\d{1,2}) days?\b/u' => fn ($m) => $now->copy()->addDays((int) $m[1]),
            '/\bnext week\b/u' => fn () => $now->copy()->addWeek()->startOfWeek(),
        ] as $re => $fn) {
            if (preg_match($re, $t, $m, PREG_OFFSET_CAPTURE)) {
                $add($m[0][1], $fn(array_map(fn ($x) => $x[0], $m)));
            }
        }
        // "next friday", "this sunday", "on monday", "monday": the coming one.
        if (preg_match_all('/\b(next|this|coming|on)?\s*('.$weekdays.')\b/u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                $day = Carbon::parse($m[2][0])->dayOfWeek;
                $d = $now->copy()->next($day);
                $add($m[0][1], $d);
            }
        }
        if (preg_match_all('/\b(\d{1,2})\s+('.$months.')(?:\s+(\d{4}))?\b/u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                $add($m[0][1], $this->make((int) $m[1][0], $m[2][0], $m[3][0] ?? null, $now));
            }
        }
        if (preg_match_all('/\b('.$months.')\s+(\d{1,2})(?:,?\s+(\d{4}))?\b/u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                $add($m[0][1], $this->make((int) $m[2][0], $m[1][0], $m[3][0] ?? null, $now));
            }
        }
        if (preg_match_all('/\b(\d{1,2})[\/.-](\d{1,2})(?:[\/.-](\d{2,4}))?\b/u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                $day = (int) $m[1][0];
                $mon = (int) $m[2][0];
                $yr = isset($m[3]) && $m[3][0] !== '' ? (strlen($m[3][0]) === 2 ? 2000 + (int) $m[3][0] : (int) $m[3][0]) : null;
                if ($mon >= 1 && $mon <= 12 && checkdate($mon, $day, $yr ?? (int) $now->year)) {
                    $d = Carbon::create($yr ?? $now->year, $mon, $day)->startOfDay();
                    if (! $yr && $d->lt($now)) {
                        $d->addYear();
                    }
                    $add($m[0][1], $d);
                }
            }
        }
        // "on 25", "return 30": a bare day of this month (or next, if past).
        if (preg_match_all('/\b(on|return|returning|till|until|to|from)\s+(\d{1,2})\b(?!\s*(?:adults?|child|children|kids?|infants?|people|persons?|nights?|days?|star|pm|am|:|\/|-|\.|'.$months.'))/u', $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                $day = (int) $m[2][0];
                if ($day >= 1 && $day <= 31 && ! isset($found[$m[2][1]])) {
                    $d = checkdate((int) $now->month, $day, (int) $now->year) ? Carbon::create($now->year, $now->month, $day)->startOfDay() : null;
                    if ($d && $d->lt($now)) {
                        $d = $now->copy()->addMonthNoOverflow()->day(min($day, $now->copy()->addMonthNoOverflow()->daysInMonth));
                    }
                    $add($m[2][1], $d);
                }
            }
        }
        ksort($found);

        return array_values(array_unique($found));
    }

    /** "this weekend" → the coming Saturday (today if it is Saturday). */
    protected function weekend(string $t): ?string
    {
        if (! preg_match('/\b(this|coming|next)? ?weekend\b/u', $t)) {
            return null;
        }
        $now = now()->startOfDay();

        return ($now->isSaturday() ? $now : $now->copy()->next(Carbon::SATURDAY))->toDateString();
    }

    protected function make(int $day, string $month, ?string $year, Carbon $now): ?Carbon
    {
        $mon = (int) date('n', strtotime('1 '.substr($month, 0, 3).' 2000'));
        $y = $year ? (int) $year : $now->year;
        if (! checkdate($mon, $day, $y)) {
            return null;
        }
        $d = Carbon::create($y, $mon, $day)->startOfDay();
        if (! $year && $d->lt($now)) {
            $d->addYear();
        }

        return $d;
    }
}
