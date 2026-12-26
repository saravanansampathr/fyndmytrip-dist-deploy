<?php

namespace App\Domains\Assistant\Services;

/**
 * Which language to answer in, from the script the customer types in.
 * Devanagari is taken as Hindi (Marathi shares the script; the customer can
 * pick Marathi in the widget). Romanised Hindi ("mujhe Goa ka hotel chahiye")
 * is "hi-Latn": answered in the same mix when an AI is connected.
 */
class LanguageDetector
{
    public const SUPPORTED = [
        'en' => 'English', 'hi' => 'हिन्दी', 'ta' => 'தமிழ்', 'te' => 'తెలుగు', 'kn' => 'ಕನ್ನಡ', 'ml' => 'മലയാളം',
        'bn' => 'বাংলা', 'mr' => 'मराठी', 'gu' => 'ગુજરાતી', 'pa' => 'ਪੰਜਾਬੀ', 'or' => 'ଓଡ଼ିଆ', 'hi-Latn' => 'Hinglish',
    ];

    private const SCRIPTS = [
        'hi' => '/\p{Devanagari}/u',
        'ta' => '/\p{Tamil}/u',
        'te' => '/\p{Telugu}/u',
        'kn' => '/\p{Kannada}/u',
        'ml' => '/\p{Malayalam}/u',
        'bn' => '/\p{Bengali}/u',
        'gu' => '/\p{Gujarati}/u',
        'pa' => '/\p{Gurmukhi}/u',
        'or' => '/\p{Oriya}/u',
    ];

    private const HINGLISH = ['mujhe', 'mera', 'meri', 'kya', 'hai', 'chahiye', 'kaise', 'kitna', 'kab', 'nahi', 'karna', 'karo', 'batao', 'bhai', 'aap', 'hain', 'kahan', 'paisa', 'wapas', 'ka', 'ki', 'ke', 'se', 'tak'];

    public function detect(string $text, ?string $fallback = 'en'): string
    {
        foreach (self::SCRIPTS as $lang => $re) {
            if (preg_match($re, $text)) {
                return $lang;
            }
        }
        $words = preg_split('/[^a-z]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $hits = count(array_intersect($words, self::HINGLISH));
        if ($hits >= 2 && $hits >= count($words) / 5) {
            return 'hi-Latn';
        }
        // Too short to tell (a city name, "yes"): keep the conversation's language.
        if (count($words) <= 2 && $fallback) {
            return $fallback;
        }

        return 'en';
    }

    public static function name(string $code): string
    {
        return [
            'en' => 'English', 'hi' => 'Hindi', 'ta' => 'Tamil', 'te' => 'Telugu', 'kn' => 'Kannada', 'ml' => 'Malayalam',
            'bn' => 'Bengali', 'mr' => 'Marathi', 'gu' => 'Gujarati', 'pa' => 'Punjabi', 'or' => 'Odia',
            'hi-Latn' => 'Hinglish (Hindi written in English letters)',
        ][$code] ?? 'English';
    }
}
