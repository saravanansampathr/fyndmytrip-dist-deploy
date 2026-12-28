<?php

namespace App\Domains\Assistant\Guards;

/**
 * Masks secrets a customer types into a chat or says on a call before the
 * text is stored or sent to an AI provider: card numbers (checked with the
 * Luhn rule), CVV, OTPs and PINs, passwords, UPI PINs, bank account numbers,
 * Aadhaar, PAN and passport numbers.
 *
 * "Blocking" kinds (card, CVV, OTP, password, UPI PIN, bank account) stop the
 * turn: the assistant only answers with a safety note and never processes the
 * message. ID numbers are masked and the conversation carries on.
 */
class SensitiveDataGuard
{
    public const BLOCKING = ['card', 'cvv', 'otp', 'password', 'upi_pin', 'bank_account'];

    /** @return array{text: string, kinds: string[], blocking: bool} */
    public function scan(string $text): array
    {
        $kinds = [];

        // Secrets announced by a keyword, in English, Hindi and Tamil.
        $keyword = [
            'password' => '(?:password|passwd|pwd|passcode|पासवर्ड|கடவுச்சொல்)',
            'cvv' => '(?:cvv|cvc|cvv2|security\s+code|सीवीवी)',
            'upi_pin' => '(?:upi\s*pin|mpin|m-pin)',
            'otp' => '(?:otp|one[\s-]*time[\s-]*(?:password|code)|verification\s+code|ओटीपी|pin)',
            'bank_account' => '(?:a\/?c|account)\s*(?:no\.?|number|#)?',
        ];
        foreach ($keyword as $kind => $kw) {
            $pattern = $kind === 'password'
                ? '/'.$kw.'\s*(?:is|was|=|:|-|है)?\s*\S+/iu'
                : ($kind === 'bank_account'
                    ? '/\b'.$kw.'\s*(?:is|:|-)?\s*\d[\d\s-]{7,20}\d/iu'
                    : '/'.$kw.'\s*(?:is|was|=|:|-|है)?\s*\d{3,8}\b/iu');
            $text = preg_replace_callback($pattern, function ($m) use (&$kinds, $kind) {
                $kinds[] = $kind;

                return '['.strtoupper(str_replace('_', ' ', $kind)).' REMOVED]';
            }, $text) ?? $text;
        }

        // Card numbers: 13-19 digits, spaces or dashes allowed, passing Luhn.
        $text = preg_replace_callback('/(?<![\d+])(?:\d[ -]?){11,18}\d(?![\d])/', function ($m) use (&$kinds) {
            $digits = preg_replace('/\D/', '', $m[0]);
            if (strlen($digits) >= 13 && strlen($digits) <= 19 && self::luhn($digits)) {
                $kinds[] = 'card';

                return '[CARD NUMBER REMOVED]';
            }
            // Aadhaar: 12 digits, not starting with 0 or 1.
            // (A "91 98765 43210" style mobile number is left alone.)
            $isMobile = (bool) preg_match('/^(?:91|0)[ -]?[6-9]\d{4}[ -]?\d{5}$/', $m[0]);
            if (strlen($digits) === 12 && $digits[0] >= '2' && ! $isMobile) {
                $kinds[] = 'aadhaar';

                return '[AADHAAR REMOVED]';
            }

            return $m[0];
        }, $text) ?? $text;

        // A 3-4 digit number right after a masked card is almost always the CVV.
        $text = preg_replace_callback('/(\[CARD NUMBER REMOVED\][^\d]{0,30})(\d{3,4})\b/', function ($m) use (&$kinds) {
            $kinds[] = 'cvv';

            return $m[1].'[CVV REMOVED]';
        }, $text) ?? $text;

        // PAN (ABCDE1234F) and passport numbers (only when "passport" is said).
        $text = preg_replace_callback('/\b[A-Z]{3}[ABCFGHLJPTK][A-Z]\d{4}[A-Z]\b/i', function () use (&$kinds) {
            $kinds[] = 'pan';

            return '[PAN REMOVED]';
        }, $text) ?? $text;
        $text = preg_replace_callback('/(passport\s*(?:no\.?|number|#)?\s*(?:is|:|-)?\s*)([A-Z]\s?\d{7})\b/iu', function ($m) use (&$kinds) {
            $kinds[] = 'passport';

            return $m[1].'[PASSPORT NO. REMOVED]';
        }, $text) ?? $text;

        $kinds = array_values(array_unique($kinds));

        return ['text' => $text, 'kinds' => $kinds, 'blocking' => (bool) array_intersect($kinds, self::BLOCKING)];
    }

    public static function luhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return $sum % 10 === 0;
    }
}
