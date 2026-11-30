<?php

namespace Tests\Feature;

use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Quotes\Models\Quote;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Agent quotations: markup maths, scoping, sharing, the client link and the answer. */
class QuoteTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function agent(): User
    {
        $agency = $this->createChildTenant($this->createMasterTenant(), Tenant::TYPE_AGENT, ['name' => 'Sky Holidays']);
        $u = $this->createUserForTenant($agency, User::ROLE_AGENT);
        Sanctum::actingAs($u, ['*']);

        return $u;
    }

    protected function payload(array $over = []): array
    {
        return $over + [
            'title' => 'Goa family trip, 3 nights',
            'customer_name' => 'Priya Shah', 'customer_email' => 'priya@example.com', 'customer_phone' => '9876543210',
            'valid_until' => now()->addDays(3)->toDateString(), 'notes' => 'Breakfast included.',
            'items' => [
                ['module' => 'flight', 'option_label' => 'Option A', 'title' => 'DEL → GOI · IndiGo 6E-501', 'subtitle' => 'Non-stop · 2h 35m', 'travel_date' => now()->addDays(20)->toDateString(), 'pax' => 3,
                    'net_amount' => 15000, 'markup_type' => 'percent', 'markup_value' => 10, 'details' => ['Departs' => '06:10 DEL', 'Baggage' => '15 kg'], 'source' => ['supplier_code' => 'MOCKAIR', 'external_id' => 'X1', 'net_amount' => 15000]],
                ['module' => 'hotel', 'option_label' => 'Option A', 'title' => 'Taj Holiday Village', 'net_amount' => 21000.5, 'markup_type' => 'fixed', 'markup_value' => 1999],
            ],
        ];
    }

    public function test_agent_creates_quote_with_markup_and_totals(): void
    {
        $this->agent();
        $q = $this->postJson('/api/quotes', $this->payload())->assertCreated()->json('data');
        $this->assertSame('draft', $q['status']);
        $this->assertSame('1500.00', $q['items'][0]['markup_amount']);
        $this->assertSame('16500.00', $q['items'][0]['sell_amount']);
        $this->assertSame('22999.50', $q['items'][1]['sell_amount']);
        $this->assertSame('39499.50', $q['sell_total']);
        $this->assertSame('3499.00', $q['markup_total']);
        $this->assertStringContainsString('/quote/', $q['share_url']);

        $this->postJson('/api/quotes', $this->payload(['items' => [['module' => 'other', 'title' => 'X', 'net_amount' => 100, 'markup_type' => 'percent', 'markup_value' => 150]]]))->assertStatus(422);

        $list = $this->getJson('/api/quotes?per_page=50&search=Priya')->assertOk();
        $this->assertSame(1, $list->json('total'));
        $this->assertSame('3499.00', $list->json('stats.markup_total'));
    }

    public function test_customers_cannot_quote_and_other_agencies_cannot_see(): void
    {
        $this->agent();
        $id = $this->postJson('/api/quotes', $this->payload())->json('data.id');

        Sanctum::actingAs($this->createUserForTenant($this->createMasterTenant(), User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/quotes')->assertForbidden();

        $other = $this->createChildTenant($this->createMasterTenant(), Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($other, User::ROLE_AGENT), ['*']);
        $this->getJson("/api/quotes/{$id}")->assertNotFound();
        $this->assertSame(0, $this->getJson('/api/quotes')->json('total'));

        Sanctum::actingAs($this->createUserForTenant($this->createMasterTenant(), User::ROLE_STAFF), ['*']);
        $this->getJson("/api/quotes/{$id}")->assertOk();
    }

    public function test_share_by_email_and_whatsapp_link(): void
    {
        Mail::fake();
        $this->agent();
        $id = $this->postJson('/api/quotes', $this->payload())->json('data.id');
        $r = $this->postJson("/api/quotes/{$id}/send", ['channels' => ['email', 'link']])->assertOk();
        $this->assertSame('sent', $r->json('data.status'));
        $this->assertStringStartsWith('https://wa.me/919876543210?text=', $r->json('whatsapp_url'));
        $this->assertSame(1, NotificationLog::query()->withoutGlobalScopes()->where('template_key', 'quote_shared')->get()->where('recipient', 'priya@example.com')->count());
    }

    public function test_client_link_hides_costs_and_records_the_answer(): void
    {
        Mail::fake();
        $agent = $this->agent();
        $q = $this->postJson('/api/quotes', $this->payload())->json('data');
        $this->postJson("/api/quotes/{$q['id']}/send", ['channels' => ['link']])->assertOk();
        $token = Quote::find($q['id'])->token;

        $this->app['auth']->forgetGuards();
        $view = $this->getJson("/api/public/quotes/{$token}")->assertOk()->json('data');
        $this->assertSame('viewed', $view['status']);
        $this->assertSame('Sky Holidays', $view['agency']['name']);
        $json = json_encode($view);
        foreach (['net_amount', 'markup', 'MOCKAIR', 'supplier_code', '15000'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret);
        }
        $this->assertSame('16500.00', $view['items'][0]['price']);

        $this->postJson("/api/public/quotes/{$token}/respond", ['decision' => 'accept', 'item_ids' => [$view['items'][0]['id']], 'message' => 'Please book the flight'])
            ->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->postJson("/api/public/quotes/{$token}/respond", ['decision' => 'decline'])->assertStatus(422);
        $this->assertSame(1, NotificationLog::query()->withoutGlobalScopes()->where('template_key', 'quote_response')->get()->where('recipient', $agent->email)->count());

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/quotes/{$q['id']}", $this->payload())->assertStatus(422);
        $copy = $this->postJson("/api/quotes/{$q['id']}/duplicate")->assertCreated()->json('data');
        $this->assertSame('draft', $copy['status']);
        $this->assertCount(2, $copy['items']);
        $this->deleteJson("/api/quotes/{$copy['id']}")->assertOk();
        $this->deleteJson("/api/quotes/{$q['id']}")->assertStatus(422);
    }

    public function test_expired_quote_cannot_be_accepted_and_pdf_renders(): void
    {
        $this->agent();
        $q = $this->postJson('/api/quotes', $this->payload())->json('data');
        $this->get("/api/quotes/{$q['id']}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

        $m = Quote::find($q['id']);
        $m->forceFill(['valid_until' => now()->subDay()->toDateString(), 'status' => 'sent'])->save();
        $this->getJson('/api/quotes?status=expired')->assertJsonPath('total', 1);
        $this->postJson("/api/public/quotes/{$m->token}/respond", ['decision' => 'accept'])->assertStatus(422);
        $this->getJson('/api/public/quotes/'.str_repeat('a', 32))->assertNotFound();
    }
}
