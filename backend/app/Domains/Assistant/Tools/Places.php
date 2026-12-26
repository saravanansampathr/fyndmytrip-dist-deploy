<?php

namespace App\Domains\Assistant\Tools;

/**
 * Cities and airports the assistant recognises in a message, by name, old
 * name, airport code, common misspelling, or Hindi/Tamil spelling.
 *
 * A place is [name, airport code or null]. The name is what the site's
 * search pages use; the code is the airport for flight searches. Places
 * without an airport (hill stations, temple towns) still work for hotels,
 * buses and holidays.
 *
 * To add a city: add one line to CITIES (and any other spellings to
 * ALIASES). Keep names as the site writes them (Bengaluru, Puducherry).
 */
class Places
{
    /** name => airport code (null = no airport). */
    public const CITIES = [
        // India: metros and state capitals
        'Delhi' => 'DEL', 'Mumbai' => 'BOM', 'Bengaluru' => 'BLR', 'Chennai' => 'MAA', 'Hyderabad' => 'HYD',
        'Kolkata' => 'CCU', 'Ahmedabad' => 'AMD', 'Pune' => 'PNQ', 'Goa' => 'GOI', 'Kochi' => 'COK', 'Jaipur' => 'JAI',
        'Lucknow' => 'LKO', 'Thiruvananthapuram' => 'TRV', 'Kozhikode' => 'CCJ', 'Kannur' => 'CNN', 'Mangaluru' => 'IXE',
        'Tiruchirappalli' => 'TRZ', 'Madurai' => 'IXM', 'Coimbatore' => 'CJB', 'Thoothukudi' => 'TCR', 'Salem' => 'SXV',
        'Puducherry' => 'PNY', 'Vijayawada' => 'VGA', 'Visakhapatnam' => 'VTZ', 'Tirupati' => 'TIR', 'Rajahmundry' => 'RJA',
        'Bhubaneswar' => 'BBI', 'Ranchi' => 'IXR', 'Patna' => 'PAT', 'Gaya' => 'GAY', 'Varanasi' => 'VNS', 'Prayagraj' => 'IXD',
        'Kanpur' => 'KNU', 'Agra' => 'AGR', 'Gwalior' => 'GWL', 'Indore' => 'IDR', 'Bhopal' => 'BHO', 'Jabalpur' => 'JLR',
        'Raipur' => 'RPR', 'Nagpur' => 'NAG', 'Aurangabad' => 'IXU', 'Nashik' => 'ISK', 'Kolhapur' => 'KLH', 'Surat' => 'STV',
        'Vadodara' => 'BDQ', 'Rajkot' => 'RAJ', 'Bhuj' => 'BHJ', 'Jamnagar' => 'JGA', 'Udaipur' => 'UDR', 'Jodhpur' => 'JDH',
        'Jaisalmer' => 'JSA', 'Bikaner' => 'BKB', 'Chandigarh' => 'IXC', 'Amritsar' => 'ATQ', 'Jammu' => 'IXJ', 'Srinagar' => 'SXR',
        'Leh' => 'IXL', 'Dehradun' => 'DED', 'Kullu' => 'KUU', 'Dharamshala' => 'DHM', 'Shimla' => 'SLV', 'Guwahati' => 'GAU',
        'Bagdogra' => 'IXB', 'Imphal' => 'IMF', 'Agartala' => 'IXA', 'Aizawl' => 'AJL', 'Dibrugarh' => 'DIB', 'Silchar' => 'IXS',
        'Shillong' => 'SHL', 'Dimapur' => 'DMU', 'Port Blair' => 'IXZ', 'Agatti' => 'AGX', 'Hubballi' => 'HBX', 'Belagavi' => 'IXG',
        'Mysuru' => 'MYQ', 'Gorakhpur' => 'GOP', 'Darbhanga' => 'DBR', 'Ayodhya' => 'AYJ', 'Deoghar' => 'DGH', 'Shirdi' => 'SAG',
        'Nanded' => 'NDC', 'Porbandar' => 'PBD', 'Diu' => 'DIU',
        // India: places without an airport (hotels, buses, holidays)
        'Ooty' => null, 'Munnar' => null, 'Kodaikanal' => null, 'Coorg' => null, 'Manali' => null, 'Darjeeling' => null,
        'Gangtok' => null, 'Rishikesh' => null, 'Haridwar' => null, 'Nainital' => null, 'Mussoorie' => null, 'Alappuzha' => null,
        'Kanyakumari' => null, 'Rameswaram' => null, 'Mahabalipuram' => null, 'Tirunelveli' => null, 'Vellore' => null,
        'Hosur' => null, 'Erode' => null, 'Tiruppur' => null, 'Thanjavur' => null, 'Kumbakonam' => null, 'Velankanni' => null,
        'Yercaud' => null, 'Wayanad' => null, 'Hampi' => null, 'Lonavala' => null, 'Mahabaleshwar' => null, 'Mathura' => null,
        'Vrindavan' => null, 'Ajmer' => null, 'Pushkar' => null, 'Mount Abu' => null, 'Dalhousie' => null, 'Kasol' => null,
        'Andaman' => null, 'Kerala' => null, 'Kashmir' => null, 'Ladakh' => null, 'Lakshadweep' => null, 'Sikkim' => null,
        'Rajasthan' => null, 'Himachal' => null, 'Uttarakhand' => null, 'Gujarat' => null, 'North East' => null,
        'Chidambaram' => null, 'Karaikudi' => null, 'Nagercoil' => null, 'Tiruvannamalai' => null, 'Palani' => null,
        // International
        'Dubai' => 'DXB', 'Abu Dhabi' => 'AUH', 'Sharjah' => 'SHJ', 'Doha' => 'DOH', 'Muscat' => 'MCT', 'Bahrain' => 'BAH',
        'Kuwait' => 'KWI', 'Riyadh' => 'RUH', 'Jeddah' => 'JED', 'Dammam' => 'DMM', 'Singapore' => 'SIN', 'Kuala Lumpur' => 'KUL',
        'Bangkok' => 'BKK', 'Phuket' => 'HKT', 'Bali' => 'DPS', 'Jakarta' => 'CGK', 'Manila' => 'MNL', 'Hong Kong' => 'HKG',
        'Tokyo' => 'NRT', 'Seoul' => 'ICN', 'Colombo' => 'CMB', 'Maldives' => 'MLE', 'Kathmandu' => 'KTM', 'Dhaka' => 'DAC',
        'London' => 'LHR', 'Paris' => 'CDG', 'Frankfurt' => 'FRA', 'Amsterdam' => 'AMS', 'Zurich' => 'ZRH', 'Rome' => 'FCO',
        'Istanbul' => 'IST', 'New York' => 'JFK', 'San Francisco' => 'SFO', 'Chicago' => 'ORD', 'Toronto' => 'YYZ',
        'Sydney' => 'SYD', 'Melbourne' => 'MEL', 'Auckland' => 'AKL', 'Ho Chi Minh City' => 'SGN', 'Hanoi' => 'HAN',
        'Cairo' => 'CAI', 'Nairobi' => 'NBO', 'Johannesburg' => 'JNB', 'Mauritius' => 'MRU', 'Seychelles' => 'SEZ',
        'Baku' => 'GYD', 'Tbilisi' => 'TBS', 'Almaty' => 'ALA', 'Thailand' => null, 'Malaysia' => null, 'Vietnam' => null,
        'Europe' => null, 'Switzerland' => null, 'Turkey' => null, 'Egypt' => null, 'Sri Lanka' => null, 'Nepal' => null,
        'Bhutan' => null, 'Japan' => null, 'Australia' => null, 'Indonesia' => null, 'Morocco' => null, 'Azerbaijan' => null,
    ];

    /** other spelling => name (lower case keys). */
    public const ALIASES = [
        'new delhi' => 'Delhi', 'dilli' => 'Delhi', 'delhi ncr' => 'Delhi', 'gurgaon' => 'Delhi', 'gurugram' => 'Delhi', 'noida' => 'Delhi',
        'bombay' => 'Mumbai', 'navi mumbai' => 'Mumbai', 'bangalore' => 'Bengaluru', 'banglore' => 'Bengaluru', 'bengalore' => 'Bengaluru',
        'bangaluru' => 'Bengaluru', 'blr' => 'Bengaluru', 'madras' => 'Chennai', 'chenai' => 'Chennai', 'chennnai' => 'Chennai',
        'calcutta' => 'Kolkata', 'kolkatta' => 'Kolkata', 'hydrabad' => 'Hyderabad', 'hyd' => 'Hyderabad', 'secunderabad' => 'Hyderabad',
        'poona' => 'Pune', 'cochin' => 'Kochi', 'ernakulam' => 'Kochi', 'trivandrum' => 'Thiruvananthapuram', 'calicut' => 'Kozhikode',
        'mangalore' => 'Mangaluru', 'trichy' => 'Tiruchirappalli', 'tiruchi' => 'Tiruchirappalli', 'tiruchirapalli' => 'Tiruchirappalli',
        'kovai' => 'Coimbatore', 'tuticorin' => 'Thoothukudi', 'pondicherry' => 'Puducherry', 'pondy' => 'Puducherry',
        'vizag' => 'Visakhapatnam', 'vishakhapatnam' => 'Visakhapatnam', 'benaras' => 'Varanasi', 'banaras' => 'Varanasi', 'kashi' => 'Varanasi',
        'allahabad' => 'Prayagraj', 'baroda' => 'Vadodara', 'sambhajinagar' => 'Aurangabad', 'mysore' => 'Mysuru', 'hubli' => 'Hubballi',
        'belgaum' => 'Belagavi', 'dharamsala' => 'Dharamshala', 'mcleodganj' => 'Dharamshala', 'kullu manali' => 'Manali',
        'sri vijaya puram' => 'Port Blair', 'andaman and nicobar' => 'Andaman', 'andamans' => 'Andaman', 'udagamandalam' => 'Ooty',
        'ootty' => 'Ooty', 'kodai' => 'Kodaikanal', 'madikeri' => 'Coorg', 'kodagu' => 'Coorg', 'alleppey' => 'Alappuzha',
        'mamallapuram' => 'Mahabalipuram', 'kanniyakumari' => 'Kanyakumari', 'cape comorin' => 'Kanyakumari', 'tanjore' => 'Thanjavur',
        'velankani' => 'Velankanni', 'ayodhya dham' => 'Ayodhya', 'jaipur city' => 'Jaipur', 'leh ladakh' => 'Leh',
        'uae' => 'Dubai', 'abudhabi' => 'Abu Dhabi', 'kl' => 'Kuala Lumpur', 'kualalumpur' => 'Kuala Lumpur', 'denpasar' => 'Bali',
        'male maldives' => 'Maldives', 'saigon' => 'Ho Chi Minh City', 'nyc' => 'New York', 'dubay' => 'Dubai', 'dubhai' => 'Dubai',
        'singapur' => 'Singapore', 'singapoor' => 'Singapore', 'bangkock' => 'Bangkok', 'londan' => 'London', 'srilanka' => 'Sri Lanka',
        'ceylon' => 'Sri Lanka', 'turkiye' => 'Turkey', 'swiss' => 'Switzerland', 'north-east' => 'North East', 'northeast' => 'North East',
        // Tamil
        'சென்னை' => 'Chennai', 'டெல்லி' => 'Delhi', 'தில்லி' => 'Delhi', 'மும்பை' => 'Mumbai', 'பெங்களூரு' => 'Bengaluru',
        'பெங்களூர்' => 'Bengaluru', 'கோவை' => 'Coimbatore', 'கோயம்புத்தூர்' => 'Coimbatore', 'மதுரை' => 'Madurai',
        'திருச்சி' => 'Tiruchirappalli', 'ஹைதராபாத்' => 'Hyderabad', 'கொல்கத்தா' => 'Kolkata', 'கொச்சி' => 'Kochi',
        'தூத்துக்குடி' => 'Thoothukudi', 'சேலம்' => 'Salem', 'புதுச்சேரி' => 'Puducherry', 'ஊட்டி' => 'Ooty', 'கோவா' => 'Goa',
        'துபாய்' => 'Dubai', 'சிங்கப்பூர்' => 'Singapore', 'மலேசியா' => 'Malaysia', 'இலங்கை' => 'Sri Lanka',
        // Hindi
        'दिल्ली' => 'Delhi', 'मुंबई' => 'Mumbai', 'चेन्नई' => 'Chennai', 'बेंगलुरु' => 'Bengaluru', 'बैंगलोर' => 'Bengaluru',
        'कोलकाता' => 'Kolkata', 'हैदराबाद' => 'Hyderabad', 'पुणे' => 'Pune', 'गोवा' => 'Goa', 'जयपुर' => 'Jaipur', 'लखनऊ' => 'Lucknow',
        'वाराणसी' => 'Varanasi', 'बनारस' => 'Varanasi', 'पटना' => 'Patna', 'अहमदाबाद' => 'Ahmedabad', 'दुबई' => 'Dubai',
        'सिंगापुर' => 'Singapore', 'मनाली' => 'Manali', 'शिमला' => 'Shimla', 'अमृतसर' => 'Amritsar', 'चंडीगढ़' => 'Chandigarh',
        'श्रीनगर' => 'Srinagar', 'कश्मीर' => 'Kashmir', 'केरल' => 'Kerala',
    ];

    /** Words that look like a short place name but are not one in a travel message. */
    private const NOT_PLACES = ['to', 'from', 'for', 'the', 'and', 'me', 'my', 'on', 'in', 'at', 'by', 'via', 'kal', 'aaj', 'se',
        'flight', 'flights', 'bus', 'hotel', 'hotels', 'visa', 'book', 'ticket', 'tickets', 'cheap', 'cheapest', 'one', 'way',
        'round', 'trip', 'return', 'next', 'this', 'today', 'tomorrow', 'please', 'want', 'need', 'go', 'fly', 'air', 'class',
        'business', 'economy', 'first', 'adult', 'adults', 'child', 'children', 'people', 'person', 'persons', 'stay', 'room',
        'rooms', 'night', 'nights', 'star', 'near', 'airport', 'what', 'about', 'make', 'it', 'is', 'of', 'ka', 'ki', 'ke',
        'mein', 'chahiye', 'tour', 'package', 'packages', 'holiday', 'trip', 'family', 'honeymoon', 'cab', 'taxi', 'car', 'also',
        'with', 'sleeper', 'volvo', 'ac', 'non', 'resort', 'resorts', 'nonstop', 'direct', 'morning', 'evening', 'night', 'week',
        'weekend', 'status', 'insurance', 'safari', 'tickets', 'cruise', 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug',
        'sep', 'oct', 'nov', 'dec', 'gaya', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'hi', 'hello'];

    /** Airport codes that are also everyday words or names, so never read as a place. */
    private const CODES_NOT_WORDS = ['PAT', 'JAI', 'RAJ', 'GAY', 'SIN', 'NAG', 'BAH', 'ALA', 'MEL', 'HAN', 'SAG', 'TIR', 'DIU', 'IST', 'CAI', 'DAC', 'AMS', 'MAN'];

    private ?array $index = null;

    /** The place a single name stands for: [name, code] or null. */
    public function find(?string $text): ?array
    {
        $t = $this->norm((string) $text);
        if ($t === '') {
            return null;
        }
        $hits = $this->scan($t);

        return ($hits && $hits[0]['start'] === 0 && $hits[0]['end'] === mb_strlen($t)) ? $hits[0]['place'] : ($hits[0]['place'] ?? null);
    }

    /**
     * Every place in a message, in the order written.
     *
     * @return list<array{place: array{0: string, 1: ?string}, start: int, end: int, before: string}>
     *                                                                                                before = the word just before it ("from", "to", "se"...)
     */
    public function scan(string $text): array
    {
        $index = $this->index();
        $t = $this->norm($text);
        // Split into words with their positions.
        preg_match_all('/[\p{L}\p{M}]+/u', $t, $m, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($m[0] as [$w, $byte]) {
            $words[] = ['w' => $w, 'pos' => mb_strlen(substr($t, 0, $byte))];
        }
        $found = [];
        $i = 0;
        $n = count($words);
        while ($i < $n) {
            $hit = null;
            // Longest phrase first (up to 4 words: "ho chi minh city").
            for ($len = min(4, $n - $i); $len >= 1 && ! $hit; $len--) {
                $phrase = implode(' ', array_column(array_slice($words, $i, $len), 'w'));
                $place = $index[$phrase] ?? null;
                if (! $place && $len === 1) {
                    $place = $this->fuzzy($phrase, $index);
                }
                if ($place) {
                    $hit = ['place' => $place, 'len' => $len];
                }
            }
            if ($hit) {
                $last = $words[$i + $hit['len'] - 1];
                $found[] = [
                    'place' => $hit['place'],
                    'start' => $words[$i]['pos'],
                    'end' => $last['pos'] + mb_strlen($last['w']),
                    'before' => $i > 0 ? $words[$i - 1]['w'] : '',
                    'after' => $words[$i + $hit['len']]['w'] ?? '',
                ];
                $i += $hit['len'];
            } else {
                $i++;
            }
        }
        // The same place twice in a row ("goa goa") counts once.
        $out = [];
        foreach ($found as $f) {
            if (! $out || end($out)['place'][0] !== $f['place'][0]) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /** Lower case, with Hindi nukta forms and odd spacing evened out. */
    public function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = str_replace(['फ़', 'ज़'], ['फ', 'ज'], $s);
        // Hindi and Tamil words for today / tomorrow, read as English for the date rules.
        foreach (['परसों' => 'day after tomorrow', 'कल' => 'tomorrow', 'आज' => 'today', 'நாளை மறுநாள்' => 'day after tomorrow', 'நாளை' => 'tomorrow', 'இன்று' => 'today'] as $word => $en) {
            $s = preg_replace('/(?<![\p{L}\p{M}])'.preg_quote($word, '/').'(?![\p{L}\p{M}])/u', $en, $s) ?? $s;
        }

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $idx = [];
        foreach (self::CITIES as $name => $code) {
            $idx[mb_strtolower($name)] = [$name, $code];
            if ($code && ! in_array($code, self::CODES_NOT_WORDS, true)) {
                $idx[mb_strtolower($code)] ??= [$name, $code];
            }
        }
        foreach (self::ALIASES as $alias => $name) {
            $idx[$alias] = [$name, self::CITIES[$name] ?? null];
        }
        // Three-letter airport codes are only taken when written alone, not
        // as common words ("goi" yes, "del" yes, but never "the" or "and").
        foreach (self::NOT_PLACES as $w) {
            unset($idx[$w]);
        }

        return $this->index = $idx;
    }

    /** One wrong letter in a name of 5+ letters (two in 9+): "chenai", "hydrabd", "kodaikanl". */
    private function fuzzy(string $w, array $index): ?array
    {
        $len = strlen($w);
        if ($len < 5 || ! preg_match('/^[a-z]+$/', $w) || in_array($w, self::NOT_PLACES, true)) {
            return null;
        }
        $max = $len >= 9 ? 2 : 1;
        $best = null;
        $bestD = $max + 1;
        foreach ($index as $key => $place) {
            if (! preg_match('/^[a-z]+$/', $key) || abs(strlen($key) - $len) > $max || strlen($key) < 5) {
                continue;
            }
            $d = levenshtein($w, $key);
            if ($d < $bestD) {
                $best = $place;
                $bestD = $d;
            }
        }

        return $bestD <= $max ? $best : null;
    }
}
