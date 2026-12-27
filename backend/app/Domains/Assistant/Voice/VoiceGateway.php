<?php

namespace App\Domains\Assistant\Voice;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Services\AssistantEngine;
use App\Domains\Assistant\Services\AssistantSettings;
use App\Domains\Assistant\Services\ConversationFinder;
use App\Domains\Tenancy\Models\Tenant;

/**
 * Shared by every voice provider: turns what the caller said into a turn of
 * the same assistant the website uses, and the reply into something a
 * text-to-speech voice can say. Speech-to-text writes booking codes and
 * emails as words ("F M T F L 2 5…", "asha at gmail dot com"), so those are
 * put back together first.
 */
class VoiceGateway
{
    public const LOCALES = ['en' => 'en-IN', 'hi' => 'hi-IN', 'ta' => 'ta-IN', 'te' => 'te-IN', 'kn' => 'kn-IN', 'ml' => 'ml-IN', 'bn' => 'bn-IN', 'mr' => 'mr-IN', 'gu' => 'gu-IN', 'pa' => 'pa-IN', 'hi-Latn' => 'hi-IN'];

    public function __construct(
        protected AssistantEngine $engine,
        protected ConversationFinder $finder,
        protected AssistantSettings $settings,
    ) {}

    public function conversation(string $callId, ?Tenant $site, string $language = 'en'): AssistantConversation
    {
        return $this->finder->forExternal(AssistantConversation::CHANNEL_VOICE, $callId, $site, $language);
    }

    /** @return array{reply: string, transfer: bool, transfer_to: ?string, language: string, locale: string, intent: string} */
    public function turn(AssistantConversation $c, string $heard, ?string $callerNumber, ?Tenant $site, ?string $language = null): array
    {
        $text = $this->normaliseSpeech($heard, $callerNumber);
        $out = $this->engine->handle($c, $text, [
            'site' => $site,
            'language' => $language,
            'contact' => $callerNumber ? ['phone' => $callerNumber] : [],
        ]);
        $transferTo = $this->settings->voice('transfer_number') ?: null;

        return [
            'reply' => $this->speakable($out['reply']),
            'transfer' => $out['transfer'] && $transferTo !== null,
            'transfer_to' => $out['transfer'] ? $transferTo : null,
            'language' => $out['language'],
            'locale' => self::LOCALES[$out['language']] ?? 'en-IN',
            'intent' => $out['intent'],
        ];
    }

    public function normaliseSpeech(string $text, ?string $callerNumber = null): string
    {
        $t = trim($text);
        // "F M T F L 2 5 1 2 2 5 0 1" → FMTFL25122501
        $t = preg_replace_callback('/\bf[\s.-]*m[\s.-]*t(?:[\s.-]*[a-z0-9]){10,14}\b/i', fn ($m) => strtoupper(preg_replace('/[^a-z0-9]/i', '', $m[0])), $t) ?? $t;
        // "asha dot rao at gmail dot com" → asha.rao@gmail.com
        if (preg_match('/\s(at|@)\s.+\s(dot)\s(com|in|net|org|co)\b/i', $t)) {
            $t = preg_replace('/\s+dot\s+/i', '.', $t) ?? $t;
            $t = preg_replace('/\s+(?:at|@)\s+/i', '@', $t) ?? $t;
        }
        // "the number I'm calling from" → the caller id
        if ($callerNumber && preg_match('/\b(this|same|my calling|calling from this|current)\s+(number|mobile|phone)\b|इसी नंबर|இந்த எண்/iu', $t)) {
            $t .= ' '.$callerNumber;
        }

        return $t;
    }

    /** Text a voice can read: no links, rupee sign as a word, no markdown. */
    public function speakable(string $s): string
    {
        $s = preg_replace('~\b(?:https?://|www\.)\S+~i', '', $s) ?? $s;
        $s = preg_replace('/₹\s?([\d,]+(?:\.\d+)?)/u', '$1 rupees', $s) ?? $s;
        $s = str_replace(['*', '#', '_', '"'], '', $s);

        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }
}
