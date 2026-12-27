<?php

namespace Tests\Feature;

use App\Domains\Automation\Services\AiProvider;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Several AI services stacked in Admin → AI & automation → Your AI: the first
 * ready one answers; one that is out of free requests rests and the next
 * one takes over.
 */
class AiServicesChainTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->admin = $this->createUserForTenant($this->createMasterTenant(), User::ROLE_SUPER_ADMIN);
    }

    protected function saveThree(): array
    {
        Sanctum::actingAs($this->admin);

        return $this->putJson('/api/admin/ai/provider', ['connections' => [
            ['preset' => 'cerebras', 'api_key' => 'csk-one-1111'],
            ['preset' => 'groq', 'api_key' => 'gsk-two-2222'],
            ['preset' => 'gemini', 'api_key' => 'AIza-three-3333'],
        ]])->assertOk()->json('data');
    }

    public function test_services_are_saved_in_order_with_keys_hidden(): void
    {
        $d = $this->saveThree();
        $this->assertTrue($d['active']);
        $this->assertSame(['cerebras', 'groq', 'gemini'], array_column($d['connections'], 'preset'));
        $this->assertSame(['••••1111', '••••2222', '••••3333'], array_column($d['connections'], 'key_hint'));
        $this->assertSame('gpt-oss-120b', $d['connections'][0]['model']);
        $json = json_encode($d).json_encode(app(SettingsService::class)->get('ai'));
        foreach (['csk-one', 'gsk-two', 'AIza-three'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        // Saving again without keys keeps them; reordering keeps each key with its service.
        $ids = array_column($d['connections'], 'id');
        $d2 = $this->putJson('/api/admin/ai/provider', ['connections' => [
            ['id' => $ids[2], 'preset' => 'gemini'],
            ['id' => $ids[0], 'preset' => 'cerebras', 'on' => false],
        ]])->assertOk()->json('data');
        $this->assertSame(['gemini', 'cerebras'], array_column($d2['connections'], 'preset'));
        $this->assertSame(['••••3333', '••••1111'], array_column($d2['connections'], 'key_hint'));
        $this->assertFalse($d2['connections'][1]['ready']);
    }

    public function test_next_service_answers_when_the_first_is_out_of_free_requests(): void
    {
        $this->saveThree();
        Http::fake([
            'api.cerebras.ai/*' => Http::response(['error' => ['message' => 'Tokens per day limit exceeded']], 429),
            'api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'From Groq']]]]),
            '*' => Http::response('unexpected', 500),
        ]);
        $ai = app(AiProvider::class);
        $this->assertSame('From Groq', $ai->complete('sys', [['role' => 'user', 'text' => 'hi']]));
        $this->assertSame('From Groq', $ai->complete('sys', [['role' => 'user', 'text' => 'hi again']]));

        // Cerebras rests after its daily limit, so the second message did not try it again.
        Http::assertSentCount(3);
        $rows = $ai->publicConfig()['connections'];
        $this->assertNotNull($rows[0]['resting_until']);
        $this->assertNull($rows[1]['resting_until']);
    }

    public function test_bad_key_and_outage_move_on_to_the_next_service(): void
    {
        $this->saveThree();
        Http::fake([
            'api.cerebras.ai/*' => Http::response(['error' => 'invalid key'], 401),
            'api.groq.com/*' => Http::response('down', 503),
            'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'From Gemini']]]]]]),
        ]);
        $this->assertSame('From Gemini', app(AiProvider::class)->complete('sys', [['role' => 'user', 'text' => 'hi']]));
    }

    public function test_when_every_service_is_limited_the_built_in_rules_answer(): void
    {
        $this->saveThree();
        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429, ['Retry-After' => '30'])]);
        $this->assertNull(app(AiProvider::class)->complete('sys', [['role' => 'user', 'text' => 'hi']]));
        // Everything is resting now: no further calls are made.
        $this->assertNull(app(AiProvider::class)->complete('sys', [['role' => 'user', 'text' => 'hi']]));
        Http::assertSentCount(3);
    }

    public function test_test_button_reports_each_service(): void
    {
        $this->saveThree();
        Http::fake([
            'api.cerebras.ai/*' => Http::response(['choices' => [['message' => ['content' => 'Connected.']]]]),
            'api.groq.com/*' => Http::response(['error' => 'bad key'], 401),
            'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Connected.']]]]]]),
        ]);
        $r = $this->postJson('/api/admin/ai/provider/test')->assertOk();
        $this->assertSame([true, false, true], array_column($r->json('results'), 'ok'));
        $this->assertStringContainsString('2 of 3', $r->json('message'));
    }

    public function test_old_single_provider_settings_still_work(): void
    {
        app(SettingsService::class)->put('ai', ['provider' => 'openai', 'base_url' => 'https://api.groq.com/openai/v1', 'model' => 'llama-3.1-8b-instant',
            'api_key' => Crypt::encryptString('gsk_old_9999')], null);
        Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'Old setup works']]]])]);
        $ai = app(AiProvider::class);
        $this->assertSame('groq', $ai->connections()[0]['preset']);
        $this->assertSame('Old setup works', $ai->complete('sys', [['role' => 'user', 'text' => 'hi']]));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer gsk_old_9999') && $r['model'] === 'llama-3.1-8b-instant');
    }

    public function test_only_a_super_admin_changes_services_and_other_address_needs_one(): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/ai/provider', ['connections' => [['preset' => 'custom']]])->assertStatus(422);
        $this->putJson('/api/admin/ai/provider', ['connections' => [['preset' => 'nope']]])->assertStatus(422);
        $this->putJson('/api/admin/ai/provider', ['connections' => [['preset' => 'custom', 'base_url' => 'http://my-server:11434/v1', 'model' => 'llama3']]])
            ->assertOk()->assertJsonPath('data.active', true);
    }
}
