<?php

namespace Tests\Feature;

use App\Domains\Automation\Models\WorkflowRule;
use App\Domains\Automation\Models\WorkflowRun;
use App\Domains\Automation\Services\AskDataService;
use App\Domains\Automation\Services\AutoTicketingService;
use App\Domains\Automation\Services\WorkflowEngine;
use App\Domains\Automation\Services\Forecaster;
use App\Domains\Automation\Services\InsightsService;
use App\Domains\Automation\Services\SmartRankingService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\Support\FlakyFlightSupplier;
use Tests\TestCase;

/** AI & automation: auto-ticketing, workflow rules, insights, Ask your data, own AI key. */
class AiAutomationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        config(['suppliers.adapters.FLAKY' => FlakyFlightSupplier::class]);
        FlakyFlightSupplier::reset();
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        // The robot only calls a supplier that is connected and switched on.
        $flaky = \App\Domains\Suppliers\Models\Supplier::create(['code' => 'FLAKY', 'name' => 'Flaky', 'supported_modules' => ['flight'], 'adapter_class' => FlakyFlightSupplier::class]);
        \App\Domains\Suppliers\Models\TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $flaky->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        app(SettingsService::class)->put('monitoring', ['alert_emails' => ['ops@example.com']]);
    }

    protected function booking(array $attrs = [], ?Carbon $at = null): Booking
    {
        $b = new Booking(array_merge([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $this->customer->id, 'module' => 'flight', 'status' => Booking::STATUS_HELD,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'FLAKY', 'supplier_booking_ref' => 'PNR'.random_int(1000, 9999),
            'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00', 'markup_amount' => '500.00', 'commission_amount' => '0.00',
            'currency' => 'INR', 'total_amount' => '5000.00', 'passenger_count' => 1,
            'contact_email' => 'traveller@example.com', 'travel_date_start' => now()->addDays(10)->toDateString(),
        ], $attrs));
        if ($at) {
            $b->booking_code = 'TEST'.str_pad((string) random_int(1, 99999999), 8, '0');
            $b->created_at = $at;
            $b->updated_at = $at;
        }
        $b->save();

        return $b;
    }

    /** A paid booking the supplier refused. */
    protected function failedPaidBooking(array $attrs = []): Booking
    {
        $b = $this->booking($attrs);
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $b->id, 'tenant_id' => $b->tenant_id, 'gateway' => 'razorpay', 'amount' => '5000.00',
            'currency' => 'INR', 'status' => PaymentTransaction::STATUS_SUCCESS, 'gateway_payment_id' => 'pay_123', 'method' => 'card']);
        $svc = app(BookingStatusService::class);
        $svc->transition($b, Booking::STATUS_CONFIRMED);
        $svc->transition($b->fresh(), Booking::STATUS_FAILED, null, 'Airline system timeout');

        return $b->fresh();
    }

    // ---- auto-ticketing ---------------------------------------------------

    public function test_failed_paid_booking_is_retried_on_a_back_off_schedule_and_ticketed(): void
    {
        FlakyFlightSupplier::reset(failures: 1);
        $b = $this->failedPaidBooking();
        $robot = app(AutoTicketingService::class);

        // First pass only schedules the first attempt (2 minutes later).
        $this->assertSame(0, $robot->run()['ticketed']);
        $this->assertSame(0, FlakyFlightSupplier::$confirmCalls);

        $r = $robot->run(now()->addMinutes(3));
        $this->assertSame(1, $r['retrying']);
        $this->assertSame(1, $b->fresh()->metadata['auto_ticketing']['attempts']);

        // Not due yet (next wait is 5 minutes).
        $this->assertSame(0, $robot->run(now()->addMinutes(4))['ticketed'] + $robot->run(now()->addMinutes(4))['retrying']);

        $r = $robot->run(now()->addMinutes(10));
        $this->assertSame(1, $r['ticketed']);
        $fresh = $b->fresh();
        $this->assertSame(Booking::STATUS_TICKETED, $fresh->status);
        $this->assertSame(['TKT-'.$b->supplier_booking_ref], $fresh->metadata['ticket_numbers']);
        $this->assertSame('done', $fresh->metadata['auto_ticketing']['state']);
        $this->assertTrue(WorkflowRun::query()->where('booking_id', $b->id)->where('outcome', 'done')->exists());

        // Done bookings are left alone.
        $this->assertSame(0, $robot->run(now()->addHour())['checked']);
    }

    public function test_supplier_that_already_ticketed_is_not_asked_to_ticket_again(): void
    {
        FlakyFlightSupplier::reset(retrieveStatus: 'ticketed');
        $b = $this->booking();
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $b->id, 'tenant_id' => $b->tenant_id, 'gateway' => 'razorpay', 'amount' => '5000.00', 'currency' => 'INR', 'status' => 'success']);
        app(BookingStatusService::class)->transition($b, Booking::STATUS_CONFIRMED);
        Booking::withoutTenantScope()->whereKey($b->id)->update(['updated_at' => now()->subMinutes(30)]);

        app(AutoTicketingService::class)->run(now()->addMinutes(1)); // schedules
        app(AutoTicketingService::class)->run(now()->addMinutes(5));

        $this->assertSame(Booking::STATUS_TICKETED, $b->fresh()->status);
        $this->assertSame(0, FlakyFlightSupplier::$confirmCalls);
        $this->assertSame(['OLD-'.$b->supplier_booking_ref], $b->fresh()->metadata['ticket_numbers']);
    }

    public function test_gives_up_after_the_last_attempt_and_alerts_or_refunds(): void
    {
        app(SettingsService::class)->put('automation', ['auto_ticketing' => ['max_attempts' => 2, 'retry_minutes' => [0, 0], 'give_up_action' => 'refund']]);
        FlakyFlightSupplier::reset(failures: 99);
        $b = $this->failedPaidBooking();
        $robot = app(AutoTicketingService::class);
        $robot->run(now()->addMinute());
        $robot->run(now()->addMinutes(2));
        $r = $robot->run(now()->addMinutes(3));

        $this->assertSame(2, FlakyFlightSupplier::$confirmCalls);
        $this->assertSame('gave_up', $b->fresh()->metadata['auto_ticketing']['state']);
        $this->assertTrue(RefundTransaction::withoutGlobalScopes()->where('booking_id', $b->id)->exists());
        $this->assertStringContainsString('refunded automatically', WorkflowRun::query()->latest('id')->value('summary'));
        $this->assertSame(0, $robot->run(now()->addHour())['checked']);
    }

    public function test_switched_off_robot_does_nothing(): void
    {
        app(SettingsService::class)->put('automation', ['auto_ticketing' => ['enabled' => false]]);
        $this->failedPaidBooking();
        $this->assertSame(0, app(AutoTicketingService::class)->run(now()->addHour())['checked']);
    }

    // ---- workflow rules ------------------------------------------------------

    public function test_event_rule_runs_once_when_conditions_match(): void
    {
        $rule = WorkflowRule::query()->create(['name' => 'VIP', 'trigger' => 'booking_paid', 'is_enabled' => true,
            'conditions' => ['min_amount' => 100000, 'modules' => ['flight']],
            'actions' => [['type' => 'tag', 'tag' => 'VIP'], ['type' => 'create_ticket', 'subject' => 'Look after {{booking_code}}', 'priority' => 'high'], ['type' => 'alert_staff', 'text' => 'Big one']]]);
        $svc = app(BookingStatusService::class);

        $small = $this->booking();
        $svc->transition($small, Booking::STATUS_CONFIRMED);
        $this->assertSame(0, WorkflowRun::query()->where('rule_id', $rule->id)->count());

        $big = $this->booking(['total_amount' => '250000.00', 'gross_amount' => '250000.00']);
        $svc->transition($big, Booking::STATUS_CONFIRMED);
        $this->assertSame(['VIP'], $big->fresh()->metadata['tags']);
        $ticket = SupportTicket::withoutGlobalScopes()->where('booking_id', $big->id)->firstOrFail();
        $this->assertSame('high', $ticket->priority);
        $this->assertStringContainsString($big->booking_code, $ticket->subject);
        $this->assertSame(1, $rule->fresh()->run_count);

        // Same trigger again: no second run.
        app(WorkflowEngine::class)->fire('booking_paid', $big->fresh());
        $this->assertSame(1, SupportTicket::withoutGlobalScopes()->where('booking_id', $big->id)->count());
    }

    public function test_timed_rule_cancels_unpaid_holds_and_messages_customers(): void
    {
        WorkflowRule::query()->create(['name' => 'Nudge', 'trigger' => 'hold_unpaid', 'is_enabled' => true, 'conditions' => ['wait' => 20],
            'actions' => [['type' => 'message_customer', 'channels' => ['email'], 'subject' => 'Pay for {{booking_code}}', 'body' => 'Hi {{customer_name}}, pay now.']]]);
        WorkflowRule::query()->create(['name' => 'Release', 'trigger' => 'hold_unpaid', 'is_enabled' => true, 'conditions' => ['wait' => 120], 'actions' => [['type' => 'cancel_hold']]]);
        $held = $this->booking();
        Booking::withoutTenantScope()->whereKey($held->id)->update(['created_at' => now()->subMinutes(30)]);
        $engine = app(WorkflowEngine::class);

        $this->assertSame(1, $engine->runTimed());
        $this->assertSame(Booking::STATUS_HELD, $held->fresh()->status);
        $this->assertTrue(\App\Domains\Notifications\Models\NotificationLog::query()->where('booking_id', $held->id)->where('template_key', 'automation')->exists());
        $this->assertSame(0, $engine->runTimed(), 'the nudge is sent once');

        $this->assertSame(1, $engine->runTimed(now()->addHours(2)));
        $this->assertSame(Booking::STATUS_CANCELLED, $held->fresh()->status);
    }

    public function test_rules_api_recipes_preview_and_validation(): void
    {
        Sanctum::actingAs($this->admin);
        $meta = $this->getJson('/api/admin/ai/rules')->assertOk()->json('meta');
        $this->assertArrayHasKey('hold_unpaid', $meta['triggers']);
        $this->assertGreaterThanOrEqual(6, count($meta['recipes']));

        $id = $this->postJson('/api/admin/ai/rules', ['recipe' => 'vip_alert'])->assertCreated()->json('data.id');
        $this->assertFalse(WorkflowRule::query()->find($id)->is_enabled, 'recipes start switched off');
        $this->putJson("/api/admin/ai/rules/{$id}", ['is_enabled' => true])->assertOk();
        $this->assertTrue(WorkflowRule::query()->find($id)->is_enabled);

        $big = $this->booking(['total_amount' => '300000.00']);
        app(BookingStatusService::class)->transition($big, Booking::STATUS_CONFIRMED);
        $this->assertSame(1, $this->postJson("/api/admin/ai/rules/{$id}/preview")->assertOk()->json('data.matches'));

        $this->postJson('/api/admin/ai/rules', ['name' => 'Bad', 'trigger' => 'booking_paid', 'actions' => [['type' => 'cancel_hold']]])->assertStatus(422);
        $this->postJson('/api/admin/ai/rules', ['name' => 'Bad', 'trigger' => 'nope', 'actions' => [['type' => 'tag', 'tag' => 'x']]])->assertStatus(422);
        $this->postJson('/api/admin/ai/rules', ['name' => 'Ok', 'trigger' => 'booking_failed', 'conditions' => ['modules' => ['hotel']], 'actions' => [['type' => 'tag', 'tag' => 'x']]])->assertCreated();
        $this->deleteJson("/api/admin/ai/rules/{$id}")->assertOk();
    }

    public function test_only_platform_staff_can_use_it(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($agency, User::ROLE_AGENT));
        $this->getJson('/api/admin/ai/overview')->assertForbidden();
        $this->getJson('/api/admin/ai/rules')->assertForbidden();
        $this->postJson('/api/admin/ai/ask', ['question' => 'sales'])->assertForbidden();

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_STAFF));
        $this->getJson('/api/admin/ai/overview')->assertOk();
        $this->putJson('/api/admin/ai/provider', ['provider' => 'openai'])->assertForbidden();
    }

    // ---- insights, forecast, Ask your data -------------------------------------

    public function test_holt_winters_learns_a_weekly_pattern(): void
    {
        $series = [];
        for ($i = 0; $i < 56; $i++) {
            $series[] = in_array($i % 7, [5, 6], true) ? 30 : 10; // busy weekends
        }
        $f = Forecaster::holtWinters($series, 7);
        $this->assertSame('holt_winters_weekly', $f['method']);
        // Day 56 is index 0 of the cycle (a weekday); days 61-62 are the weekend.
        $this->assertEqualsWithDelta(10, $f['forecast'][0], 3);
        $this->assertEqualsWithDelta(30, $f['forecast'][5], 3);
        $this->assertSame('moving_average', Forecaster::holtWinters([1, 2, 3], 3)['method']);
    }

    public function test_overview_flags_an_unusual_day_and_builds_a_briefing(): void
    {
        $today = now()->startOfDay();
        for ($d = 2; $d <= 29; $d++) {
            $this->booking(['status' => Booking::STATUS_TICKETED], $today->copy()->subDays($d)->addHours(10));
        }
        for ($i = 0; $i < 6; $i++) { // yesterday: 6 failures, usually none
            $this->booking(['status' => Booking::STATUS_FAILED], $today->copy()->subDay()->addHours(9));
        }
        $o = app(InsightsService::class)->overview();
        $this->assertContains('failed', array_column($o['anomalies'], 'metric'));
        $this->assertCount(14, $o['forecast']['bookings']);
        $this->assertNotEmpty($o['briefing']['lines']);

        Sanctum::actingAs($this->admin);
        $r = $this->getJson('/api/admin/ai/overview')->assertOk();
        $this->assertSame('rules', $r->json('data.insights.briefing.source'));
        $this->assertFalse($r->json('data.ai.active'));
    }

    public function test_ask_your_data_understands_plain_questions(): void
    {
        $ask = app(AskDataService::class);
        $now = Carbon::parse('2026-11-30 12:00');
        $p = $ask->parse('Sales by service last month', $now);
        $this->assertSame(['sales', 'module', '2026-10-01', '2026-10-31'], [$p['metric'], $p['group'], $p['from'], $p['to']]);
        $p = $ask->parse('how many hotel bookings failed this week', $now);
        $this->assertSame(['failed', ['hotel']], [$p['metric'], $p['modules']]);
        $p = $ask->parse('average booking value last 90 days', $now);
        $this->assertSame(['average', '2026-09-02'], [$p['metric'], $p['from']]);
        $this->assertSame('route', $ask->parse('top routes this year', $now)['group']);

        $this->booking(['status' => Booking::STATUS_TICKETED, 'total_amount' => '7000.00']);
        $this->booking(['status' => Booking::STATUS_TICKETED, 'module' => 'hotel', 'total_amount' => '3000.00']);
        Sanctum::actingAs($this->admin);
        $r = $this->postJson('/api/admin/ai/ask', ['question' => 'sales by service today'])->assertOk();
        $this->assertSame(10000.0, (float) $r->json('data.total'));
        $this->assertSame('Flights', $r->json('data.rows.0.label'));
        $this->assertStringContainsString('₹10,000', $r->json('data.answer'));
    }

    // ---- smart ranking -----------------------------------------------------------

    public function test_smart_ranking_scores_and_tags_flights(): void
    {
        $offers = [
            ['gross_amount' => 4000, 'duration_minutes' => 300, 'stops' => 1, 'carrier_or_provider' => 'AI', 'segments' => [['departure_at' => '2026-12-10T02:00:00']]],
            ['gross_amount' => 4300, 'duration_minutes' => 125, 'stops' => 0, 'carrier_or_provider' => '6E', 'is_refundable' => true, 'baggage_allowance_kg' => 15, 'segments' => [['departure_at' => '2026-12-10T09:00:00']]],
            ['gross_amount' => 9000, 'duration_minutes' => 120, 'stops' => 0, 'carrier_or_provider' => 'UK', 'segments' => [['departure_at' => '2026-12-10T10:00:00']]],
        ];
        $r = app(SmartRankingService::class)->rank($offers);
        $this->assertContains('Cheapest', $r[0]['smart_tags']);
        $this->assertContains('Fastest', $r[2]['smart_tags']);
        $this->assertTrue($r[1]['smart_recommended'] ?? false);
        $this->assertContains('Best value', $r[1]['smart_tags']);
        $this->assertGreaterThan($r[0]['smart_score'], $r[1]['smart_score']);
    }

    // ---- own AI connection (optional) ------------------------------------------------

    public function test_own_ai_key_is_stored_encrypted_never_returned_and_used_for_chat(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => 'Hello from your model']]]])]);
        Sanctum::actingAs($this->admin);
        $r = $this->putJson('/api/admin/ai/provider', ['provider' => 'openai', 'base_url' => 'https://api.groq.com/openai/v1', 'model' => 'llama-3.1-8b-instant', 'api_key' => 'gsk_secret_1234'])->assertOk();
        $this->assertTrue($r->json('data.active'));
        $this->assertSame('••••1234', $r->json('data.key_hint'));
        $this->assertStringNotContainsString('gsk_secret', json_encode($r->json()));
        $this->assertStringNotContainsString('gsk_secret', json_encode(app(SettingsService::class)->get('ai')));

        $this->postJson('/api/admin/ai/provider/test')->assertOk()->assertJsonPath('ok', true);
        $this->getJson('/api/assistant/status')->assertJsonPath('enabled', true);
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertOk()->assertJsonPath('reply', 'Hello from your model');
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer gsk_secret_1234') && str_ends_with($req->url(), '/chat/completions'));

        // Saving without a key keeps the old key; switching to none turns it off.
        $this->putJson('/api/admin/ai/provider', ['provider' => 'openai', 'base_url' => 'https://api.groq.com/openai/v1', 'model' => 'x'])->assertJsonPath('data.has_key', true);
        $this->putJson('/api/admin/ai/provider', ['provider' => 'none'])->assertJsonPath('data.active', false);
        $this->getJson('/api/assistant/status')->assertJsonPath('enabled', false);
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(503);
    }

    public function test_ai_rewords_the_briefing_but_falls_back_to_rules_when_it_fails(): void
    {
        Http::fake(['*' => Http::sequence()->push(['content' => [['text' => "- Bookings steady\n- Check supplier FLAKY"]]])->push('down', 500)]);
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/ai/provider', ['provider' => 'anthropic', 'api_key' => 'sk-ant-x'])->assertOk();
        $this->assertSame('ai', $this->getJson('/api/admin/ai/briefing')->json('data.source'));
        $this->assertSame('rules', $this->getJson('/api/admin/ai/briefing')->json('data.source'));
    }
}
