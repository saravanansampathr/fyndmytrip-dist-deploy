<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Crm\Models\PaymentRequest;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\CustomerFare;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * CRM lead to cash (Jan 2027): lead details and stages, quote, payment link by email /
 * WhatsApp, paid link → confirmed booking → invoice with GST on our service charge only
 * (embassy fee as a pure-agent reimbursement), expiry and cancel, who may see what.
 */
class CrmLeadToCashTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.allow_simulated_payments' => true, 'security.is_live_api' => false, 'app.frontend_url' => 'https://fyndmytrip.test']);
        $this->master = $this->createMasterTenant();
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['name' => 'Amirtha']);
        Sanctum::actingAs($this->staff, ['*']);
    }

    protected function visaLead(array $over = []): Lead
    {
        return Lead::query()->create($over + [
            'tenant_id' => $this->master->id, 'source' => Lead::SOURCE_VISA_CHECKLIST, 'subject' => 'Russia', 'subject_ref' => 'RU',
            'name' => 'Saravana K', 'email' => 'saravana@example.com', 'phone' => '+919841811880', 'marketing_consent' => true,
        ]);
    }

    protected function request(Lead $lead, array $over = []): array
    {
        return $this->postJson('/api/payment-requests', $over + [
            'lead_id' => $lead->id, 'module' => 'visa', 'title' => 'Russia e-visa, 1 traveller', 'customer_name' => $lead->name,
            'customer_email' => $lead->email, 'customer_phone' => $lead->phone, 'travellers' => 1, 'traveller_names' => ['Saravana K'],
            'travel_date' => now()->addDays(30)->toDateString(), 'pass_through_amount' => 6000, 'pass_through_label' => 'Embassy visa fee', 'service_charge' => 1500,
        ])->assertCreated()->json('data');
    }

    protected function token(int $id): string
    {
        return PaymentRequest::query()->findOrFail($id)->token;
    }

    public function test_lead_details_stages_notes_follow_up_and_quote(): void
    {
        $lead = $this->visaLead();
        $colleague = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['name' => 'Ravi']);

        $d = $this->getJson("/api/leads/{$lead->id}")->assertOk()->json('data');
        $this->assertSame(['new', 'New', 'visa'], [$d['stage'], $d['stage_label'], $d['module_guess']]);
        $this->assertContains($colleague->id, array_column($d['assignable'], 'id'));

        $this->putJson("/api/leads/{$lead->id}", ['assigned_to' => $colleague->id, 'follow_up_at' => now()->addDay()->toDateTimeString(), 'details' => ['travellers' => 2, 'requirements' => 'Business visa']])->assertOk();
        $this->postJson("/api/leads/{$lead->id}/notes", ['kind' => 'call', 'body' => 'Called, wants 2 visas for March.'])->assertCreated()
            ->assertJsonPath('data.stage', 'contacted');
        $this->postJson("/api/leads/{$lead->id}/convert", ['module' => 'visa', 'estimated_value' => 15540])->assertOk()
            ->assertJsonPath('data.stage', 'prospect');
        $this->assertNotNull($lead->fresh()->prospect_at);

        $q = $this->postJson("/api/leads/{$lead->id}/quote", ['title' => 'Russia business visa x2', 'items' => [
            ['title' => 'Russia business visa', 'pax' => 2, 'pass_through' => 12000, 'service_charge' => 3000],
        ]])->assertCreated();
        $this->assertSame('quoted', $q->json('data.stage'));
        $this->assertSame('15540.00', $q->json('data.quote.sell_total'), '12000 embassy + 3000 ours + 540 GST on ours only');

        $this->putJson("/api/leads/{$lead->id}", ['stage' => 'lost'])->assertStatus(422)->assertJsonValidationErrors('lost_reason');
        $kinds = array_column($this->getJson("/api/leads/{$lead->id}")->json('data.activities'), 'kind');
        foreach (['assign', 'follow_up', 'call', 'stage', 'quote'] as $k) {
            $this->assertContains($k, $kinds);
        }

        $this->getJson('/api/leads?stage=quoted')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/leads?assigned=none')->assertOk()->assertJsonPath('total', 0);

        // The follow-up reminder goes on Ravi's bell once it is due.
        $this->travel(2)->days();
        $this->artisan('crm:payment-requests')->assertSuccessful();
        if (class_exists(\App\Domains\Notifications\Models\UserNotification::class)) {
            $this->assertSame(1, \App\Domains\Notifications\Models\UserNotification::query()->where('user_id', $colleague->id)->where('type', 'lead_follow_up')->count());
            $this->artisan('crm:payment-requests')->assertSuccessful();
            $this->assertSame(1, \App\Domains\Notifications\Models\UserNotification::query()->where('user_id', $colleague->id)->where('type', 'lead_follow_up')->count(), 'once');
        }
    }

    public function test_paid_link_confirms_the_booking_and_invoices_gst_on_our_charge_only(): void
    {
        $lead = $this->visaLead();
        $pr = $this->request($lead);
        $this->assertSame(['270.00', '7770.00', 'draft'], [$pr['gst_amount'], $pr['total_amount'], $pr['status']]);
        $this->assertStringStartsWith('https://fyndmytrip.test/pay/', $pr['pay_url']);
        // The WhatsApp template's Pay now button: site from manage_url, the rest of the link per message.
        $vars = app(\App\Domains\Crm\Services\PaymentRequestService::class)->vars(PaymentRequest::query()->find($pr['id']));
        $this->assertSame('https://fyndmytrip.test/my-trips', $vars['manage_url']);
        $this->assertStringStartsWith(substr($vars['manage_url'], 0, -strlen('my-trips')), $vars['pay_url']);

        $booking = Booking::withoutTenantScope()->findOrFail($pr['booking']['id']);
        $this->assertSame([Booking::STATUS_HELD, '6000.00', '1770.00', '7770.00'], [$booking->status, (string) $booking->supplier_net_amount, (string) $booking->markup_amount, (string) $booking->total_amount]);
        $this->assertSame('payment_requested', $lead->fresh()->stage);

        $token = $this->token($pr['id']);
        $view = $this->getJson("/api/public/pay/{$token}")->assertOk()->json('data');
        $this->assertSame('open', $view['status']);
        $this->assertSame(['pass_through', 'service', 'gst'], array_column($view['lines'], 'kind'));
        $this->assertSame([6000.0, 1500.0, 270.0], array_map('floatval', array_column($view['lines'], 'amount')));
        $this->assertArrayNotHasKey('supplier_cost', $view, 'no costs on the customer page');
        $this->assertSame('viewed', PaymentRequest::query()->find($pr['id'])->status);

        $this->postJson("/api/public/pay/{$token}/checkout", ['method' => 'upi'])->assertOk()->assertJsonPath('data.mode', 'simulated');
        $paid = $this->postJson("/api/public/pay/{$token}/complete", ['method' => 'upi'])->assertOk();
        $this->assertSame('paid', $paid->json('data.status'));
        $this->assertSame($booking->booking_code, $paid->json('data.booking_code'));
        $this->postJson("/api/public/pay/{$token}/complete", ['method' => 'upi'])->assertOk()->assertJsonPath('data.status', 'paid');

        $booking->refresh();
        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->status);
        $this->assertSame(1, PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)->where('status', PaymentTransaction::STATUS_SUCCESS)->count());

        $inv = InvoiceDocument::query()->where('booking_id', $booking->id)->where('type', InvoiceDocument::TYPE_INVOICE)->sole();
        $this->assertSame(['7770.00', '270.00'], [(string) $inv->amount, (string) $inv->tax_amount]);
        $this->assertEquals(6000, $inv->details['pure_agent_amount']);

        $rows = collect(CustomerFare::rows($booking->fresh()));
        $this->assertEquals(6000, $rows->firstWhere('label', 'Embassy visa fee (reimbursement, no GST)')['amount']);
        $this->assertEquals(1500, $rows->firstWhere('label', 'Service charge')['amount']);
        $this->assertEqualsWithDelta(7770, $rows->sum('amount'), 0.01, 'lines add up to the total');

        $reg = collect($this->getJson('/api/admin/gst-register')->assertOk()->json('data'))->firstWhere('number', $inv->number);
        $this->assertEquals([6000, 1500, 270], [$reg['pure_agent'], $reg['taxable_value'], $reg['gst']]);

        $lead->refresh();
        $this->assertSame(['won', $booking->id], [$lead->stage, $lead->booking_id]);
        $this->assertContains('payment', $lead->activities()->pluck('kind')->all());
        $this->get("/api/bookings/{$booking->id}/invoice.pdf")->assertOk();
    }

    public function test_send_by_email_and_whatsapp_link_without_a_provider(): void
    {
        $lead = $this->visaLead();
        $pr = $this->request($lead);
        $r = $this->postJson("/api/payment-requests/{$pr['id']}/send", ['channels' => ['email', 'whatsapp']])->assertOk();
        $this->assertSame('sent', $r->json('sent.email.status'));
        $this->assertSame('no_provider', $r->json('sent.whatsapp.status'));
        $this->assertStringStartsWith('https://wa.me/919841811880?text=', $r->json('sent.whatsapp.link'));
        $this->assertSame('sent', $r->json('data.status'));

        $mails = app('mailer')->getSymfonyTransport()->messages()->all();
        $text = end($mails)->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('/pay/'.$this->token($pr['id']), $text);
        $this->assertStringContainsString('Embassy visa fee (paid on your behalf, no GST): ₹6,000.00', $text);
        $this->assertStringContainsString('Total: ₹7,770.00', $text);
    }

    public function test_cancel_and_expiry_release_the_held_booking_without_telling_the_customer(): void
    {
        $lead = $this->visaLead();
        $a = $this->request($lead);
        $this->postJson("/api/payment-requests/{$a['id']}/cancel", ['reason' => 'Customer changed plans'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(Booking::STATUS_CANCELLED, Booking::withoutTenantScope()->find($a['booking']['id'])->status);
        $this->assertSame(0, \App\Domains\Notifications\Models\NotificationLog::query()->where('template_key', 'booking_cancelled')->count());
        $this->postJson('/api/public/pay/'.$this->token($a['id']).'/checkout', ['method' => 'upi'])->assertStatus(422);

        $b = $this->request($lead, ['module' => 'holiday', 'title' => 'Kerala 4 nights', 'pass_through_amount' => 0, 'service_charge' => 20000, 'expires_in_days' => 1]);
        $rate = app(\App\Domains\Settings\Services\TaxService::class)->gstRate('holiday');
        $this->assertEquals(round(20000 * $rate / 100, 2), (float) $b['gst_amount'], 'GST rate for the service from Tax settings');
    }

    public function test_a_link_the_gateway_reported_paid_is_confirmed_by_the_schedule(): void
    {
        $lead = $this->visaLead();
        $pr = $this->request($lead);
        PaymentTransaction::withoutTenantScope()->whereKey(PaymentRequest::query()->find($pr['id'])->payment_transaction_id)
            ->update(['gateway_payment_id' => 'pay_test_1']);
        $this->artisan('crm:payment-requests')->assertSuccessful();
        $this->assertSame('paid', PaymentRequest::query()->find($pr['id'])->status);
        $this->assertSame(Booking::STATUS_CONFIRMED, Booking::withoutTenantScope()->find($pr['booking']['id'])->status);
    }

    public function test_expired_link_is_released_by_the_schedule(): void
    {
        $lead = $this->visaLead();
        $pr = $this->request($lead, ['expires_in_days' => 1]);
        $this->travel(3)->days();
        $this->artisan('crm:payment-requests')->assertSuccessful();
        $this->assertSame('expired', PaymentRequest::query()->find($pr['id'])->status);
        $this->assertSame(Booking::STATUS_CANCELLED, Booking::withoutTenantScope()->find($pr['booking']['id'])->status);
        $this->getJson('/api/public/pay/'.$this->token($pr['id']))->assertOk()->assertJsonPath('data.status', 'expired');
    }

    public function test_who_may_see_leads_and_payment_requests(): void
    {
        $lead = $this->visaLead();
        $pr = $this->request($lead);

        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sunrise Holidays']);
        Sanctum::actingAs($this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN), ['*']);
        $this->getJson("/api/leads/{$lead->id}")->assertNotFound();
        $this->getJson("/api/payment-requests/{$pr['id']}")->assertNotFound();
        $this->getJson('/api/payment-requests')->assertOk()->assertJsonPath('total', 0);

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_CUSTOMER), ['*']);
        $this->getJson("/api/leads/{$lead->id}")->assertForbidden();
        $this->postJson('/api/payment-requests', [])->assertForbidden();

        $this->getJson('/api/public/pay/'.str_repeat('a', 40))->assertNotFound();
    }
}
