<?php

namespace App\Domains\Automation\Services;

use App\Domains\Settings\Services\SettingsService;
use Illuminate\Support\Facades\Mail;

/** The morning briefing: facts from InsightsService, optionally re-worded by the owner's own AI model. */
class BriefingService
{
    public function __construct(protected InsightsService $insights, protected AiProvider $ai, protected SettingsService $settings) {}

    public function build(?array $overview = null, ?int $userId = null): array
    {
        $o = $overview ?? $this->insights->overview();
        $b = $o['briefing'];
        if ($this->ai->enabled('insights')) {
            $text = $this->ai->complete(
                'You are the operations analyst of an online travel agency. Rewrite the facts below as a short, friendly morning briefing for the owner: at most 6 bullet points starting with "- ", most important first, each with one concrete action. Use only the numbers given; never invent any.',
                [['role' => 'user', 'text' => $b['text']]], 400, 'briefing', $userId
            );
            if ($text) {
                return ['lines' => array_values(array_filter(array_map(fn ($l) => trim(ltrim(trim($l), '-*• ')), preg_split('/\R/', $text)))), 'text' => $text, 'source' => 'ai', 'facts' => $b['lines']];
            }
        }

        return $b + ['facts' => $b['lines']];
    }

    /** Emails it to the alert list. Returns how many were sent. */
    public function email(): int
    {
        $b = $this->build();
        $to = array_values(array_filter((array) $this->settings->value('monitoring', 'alert_emails', []), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        foreach ($to as $email) {
            Mail::raw("Good morning! Here is today's briefing.\n\n- ".implode("\n- ", $b['lines'])."\n\nMore in the portal: Admin → AI & automation.", function ($m) use ($email) {
                $m->to($email)->subject('Your morning briefing: '.now()->format('d M Y'));
            });
        }

        return count($to);
    }
}
