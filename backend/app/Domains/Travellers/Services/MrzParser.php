<?php

namespace App\Domains\Travellers\Services;

use Carbon\CarbonImmutable;

/**
 * Reads a passport's machine-readable zone (ICAO 9303 TD3: two lines of 44
 * characters at the bottom of the photo page). Every country's passport uses
 * this same format, so one reader covers them all.
 *
 * OCR text is messy, so the reader cleans it, lines the fields up, fixes the
 * usual look-alike mistakes (O/0, I/1, B/8, S/5 ...) only where a field must
 * be digits or letters, and then proves the result with the five check
 * digits. Anything that does not pass is reported, never silently trusted.
 */
class MrzParser
{
    private const TO_DIGIT = ['O' => '0', 'Q' => '0', 'D' => '0', 'U' => '0', 'I' => '1', 'L' => '1', 'J' => '1', 'T' => '7', 'Z' => '2', 'S' => '5', 'B' => '8', 'G' => '6', 'A' => '4', '<' => '0'];

    private const TO_LETTER = ['0' => 'O', '1' => 'I', '2' => 'Z', '4' => 'A', '5' => 'S', '6' => 'G', '7' => 'T', '8' => 'B'];

    /** Pairs of characters OCR confuses inside a passport number. */
    private const NUMBER_SWAPS = ['0' => 'O', 'O' => '0', '1' => 'I', 'I' => '1', '8' => 'B', 'B' => '8', '5' => 'S', 'S' => '5', '2' => 'Z', 'Z' => '2', '6' => 'G', 'G' => '6', 'D' => '0', 'Q' => '0'];

    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
        'FEV' => 2, 'AVR' => 4, 'MAI' => 5, 'JUI' => 6, 'AOU' => 8, 'DIC' => 12, 'ENE' => 1, 'ABR' => 4, 'AGO' => 8, 'SET' => 9, 'OTT' => 10, 'DEZ' => 12, 'MRZ' => 3, 'OKT' => 10];

    private static ?array $countries = null;

    /**
     * Finds and parses the best MRZ in free OCR text (or in two lines given
     * directly). Returns null when nothing that looks like a passport MRZ
     * is there.
     */
    public function parseText(string $text): ?array
    {
        $lines = $this->candidateLines($text);
        $best = null;
        for ($i = 0; $i < count($lines) - 1; $i++) {
            if (! $this->looksLikeLine1($lines[$i])) {
                continue;
            }
            for ($j = $i + 1; $j <= min($i + 2, count($lines) - 1); $j++) {
                $parsed = $this->parseLines($lines[$i], $lines[$j]);
                if ($parsed && (! $best || $parsed['score'] > $best['score'])) {
                    $best = $parsed;
                }
            }
        }

        return $best;
    }

    /** @return string[] normalised lines that could be part of an MRZ */
    public function candidateLines(string $text): array
    {
        $text = strtoupper(str_replace(['«', '‹', '≪', '〈', '＜', '&lt;', 'ᐸ', '﹤'], '<', $text));
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $raw) {
            $line = preg_replace('/[^A-Z0-9<]/', '', $raw);
            if (strlen($line) < 28) {
                continue;
            }
            // Both MRZ lines read as one long line.
            if (strlen($line) >= 80 && ($p = strpos($line, 'P')) !== false && $p < 4) {
                $out[] = substr($line, $p, 44);
                $out[] = substr($line, $p + 44);

                continue;
            }
            $out[] = $line;
        }

        return $out;
    }

    private function looksLikeLine1(string $line): bool
    {
        $p = strpos($line, 'P');
        if (substr_count($line, '<') < 2) {
            return false;
        }

        return ($p !== false && $p <= 3) || $this->country(substr($line, 0, 3)) !== null;
    }

    /** Parses one TD3 pair; null when it cannot be a passport MRZ. */
    public function parseLines(string $line1, string $line2): ?array
    {
        $line1 = $this->cleanLine($line1);
        $line2 = $this->cleanLine($line2);
        $p = strpos($line1, 'P');
        // "P<" sometimes gets lost at the edge of the photo.
        $lost = false;
        if (($p === false || $p > 3) && preg_match('/^[A-Z<]{3}[A-Z]/', $line1) && $this->country(substr($line1, 0, 3)) !== null) {
            [$line1, $p, $lost] = ['P<'.$line1, 0, true];
        }
        if ($p === false || $p > 3) {
            return null;
        }
        $line1 = $this->fit(substr($line1, $p));
        $line1 = $this->fixNameFiller($line1);

        // Line 2 may carry stray characters in front; try a few alignments
        // and keep the one whose check digits agree best.
        $tries = [];
        for ($offset = 0; $offset <= max(0, strlen($line2) - 40) && $offset <= 6; $offset++) {
            $tries[] = substr($line2, $offset);
        }
        // Line it up on nationality + birth date + sex + expiry when characters were lost or added in front.
        $d = '[0-9OIDQSBZGTUL]';
        if (preg_match('/[A-Z0-9<]{3}'.$d.'{7}[MFX<HNEP]'.$d.'{7}/', $line2, $m, PREG_OFFSET_CAPTURE) && $m[0][1] !== 10) {
            $at = $m[0][1];
            $tries[] = $at < 10 ? str_repeat('<', 10 - $at).$line2 : substr($line2, $at - 10);
        }
        $best = null;
        foreach ($tries as $try) {
            $candidate = $this->parseLine2($this->fit($try));
            if (! $best || $candidate['passed'] > $best['passed'] || ($candidate['passed'] === $best['passed'] && $best['repaired'] && ! $candidate['repaired'])) {
                $best = $candidate;
            }
        }
        if (! $best || ! $best['dob'] && ! $best['expiry']) {
            return null;
        }

        $issuing = $this->toLetters(substr($line1, 2, 3));
        $names = $this->names(substr($line1, 5));
        $nationality = $best['nationality'];
        $issuingInfo = $this->country($issuing);
        $nationalityInfo = $this->country($nationality);

        $checks = $best['checks'];
        $checks['issuing_country'] = $issuingInfo !== null;
        $checks['nationality'] = $nationalityInfo !== null;

        $fields = [
            'document_type' => 'passport',
            'first_name' => $names['given'],
            'last_name' => $names['surname'],
            'passport_number' => $best['number'],
            'dob' => $best['dob'],
            'gender' => match ($best['sex']) {
                'M' => 'male', 'F' => 'female', 'X' => 'other', default => null
            },
            'sex' => $best['sex'],
            'passport_expiry_date' => $best['expiry'],
            'passport_issue_date' => null,
            'issuing_country' => $issuingInfo[0] ?? null,
            'issuing_country_code' => rtrim($issuing, '<'),
            'issuing_country_name' => $issuingInfo[1] ?? null,
            'nationality' => $nationalityInfo[0] ?? null,
            'nationality_code' => rtrim($nationality, '<'),
            'nationality_name' => $nationalityInfo[1] ?? null,
            'personal_number' => $best['personal'] ?: null,
        ];

        $hard = ['passport_number', 'dob', 'expiry', 'composite'];
        $passedHard = count(array_filter($hard, fn ($k) => $checks[$k] ?? false));
        // A number that had to be patched (look-alike swap or lost characters) is never "verified".
        $verified = $passedHard === count($hard) && ! $best['repaired'] && ! $lost && ($checks['personal_number'] ?? true) && $checks['issuing_country'] && $checks['nationality'];

        return [
            'mrz' => [$line1, $best['line']],
            'fields' => $fields,
            'checks' => $checks,
            'verified' => $verified,
            'name_truncated' => $names['truncated'],
            'uncertain' => $best['repaired'] ? ['passport_number'] : [],
            'score' => $passedHard * 10 + ($checks['issuing_country'] ? 2 : 0) + ($checks['nationality'] ? 2 : 0) - ($best['repaired'] || $lost ? 5 : 0),
        ];
    }

    private function parseLine2(string $l): array
    {
        $digits = fn (string $s) => strtr($s, self::TO_DIGIT);
        $sex = $l[20];
        $sex = match ($sex) {
            'M', 'F', 'X' => $sex, 'H', 'N' => 'M', 'E', 'P' => 'F', default => '<'
        };

        $numberRaw = substr($l, 0, 9);
        $numberCheck = $digits($l[9]);
        $nationality = $this->toLetters(substr($l, 10, 3));
        $dobRaw = $digits(substr($l, 13, 6));
        $dobCheck = $digits($l[19]);
        $expRaw = $digits(substr($l, 21, 6));
        $expCheck = $digits($l[27]);
        $personal = substr($l, 28, 14);
        $personalCheck = $l[42] === '<' ? '<' : $digits($l[42]);
        $composite = $digits($l[43]);

        $number = $this->repairNumber($numberRaw, $numberCheck);
        $line = $number.$numberCheck.$nationality.$dobRaw.$dobCheck.$sex.$expRaw.$expCheck.$personal.$personalCheck.$composite;

        $personalFiller = trim($personal, '<') === '';
        $checks = [
            'passport_number' => $this->checkDigit($number) === $numberCheck,
            'dob' => $this->checkDigit($dobRaw) === $dobCheck,
            'expiry' => $this->checkDigit($expRaw) === $expCheck,
            'personal_number' => $personalFiller ? in_array($personalCheck, ['<', '0'], true) : $this->checkDigit($personal) === $personalCheck,
            'composite' => $this->checkDigit(substr($line, 0, 10).substr($line, 13, 7).substr($line, 21, 22)) === $composite,
        ];

        $dob = $this->date($dobRaw, false);
        $expiry = $this->date($expRaw, true);
        $checks['dob'] = $checks['dob'] && $dob !== null;
        $checks['expiry'] = $checks['expiry'] && $expiry !== null;

        return [
            'line' => $line,
            'repaired' => $number !== $numberRaw || str_starts_with($numberRaw, '<'),
            'number' => str_replace('<', '', $number),
            'nationality' => $nationality,
            'dob' => $dob,
            'expiry' => $expiry,
            'sex' => $sex,
            'personal' => trim(str_replace('<', ' ', $personal)),
            'checks' => $checks,
            'passed' => count(array_filter($checks)),
        ];
    }

    /** Tries look-alike swaps (at most two) until the number's check digit fits. */
    private function repairNumber(string $number, string $check): string
    {
        if ($this->checkDigit($number) === $check) {
            return $number;
        }
        $positions = [];
        for ($i = 0; $i < 9; $i++) {
            if (isset(self::NUMBER_SWAPS[$number[$i]])) {
                $positions[] = $i;
            }
        }
        foreach ($positions as $a) {
            $try = $number;
            $try[$a] = self::NUMBER_SWAPS[$number[$a]];
            if ($this->checkDigit($try) === $check) {
                return $try;
            }
        }

        return $number;
    }

    public function checkDigit(string $value): string
    {
        $weights = [7, 3, 1];
        $sum = 0;
        foreach (str_split($value) as $i => $c) {
            $v = ctype_digit($c) ? (int) $c : (ctype_upper($c) ? ord($c) - 55 : 0);
            $sum += $v * $weights[$i % 3];
        }

        return (string) ($sum % 10);
    }

    private function cleanLine(string $line): string
    {
        return preg_replace('/[^A-Z0-9<]/', '', strtoupper($line));
    }

    private function fit(string $line): string
    {
        return substr(str_pad($line, 44, '<'), 0, 44);
    }

    private function toLetters(string $s): string
    {
        return strtr($s, self::TO_LETTER);
    }

    /** The '<' filler after the name is often read as K, C or E. */
    private function fixNameFiller(string $line1): string
    {
        $head = substr($line1, 0, 5);
        $names = substr($line1, 5);
        $names = preg_replace_callback('/(<[<KCEL]{2,}|[KC]{3,})$/', fn ($m) => str_repeat('<', strlen($m[0])), $names);
        $names = preg_replace('/(?<=<)[KC](?=<)/', '<', $names);

        return $head.strtr($names, ['0' => 'O', '1' => 'I', '5' => 'S', '8' => 'B', '2' => 'Z', '6' => 'G']);
    }

    private function names(string $zone): array
    {
        $parts = explode('<<', $zone, 2);
        $surname = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', $parts[0])));
        $given = trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', $parts[1] ?? '')));

        return [
            'surname' => $surname,
            'given' => $given,
            // No filler left at the end: the name was too long and is cut short.
            'truncated' => substr($zone, -1) !== '<',
        ];
    }

    private function date(string $yymmdd, bool $future): ?string
    {
        if (! preg_match('/^\d{6}$/', $yymmdd)) {
            return null;
        }
        [$yy, $mm, $dd] = [(int) substr($yymmdd, 0, 2), (int) substr($yymmdd, 2, 2), (int) substr($yymmdd, 4, 2)];
        $nowYY = (int) now()->format('y');
        $year = $future ? 2000 + $yy : ($yy > $nowYY ? 1900 + $yy : 2000 + $yy);
        if (! checkdate($mm, $dd, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $mm, $dd);
    }

    /** @return array{0: ?string, 1: string}|null [ISO-2 or null, name] */
    public function country(string $icao): ?array
    {
        self::$countries ??= require app_path('Domains/Travellers/Data/icao_countries.php');
        $code = rtrim($icao, '<');

        return self::$countries[$code] ?? null;
    }

    /**
     * The date of issue is not in the MRZ, so it is looked for in the rest
     * of the page text: a date after birth and before expiry, ideally a whole
     * number of years (5 or 10) before the expiry date. Best effort only.
     */
    public function findIssueDate(string $text, ?string $dob, ?string $expiry): ?string
    {
        $text = strtoupper($text);
        $found = [];
        $monthAlt = implode('|', array_keys(self::MONTHS));
        preg_match_all('/\b(\d{1,2})[\s.\/-]*('.$monthAlt.')[A-Z]*(?:\s*\/\s*[A-Z]{3,5})?[\s.\/,-]*(\d{4}|\d{2})\b/', $text, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $found[] = [(int) $x[3], self::MONTHS[$x[2]], (int) $x[1]];
        }
        preg_match_all('/\b(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})\b/', $text, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $found[] = [(int) $x[3], (int) $x[2], (int) $x[1]];
        }
        preg_match_all('/\b(\d{4})[.\/-](\d{1,2})[.\/-](\d{1,2})\b/', $text, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $found[] = [(int) $x[1], (int) $x[2], (int) $x[3]];
        }

        $today = CarbonImmutable::today();
        $exp = $expiry ? CarbonImmutable::parse($expiry) : null;
        $birth = $dob ? CarbonImmutable::parse($dob) : null;
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($found as [$y, $mo, $d]) {
            if ($y < 100) {
                $y += 2000;
            }
            if (! checkdate($mo, $d, $y)) {
                continue;
            }
            $date = CarbonImmutable::create($y, $mo, $d);
            $iso = $date->toDateString();
            if ($iso === $dob || $iso === $expiry || $date->gt($today) || ($birth && $date->lte($birth)) || ($exp && $date->gte($exp))) {
                continue;
            }
            $score = 1000;
            if ($exp) {
                $years = $date->diffInDays($exp) / 365.25;
                $score = (int) round(min(abs($years - 10), abs($years - 5)) * 365);
                if ($years > 10.5) {
                    $score += 2000;
                }
            }
            if ($score < $bestScore) {
                [$best, $bestScore] = [$iso, $score];
            }
        }

        return $best;
    }
}
