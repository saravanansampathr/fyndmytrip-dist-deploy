<?php

namespace Tests\Feature;

use App\Domains\Assistant\Services\AiPlanner;
use App\Domains\Assistant\Tools\KnowledgeBase;
use App\Domains\Cms\Models\CmsPage;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The assistant answers questions beyond searches and bookings: from the
 * site's FAQ, its published policy pages and built-in answers; with an AI
 * connected, any traveller question, using only those for company facts.
 * Staff see what it could not answer and teach it in one step. One name.
 */
class AssistantKnowledgeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    protected function say(string $text, ?string $conversation = null, array $headers = []): array
    {
        $data = $this->withHeaders($headers)->postJson('/api/assistant/messages', ['message' => $text, 'conversation_id' => $conversation])->assertOk()->json('data');
        $this->flushHeaders();

        return $data;
    }

    protected function asAdmin(): void
    {
        Sanctum::actingAs($this->admin);
    }

    /** @return array<int, array{q: string, id: string}> */
    protected function set(string $file): array
    {
        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true), file(base_path('tests/Fixtures/assistant/'.$file)))));
    }

    public function test_built_in_answers_match_how_customers_ask(): void
    {
        $kb = new KnowledgeBase;
        $results = [];
        foreach (['faq_questions.jsonl' => 1.0, 'faq_blind.jsonl' => 0.8] as $file => $min) {
            $cases = $this->set($file);
            $ok = 0;
            $miss = [];
            foreach ($cases as $c) {
                $hit = $kb->answer($c['q'], null);
                $ok += ($hit['id'] ?? null) === $c['id'] ? 1 : 0;
                if (($hit['id'] ?? null) !== $c['id']) {
                    $miss[] = $c['q'].' => '.($hit['id'] ?? 'none');
                }
            }
            $results[] = sprintf('%s: %d of %d', $file, $ok, count($cases));
            $this->assertGreaterThanOrEqual($min, $ok / count($cases), "{$file} misses:\n".implode("\n", $miss));
        }
        fwrite(STDERR, 'Assistant FAQ matching: '.implode(', ', $results)."\n");
    }

    public function test_without_ai_the_chat_gives_the_built_in_answer_with_its_page(): void
    {
        $r = $this->say('how do I download my e ticket');
        $this->assertStringContainsString('My bookings', $r['reply']);
        $this->assertSame('/my-bookings', $r['actions'][0]['url'] ?? null);

        $r = $this->say('is visa fee refundable if visa rejected');
        $this->assertStringContainsString('non-refundable', $r['reply']);
    }

    public function test_site_faq_and_published_policy_feed_the_ai_which_answers_any_question(): void
    {
        CmsPage::query()->create(['tenant_id' => null, 'slug' => 'refund-policy', 'title' => 'Refund Policy', 'is_published' => true,
            'body' => '<h2>Timing</h2><p>We start the refund within 2 working days of the supplier releasing it.</p>']);
        $this->asAdmin();
        $this->putJson('/api/admin/ai/provider', ['connections' => [['preset' => 'groq', 'api_key' => 'gsk-test-1']]])->assertOk();
        $this->app['auth']->forgetGuards();
        // The rules already know this is a refund policy question, so the AI is asked only to word the answer.
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => 'We start your refund within 2 working days of the airline releasing it. Visit https://x.example or call 98765 43210.']]]])
            ->push(['choices' => [['message' => ['content' => json_encode(['intent' => 'smalltalk', 'slots' => [], 'language' => 'en', 'reply' => 'October to March is pleasant in Rajasthan.'])]]]]),
        ]);

        $r = $this->say('how long does a refund take to start? I am asha@example.com, 9812345678');
        $this->assertStringContainsString('2 working days', $r['reply']);
        $this->assertStringNotContainsString('x.example', $r['reply']);
        $this->assertStringNotContainsString('98765', $r['reply']);

        // Our policy text went to the AI; the customer's email, phone and booking code did not.
        $sent = collect(Http::recorded())->map(fn ($p) => json_encode($p[0]->data()))->implode("\n");
        $this->assertStringContainsString('2 working days of the supplier releasing it', $sent);
        $this->assertStringNotContainsString('asha@example.com', $sent);
        $this->assertStringNotContainsString('9812345678', $sent);
        $this->assertSame('flying on [booking code], call [phone]', app(AiPlanner::class)->mask('flying on FMTFL26122601, call +91 98123 45678'));
        $this->assertStringContainsString('our_facts', $sent);

        $r = $this->say('best time to visit rajasthan?');
        $this->assertStringContainsString('October to March', $r['reply']);
    }

    public function test_unanswered_questions_are_listed_and_one_answer_teaches_the_assistant(): void
    {
        $this->say('does the lounge at terminal 9 sell zorbing passes');
        $this->say('does the lounge at terminal 9 sell zorbing passes');
        $this->asAdmin();
        $list = $this->getJson('/api/admin/assistant/unanswered')->assertOk()->json('data.unanswered');
        $this->assertSame(2, $list[0]['times']);

        $this->postJson('/api/admin/assistant/answers', ['question' => 'Zorbing passes at the terminal 9 lounge', 'answer' => 'We do not sell zorbing passes.'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $r = $this->say('zorbing passes terminal 9 lounge?');
        $this->assertStringContainsString('We do not sell zorbing passes', $r['reply']);

        // Customers can't use the staff list.
        $this->getJson('/api/admin/assistant/unanswered')->assertUnauthorized();
    }

    public function test_one_name_everywhere_and_partners_set_their_own(): void
    {
        $this->assertSame('Samira', $this->getJson('/api/assistant/config')->json('data.name'));
        $this->assertStringContainsString("I'm Samira", $this->say('hi')['reply']);

        $this->asAdmin();
        $this->putJson('/api/admin/assistant/settings', ['name' => 'Tara'])->assertOk();
        $this->putJson('/api/admin/assistant/settings', ['name' => '<b>x</b>'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->assertSame('Tara', $this->getJson('/api/assistant/config')->json('data.name'));

        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['custom_domain' => 'trips.partner.test', 'name' => 'Partner Trips']);
        $h = ['X-Storefront-Host' => 'trips.partner.test'];
        $this->assertSame('Partner Trips assistant', $this->withHeaders($h)->getJson('/api/assistant/config')->json('data.name'));
        $this->flushHeaders();

        $padmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($padmin);
        $this->putJson('/api/admin/assistant/site-name', ['name' => 'Maya'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertSame('Maya', $this->withHeaders($h)->getJson('/api/assistant/config')->json('data.name'));
        $this->flushHeaders();
        $this->assertStringContainsString("I'm Maya, the Partner Trips travel assistant", $this->say('hello', null, $h)['reply']);
    }
}
