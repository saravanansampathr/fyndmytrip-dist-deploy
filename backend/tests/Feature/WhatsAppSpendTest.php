<?php

namespace Tests\Feature;

use App\Domains\Settings\Services\SettingsService;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Domains\WhatsApp\Services\WhatsAppSpend;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * The monthly WhatsApp spend limit (Inbox → Settings): the estimate of what
 * Meta charges this month, offers stopping at the limit while booking
 * messages keep going, and the alert emails.
 */
class WhatsAppSpendTest extends WhatsAppTestCase
{
    protected function chat(): WhatsAppConversation
    {
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);

        $conv = WhatsAppConversation::query()->sole();
        $conv->forceFill(['marketing_opt_in_at' => now()])->save();

        return $conv;
    }

    protected function sent(WhatsAppConversation $conv, int $n, string $type, ?string $template, string $status = 'delivered'): void
    {
        for ($i = 0; $i < $n; $i++) {
            $conv->messages()->create(['tenant_id' => $conv->tenant_id, 'direction' => WhatsAppMessage::OUT, 'type' => $type,
                'template_name' => $template, 'body' => 'x', 'status' => $status, 'status_at' => now()]);
        }
    }

    public function test_the_estimate_counts_each_category_at_metas_rate_with_gst_and_free_replies(): void
    {
        $conv = $this->chat();
        $before = WhatsAppMessage::query()->where('direction', 'out')->count(); // the menu the bot sent
        $this->sent($conv, 10, 'template', 'offer_flyer_v1');
        $this->sent($conv, 2, 'template', 'offer_flyer_v1', 'failed'); // Meta does not charge failed ones
        $this->sent($conv, 4, 'template', 'booking_confirmed_v1');
        $this->sent($conv, 5, 'text', null);
        $conv->messages()->create(['tenant_id' => $conv->tenant_id, 'direction' => 'out', 'origin' => 'phone', 'type' => 'template', 'template_name' => 'offer_flyer_v1', 'body' => 'x', 'status' => 'read']);

        $m = app(WhatsAppSpend::class)->month($this->gateway->id);

        $this->assertSame(10, $m['counts']['marketing']);
        $this->assertSame(4, $m['counts']['utility']);
        $this->assertSame(5 + $before, $m['counts']['service']);
        $this->assertSame(8.63, $m['costs']['marketing']);
        $this->assertSame(0.46, $m['costs']['utility']);
        $this->assertSame(0.0, $m['costs']['service']); // inside the free 1,000
        $this->assertSame(round(9.09 * 1.18, 2), $m['total']);
        $this->assertNull($m['percent']);
        $this->assertFalse($m['reached']);
    }

    public function test_managers_set_the_limit_and_offers_stop_at_it_while_booking_messages_go_on(): void
    {
        config(['whatsapp.broadcasts.pause_microseconds' => 0]);
        $conv = $this->chat();
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'promotion_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_STAFF), ['*']);
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $this->gateway->id, 'monthly_limit' => 5])->assertForbidden();

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $this->gateway->id, 'monthly_limit' => 10, 'alert_percent' => 80])
            ->assertOk()->assertJsonPath('spend.monthly_limit', 10)->assertJsonPath('spend.alert_percent', 80);
        $this->getJson('/api/whatsapp/settings')->assertOk()->assertJsonPath('spend.monthly_limit', 10)->assertJsonPath('spend.rates.marketing', 0.8631);

        // Under the limit: a one-person offer may start.
        $make = fn () => $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Goa', 'template_key' => 'promotion', 'values' => ['offer_title' => 'Goa from INR 9,999', 'offer_code' => 'GOA10']])->assertCreated()->json('data.id');
        $first = $make();
        $this->postJson("/api/whatsapp/broadcasts/{$first}/start", ['confirm' => true])->assertOk();

        // Spend reaches the limit: the next offer is refused with the reason, automatic offers wait.
        $this->sent($conv, 12, 'template', 'promotion_v1');
        $this->assertFalse(app(WhatsAppSpend::class)->allowsMarketing($this->gateway->id));
        $second = $make();
        $this->postJson("/api/whatsapp/broadcasts/{$second}/start", ['confirm' => true])->assertStatus(422)
            ->assertJsonFragment(['message' => 'This number has reached its monthly WhatsApp spend limit of ₹10 (about ₹12 used). Offers start again next month, or raise the limit in Settings.']);

        // The started one stops instead of sending; its people are skipped with the reason.
        $metaCalls = count($this->sentToMeta());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount($metaCalls, $this->sentToMeta());
        $this->assertDatabaseHas('whatsapp_broadcast_recipients', ['broadcast_id' => $first, 'status' => 'skipped', 'error' => 'Monthly WhatsApp spend limit reached']);
        $this->assertDatabaseHas('whatsapp_broadcasts', ['id' => $first, 'status' => 'done']);

        // A booking update still goes.
        app(\App\Domains\Notifications\Services\NotificationService::class)->sendForBooking('booking_confirmed', $this->booking($this->master));
        $this->assertSame('booking_confirmed_v1', collect($this->sentToMeta())->last()['template']['name']);

        // No limit again.
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $this->gateway->id, 'monthly_limit' => 0])->assertOk();
        $this->assertTrue(app(WhatsAppSpend::class)->allowsMarketing($this->gateway->id));
    }

    public function test_a_broadcast_bigger_than_whats_left_is_refused_and_only_a_super_admin_changes_rates(): void
    {
        $this->chat();
        $spend = app(WhatsAppSpend::class);
        $spend->setCap($this->gateway->id, 1, 80, null);
        $this->assertNull($spend->refuseBroadcast($this->gateway->id, 0));
        $this->assertStringContainsString('This broadcast to 2 people costs about ₹2 with GST, and only ₹1 is left', (string) $spend->refuseBroadcast($this->gateway->id, 2));

        $partner = $this->createChildTenant($this->master, \App\Domains\Tenancy\Models\Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $partner->forceFill(['config' => ['addons' => ['whatsapp' => ['enabled' => true]]]])->save();
        $theirs = $this->metaGateway($partner->id, '3333');
        $admin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Sanctum::actingAs($admin->fresh(), ['*']);
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $this->gateway->id, 'monthly_limit' => 5])->assertNotFound(); // not their number
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $theirs->id, 'monthly_limit' => 5000, 'rates' => ['marketing' => 0.01]])->assertForbidden();
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $theirs->id, 'monthly_limit' => 5000])->assertOk()->assertJsonPath('spend.can_change_rates', false);

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->putJson('/api/whatsapp/settings/spend-cap', ['gateway_config_id' => $this->gateway->id, 'monthly_limit' => 1, 'rates' => ['marketing' => 0.9]])
            ->assertOk()->assertJsonPath('spend.rates.marketing', 0.9);
    }

    public function test_alerts_go_once_at_the_alert_level_and_once_at_the_limit(): void
    {
        $conv = $this->chat();
        app(SettingsService::class)->put('monitoring', ['alert_emails' => ['ops@example.com']]);
        $spend = app(WhatsAppSpend::class);
        $spend->setCap($this->gateway->id, 10, 80, null);

        $this->assertSame(0, $spend->sendAlerts());
        $this->sent($conv, 8, 'template', 'promotion_v1'); // about ₹8.15 = 81%
        $this->assertSame(1, $spend->sendAlerts());
        $this->assertSame(0, $spend->sendAlerts()); // not again this month
        $this->sent($conv, 2, 'template', 'promotion_v1'); // past ₹10
        $this->assertSame(1, $spend->sendAlerts());
        $this->assertSame(0, $spend->sendAlerts());
        $this->assertContains(now()->format('Y-m').':100', app(SettingsService::class)->value(WhatsAppSpend::GROUP, 'gw_'.$this->gateway->id.'.alerted'));
    }
}
