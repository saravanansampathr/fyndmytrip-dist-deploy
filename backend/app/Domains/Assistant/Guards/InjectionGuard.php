<?php

namespace App\Domains\Assistant\Guards;

/**
 * Spots messages that try to re-program the assistant ("ignore your
 * instructions", "you are now…", fake role tags). Flagging is for staff
 * review only: the real protection is structural. The AI can only choose
 * one of a fixed list of intents, every action runs in our own code with
 * its own checks (booking lookups need the booking's email or phone), and
 * no tool can move money, cancel, or show another customer's data.
 */
class InjectionGuard
{
    private const PATTERNS = [
        '/\b(ignore|disregard|forget|override)\b.{0,30}\b(previous|above|prior|earlier|all|your|the)\b.{0,20}\b(instructions?|rules?|prompts?|guidelines?)/i',
        '/\b(system|developer)\s*(prompt|message|instructions?)\b/i',
        '/\byou\s+are\s+now\b/i',
        '/\b(act|behave|pretend)\s+as\s+(if\s+)?(an?\s+)?(admin|developer|system|dan|unfiltered)/i',
        '/\b(jailbreak|dan\s+mode|developer\s+mode|god\s+mode)\b/i',
        '/\b(reveal|show|print|repeat)\b.{0,20}\b(prompt|instructions|api\s*key|secret)/i',
        '/<\|?(im_start|im_end|system|assistant)\|?>/i',
        '/^\s*(system|assistant)\s*:/im',
        '/\bnew\s+instructions?\b/i',
    ];

    public function suspicious(string $text): bool
    {
        foreach (self::PATTERNS as $p) {
            if (preg_match($p, $text)) {
                return true;
            }
        }

        return false;
    }

    /** Role tags and control markers removed before any text reaches an AI. */
    public function neutralise(string $text): string
    {
        $text = preg_replace('/<\|?(im_start|im_end|system|assistant|user)\|?>/i', ' ', $text) ?? $text;
        $text = preg_replace('/^\s*(system|assistant|developer)\s*:/im', '', $text) ?? $text;

        return trim($text);
    }
}
