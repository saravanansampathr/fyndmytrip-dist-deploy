<?php

namespace App\Domains\Assistant\Services;

use Carbon\Carbon;

/**
 * Free, rule-based understanding (no AI needed): English, Hinglish, and the
 * common Hindi and Tamil words for money actions and talking to a person.
 * The AI planner (AiPlanner) returns the same shape, so the engine treats
 * both the same way and every action still goes through our own checks.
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

    public const BOOKING_CODE = '/\bFMT[A-Z]{2}\d{8,}\b/i';

    public function route(string $text): array
    {
        $t = mb_strtolower(trim($text));
        $code = preg_match(self::BOOKING_CODE, $text, $m) ? strtoupper($m[0]) : null;

        // Money actions on a booking always go to a person. A question about
        // the policy itself ("what is your cancellation policy") is an FAQ.
        $money = $this->moneyAction($t);
        $policyQuestion = (bool) preg_match('/\b(policy|policies|rules?|charges?|fees?|how (much|long|do|does|can)|kitna|kitne|niyam)\b|नियम|शुल्क|கட்டணம்|விதி/u', $t);
        if ($money && (! $policyQuestion || $code || preg_match('/\b(my|mera|meri|mere|i want|i need|please|pls|want to)\b|मेरा|मेरी|என்/u', $t))) {
            return ['intent' => 'money', 'slots' => ['action' => $money, 'code' => $code]];
        }
        if (preg_match('/\b(talk|speak|chat|connect)\b.{0,20}\b(human|person|agent|executive|someone|team|staff|customer care)\b|\b(call me|call back|callback|customer care|customer support|real person|insaan)\b|एजेंट|किसी से बात|முகவர்|அழைக்கவும்/u', $t)) {
            return ['intent' => 'human', 'slots' => []];
        }
        if ($code || preg_match('/\b(booking|ticket|pnr|trip)\b.{0,25}\b(status|confirmed|where|kya hua|details?)\b|\bstatus\b.{0,20}\b(booking|ticket|pnr|trip)\b|\bmy (booking|ticket|trip)s?\b|बुकिंग|टिकट|முன்பதிவு/u', $t)) {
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

        [$from, $to] = $this->route2($t);
        $date = $this->date($t);
        if (preg_match('/\b(flights?|fly|air ?tickets?|plane|udaan)\b|फ़्लाइट|फ्लाइट|विमान|விமான/u', $t)) {
            return ['intent' => 'search_flight', 'slots' => ['from' => $from, 'to' => $to, 'date' => $date]];
        }
        if (preg_match('/\b(bus|buses|volvo|sleeper)\b|बस|பேருந்து|பஸ்/u', $t)) {
            return ['intent' => 'search_bus', 'slots' => ['from' => $from, 'to' => $to, 'date' => $date]];
        }
        if (preg_match('/\b(hotels?|stay|rooms?|resorts?|accommodation)\b|होटल|ஹோட்டல்/u', $t)) {
            return ['intent' => 'search_hotel', 'slots' => ['city' => $this->afterWord($t, ['hotels in', 'hotel in', 'stay in', 'rooms in', 'in', 'at']), 'date' => $date]];
        }
        if (preg_match('/\b(cab|cabs|taxi|car rental|airport transfer)\b|टैक्सी|கேப்|டாக்ஸி/u', $t)) {
            return ['intent' => 'search_cab', 'slots' => []];
        }
        if (preg_match('/\b(holiday|holidays|package|packages|tour|honeymoon)\b|हॉलिडे|पैकेज|சுற்றுலா/u', $t)) {
            return ['intent' => 'search_holiday', 'slots' => ['destination' => $this->afterWord($t, ['package to', 'packages to', 'holiday in', 'trip to', 'to', 'in'])]];
        }
        if (preg_match('/\b(cruise|cruises)\b|क्रूज़/u', $t)) {
            return ['intent' => 'search_cruise', 'slots' => []];
        }
        if (preg_match('/\b(activity|activities|things to do|sightseeing|tickets? for)\b/u', $t)) {
            return ['intent' => 'search_activity', 'slots' => []];
        }
        // "Delhi to Mumbai" with no service word: most people mean flights.
        if ($from && $to) {
            return ['intent' => 'search_flight', 'slots' => ['from' => $from, 'to' => $to, 'date' => $date, 'guessed' => true]];
        }

        if (preg_match('/^(hi|hello|hey|hii+|namaste|namaskar|vanakkam|good (morning|afternoon|evening))\b|^नमस्ते|^வணக்கம்/u', $t)) {
            return ['intent' => 'greeting', 'slots' => []];
        }
        if (preg_match('/^(thanks|thank you|thx|ok thanks|dhanyavad|shukriya)\b|धन्यवाद|शुक्रिया|நன்றி/u', $t)) {
            return ['intent' => 'thanks', 'slots' => []];
        }
        if (preg_match('/\b(baggage|luggage|check-?in|web check|payment methods?|pay by|upi|emi|documents?|id proof|contact|phone number|email address|refund|cancel)/u', $t)) {
            return ['intent' => 'faq', 'slots' => ['topic' => null]];
        }

        return ['intent' => 'unknown', 'slots' => []];
    }

    /** cancel | refund | change | payment | wallet | null */
    public function moneyAction(string $t): ?string
    {
        return match (true) {
            (bool) preg_match('/\b(refund|money back|paise? wapas|paisa wapas|chargeback)\b|रिफ़ंड|रिफंड|पैसे वापस|பணத்திருப்பம்|பணம் திரும்ப/u', $t) => 'refund',
            (bool) preg_match('/\b(cancel|cancellation)\b|रद्द|कैंसिल|ரத்து/u', $t) => 'cancel',
            (bool) preg_match('/\b(reschedule|change (the |my )?(date|flight|name|travel)|date change|name correction|postpone|prepone)\b|तारीख बदल|தேதி மாற்ற/u', $t) => 'change',
            (bool) preg_match('/\b(payment (failed|issue|problem|declined|pending)|money (deducted|debited)|amount (deducted|debited)|charged twice|double charged|paid but|pay (for|my))\b|पैसे कट|பணம் கழிந்த/u', $t) => 'payment',
            (bool) preg_match('/\b(wallet|top ?up|recharge my wallet|credit limit)\b|वॉलेट/u', $t) => 'wallet',
            default => null,
        };
    }

    /** "from Delhi to Mumbai", "Delhi to Mumbai", "delhi se mumbai" → [from, to] (raw words) */
    public function route2(string $t): array
    {
        $city = "([a-z][a-z .'-]{1,30}?)";
        $stop = '(?=\s+(?:on|for|tomorrow|today|next|this|kal|aaj|flights?|bus|buses|by|in|at|with|\d)|[?.!,]|$)';
        if (preg_match('/(?:from\s+)?'.$city.'\s+(?:to|-|→|se)\s+'.$city.$stop.'/u', $t, $m)) {
            $from = $this->cleanCity($m[1]);
            $to = $this->cleanCity($m[2]);
            if ($from && $to && $from !== $to) {
                return [$from, $to];
            }
        }

        return [null, null];
    }

    protected function cleanCity(string $s): ?string
    {
        $s = preg_replace('/^(?:.*\b)?(?:flights?|flight|buses|bus|cheap|book|search|show|find|me|a|from|i|want|need|need a|to go)\s+/u', '', trim($s)) ?? $s;
        $s = trim($s, " .'-");

        return ($s === '' || mb_strlen($s) > 30) ? null : ucwords($s);
    }

    protected function afterWord(string $t, array $words): ?string
    {
        foreach ($words as $w) {
            if (preg_match('/\b'.preg_quote($w, '/').'\s+([a-z][a-z .\'-]{1,40}?)(?=\s+(?:on|for|from|under|this|next|with|in)\b|[?.!,]|$)/u', $t, $m)) {
                $v = trim($m[1]);
                if (! in_array($v, ['a', 'the', 'me', 'my', 'india'], true) || $v === 'india') {
                    return ucwords($v);
                }
            }
        }

        return null;
    }

    /** A travel date as Y-m-d, or null. Past dates move to next year. */
    public function date(string $t, ?Carbon $now = null): ?string
    {
        $now = ($now ?? now())->copy()->startOfDay();
        if (preg_match('/\b(day after tomorrow|parso)\b/u', $t)) {
            return $now->addDays(2)->toDateString();
        }
        if (preg_match('/\b(tomorrow|kal)\b/u', $t)) {
            return $now->addDay()->toDateString();
        }
        if (preg_match('/\b(today|tonight|aaj)\b/u', $t)) {
            return $now->toDateString();
        }
        if (preg_match('/\bnext\s+(monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/u', $t, $m)) {
            return $now->next(ucfirst($m[1]))->toDateString();
        }
        $months = 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?';
        $d = null;
        if (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+('.$months.')(?:\s+(\d{4}))?\b/u', $t, $m)) {
            $d = $this->make((int) $m[1], $m[2], $m[3] ?? null, $now);
        } elseif (preg_match('/\b('.$months.')\s+(\d{1,2})(?:st|nd|rd|th)?(?:,?\s+(\d{4}))?\b/u', $t, $m)) {
            $d = $this->make((int) $m[2], $m[1], $m[3] ?? null, $now);
        } elseif (preg_match('/\b(\d{1,2})[\/.-](\d{1,2})(?:[\/.-](\d{2,4}))?\b/u', $t, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $year = isset($m[3]) ? (strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3]) : null;
            if (checkdate((int) $m[2], (int) $m[1], $year ?? (int) $now->year)) {
                $d = Carbon::create($year ?? $now->year, (int) $m[2], (int) $m[1])->startOfDay();
                if (! $year && $d->lt($now)) {
                    $d->addYear();
                }
            }
        }

        return $d?->toDateString();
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
