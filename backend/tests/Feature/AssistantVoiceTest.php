<?php

namespace Tests\Feature;

use App\Domains\Assistant\Guards\SensitiveDataGuard;
use App\Domains\Assistant\Services\IntentRouter;
use App\Domains\Assistant\Services\LanguageDetector;
use App\Domains\Assistant\Voice\VoiceGateway;
use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Travel assistant on calls (hosted voice agent and Plivo), plus the guard and parser rules. */
class AssistantVoiceTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private const SECRET = 'voice-secret-0123456789abcdef';

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    protected function turnOnVoice(string $provider, array $voice = []): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/assistant/settings', ['channels' => ['voice' => true], 'voice' => array_merge([
            'provider' => $provider, 'tool_secret' => self::SECRET, 'plivo_auth_token' => 'plivo-token', 'transfer_number' => '+918012345678',
        ], $voice)])->assertOk();
        $this->app['auth']->forgetGuards();
    }

    protected function turn(string $text, string $call = 'call-1', ?string $caller = '+919876543210', array $headers = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::SECRET] + $headers)
            ->postJson('/api/assistant/voice/turn', ['call_id' => $call, 'text' => $text, 'caller' => $caller]);
    }

    public function test_voice_is_off_until_turned_on_and_needs_the_secret(): void
    {
        $this->turn('hello')->assertNotFound();
        $this->turnOnVoice('hosted');
        $this->withHeaders(['Authorization' => 'Bearer wrong'])->postJson('/api/assistant/voice/turn', ['call_id' => 'x', 'text' => 'hi'])->assertUnauthorized();
        $this->flushHeaders();

        $body = json_encode(['call_id' => 'c9', 'text' => 'hello']);
        $this->call('POST', '/api/assistant/voice/turn', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_ASSISTANT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertOk();
    }

    public function test_spoken_booking_code_and_same_number_check_the_booking(): void
    {
        $this->turnOnVoice('hosted');
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = new Booking(['tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => 'hotel', 'status' => Booking::STATUS_CONFIRMED,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCK', 'gross_amount' => '9000', 'supplier_net_amount' => '8000', 'markup_amount' => '1000',
            'commission_amount' => '0', 'total_amount' => '9000', 'contact_phone' => '+919876543210', 'travel_date_start' => now()->addWeek()->toDateString()]);
        $b->save();
        $spoken = implode(' ', str_split($b->fresh()->booking_code));

        $ask = $this->turn('what is the status of booking '.$spoken)->assertOk()->json('data');
        $this->assertStringContainsString('email address or mobile number', $ask['reply']);
        $ok = $this->turn('the same number I am calling from')->assertOk()->json('data');
        $this->assertStringContainsString('confirmed', $ok['reply']);
        $this->assertFalse($ok['transfer']);
    }

    public function test_money_request_on_a_call_hands_off_and_transfers(): void
    {
        $this->turnOnVoice('hosted');
        $r = $this->turn('I want a refund for my flight')->assertOk()->json('data');
        $this->assertTrue($r['transfer']);
        $this->assertSame('+918012345678', $r['transfer_to']);
        $this->assertSame('+919876543210', Lead::query()->sole()->phone);
        $this->assertStringNotContainsString('http', $r['reply']);
    }

    public function test_search_on_a_call_gives_no_links_and_rupees_are_spoken(): void
    {
        $this->turnOnVoice('hosted');
        $r = $this->turn('flights from Delhi to Mumbai tomorrow')->json('data');
        $this->assertStringContainsString('website or app', $r['reply']);
        $this->assertSame('13,855 rupees', app(VoiceGateway::class)->speakable('₹13,855'));
    }

    public function test_hindi_call_answers_in_hindi_with_the_hindi_voice(): void
    {
        $this->turnOnVoice('hosted');
        $r = $this->turn('मुझे किसी एजेंट से बात करनी है')->json('data');
        $this->assertSame('hi', $r['language']);
        $this->assertSame('hi-IN', $r['locale']);
        $this->assertTrue($r['transfer']);
    }

    public function test_plivo_needs_a_valid_signature_and_speaks_back(): void
    {
        $this->turnOnVoice('plivo');
        $params = ['CallUUID' => 'abc-123', 'From' => '919876543210', 'To' => '918000000000'];
        $this->post('/api/assistant/voice/plivo/answer', $params, ['X-Plivo-Signature-V3' => 'nope', 'X-Plivo-Signature-V3-Nonce' => '1'])->assertUnauthorized();

        $sign = function (string $url, array $p) {
            ksort($p, SORT_STRING);
            $pairs = '';
            foreach ($p as $k => $v) {
                $pairs .= $k.$v;
            }

            return ['X-Plivo-Signature-V3' => base64_encode(hash_hmac('sha256', $url.'.'.$pairs.'.n0nce', 'plivo-token', true)), 'X-Plivo-Signature-V3-Nonce' => 'n0nce'];
        };
        $url = url('/api/assistant/voice/plivo/answer');
        $xml = $this->post($url, $params, $sign($url, $params))->assertOk()->getContent();
        $this->assertStringContainsString('<GetInput', $xml);
        $this->assertStringContainsString('inputType="speech"', $xml);
        $this->assertStringContainsString('this is Samira from FyndMyTrip', $xml);

        $p2 = $params + ['Speech' => 'connect me to a human'];
        $url2 = url('/api/assistant/voice/plivo/input');
        $xml2 = $this->post($url2, $p2, $sign($url2, $p2))->assertOk()->getContent();
        $this->assertStringContainsString('<Dial><Number>+918012345678</Number></Dial>', $xml2);
    }

    public function test_guard_router_and_language_rules(): void
    {
        $g = new SensitiveDataGuard;
        $this->assertTrue($g->scan('card 5555 5555 5555 4444')['blocking']);
        $this->assertTrue($g->scan('my password is secret123')['blocking']);
        $this->assertFalse($g->scan('call me on +91 98765 43210')['blocking']);
        $this->assertSame([], $g->scan('booking FMTFL25122501')['kinds']);
        $this->assertSame(['pan'], $g->scan('PAN ABCPE1234F')['kinds']);

        $r = new IntentRouter;
        $now = Carbon::create(2026, 12, 25);
        $this->assertSame('2027-01-20', $r->date('on 20 jan', $now));
        $this->assertSame('2026-12-26', $r->date('kal', $now));
        $this->assertSame('faq', $r->route('what is your cancellation policy')['intent']);
        $this->assertSame('money', $r->route('please cancel my ticket')['intent']);

        $l = new LanguageDetector;
        $this->assertSame('ta', $l->detect('விமானம் வேண்டும்'));
        $this->assertSame('hi-Latn', $l->detect('mujhe goa ka hotel chahiye kal se'));
    }
}
