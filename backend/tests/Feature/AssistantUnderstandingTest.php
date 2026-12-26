<?php

namespace Tests\Feature;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Services\AssistantEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * How well the travel assistant understands real-style customer messages
 * (typos, Hinglish, Tamil and Hindi, follow-ups), with no AI connected.
 *
 * The questions live in tests/Fixtures/assistant/questions.jsonl, one per
 * line. Add a line whenever a customer message is misunderstood:
 *   {"q": "...", "intent": "search_flight", "url": ["from=MAA"], "search": {"adults": 2}, "reply_has": "word"}
 *   {"turns": [ {...}, {...} ]}   a conversation, checked turn by turn
 * holdout.jsonl holds messages written after the rules were tuned, as a check
 * that they understand new wording too. The full pass/fail lists are written
 * to storage/logs/assistant-understanding-*.txt.
 */
class AssistantUnderstandingTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    /** Below this share of cases passing, the build fails. */
    private const MIN_PASS_RATE = 0.97;

    public function test_customer_messages_are_understood(): void
    {
        $this->runSet('questions.jsonl', self::MIN_PASS_RATE);
    }

    /** Messages kept apart from the ones the rules were tuned on: an honest score. */
    public function test_new_customer_messages_are_mostly_understood(): void
    {
        $this->runSet('holdout.jsonl', 0.9);
    }

    /** Written last, after all tuning, and not used to change the rules. */
    public function test_blind_customer_messages(): void
    {
        $this->runSet('blind.jsonl', 0.85);
    }

    private function runSet(string $file, float $min): void
    {
        Cache::flush();
        Carbon::setTestNow('2026-12-26 10:00:00'); // a Saturday
        $site = $this->createMasterTenant();

        $lines = file(base_path('tests/Fixtures/assistant/'.$file), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $passed = 0;
        $report = [];
        foreach ($lines as $n => $line) {
            $case = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $turns = $case['turns'] ?? [$case];
            $c = AssistantConversation::query()->create(['tenant_id' => $site->id, 'channel' => AssistantConversation::CHANNEL_WEB]);
            $ok = true;
            $why = '';
            foreach ($turns as $turn) {
                $out = app(AssistantEngine::class)->handle($c->fresh(), $turn['q'], ['site' => $site]);
                $why = $this->check($turn, $out);
                if ($why !== '') {
                    $ok = false;
                    break;
                }
            }
            $passed += $ok ? 1 : 0;
            $report[] = ($ok ? 'PASS ' : 'FAIL ').($n + 1).': '.implode(' → ', array_column($turns, 'q')).($ok ? '' : "\n      ".$why);
        }

        $total = count($lines);
        $rate = $passed / max($total, 1);
        $summary = sprintf('%d of %d passed (%.1f%%)', $passed, $total, $rate * 100);
        @file_put_contents(storage_path('logs/assistant-understanding-'.basename($file, '.jsonl').'.txt'), $summary."\n\n".implode("\n", $report)."\n");
        fwrite(STDERR, "\nAssistant understanding ({$file}): {$summary}\n".implode("\n", array_filter($report, fn ($r) => str_starts_with($r, 'FAIL')))."\n");

        $this->assertGreaterThanOrEqual($min, $rate, $summary);
    }

    /** '' when the turn is right, otherwise what was wrong. */
    private function check(array $want, array $out): string
    {
        $got = sprintf('intent=%s reply="%s" link=%s', $out['intent'], mb_substr($out['reply'], 0, 120), $out['actions'][0]['url'] ?? '-');
        if (($want['intent'] ?? null) && $out['intent'] !== $want['intent']) {
            return 'wanted intent '.$want['intent'].'; got '.$got;
        }
        $url = (string) ($out['actions'][0]['url'] ?? '');
        foreach ((array) ($want['url'] ?? []) as $part) {
            if (! str_contains($url, $part)) {
                return "link lacks {$part}; got {$got}";
            }
        }
        if (isset($want['search'])) {
            $search = (array) ($out['actions'][0]['search'] ?? []);
            foreach ($want['search'] as $k => $v) {
                if (($search[$k] ?? null) != $v) {
                    return "search {$k} should be ".json_encode($v).'; got '.json_encode($search[$k] ?? null).'; '.$got;
                }
            }
        }
        if (isset($want['reply_has']) && stripos($out['reply'], $want['reply_has']) === false) {
            return "reply lacks \"{$want['reply_has']}\"; got {$got}";
        }

        return '';
    }
}
