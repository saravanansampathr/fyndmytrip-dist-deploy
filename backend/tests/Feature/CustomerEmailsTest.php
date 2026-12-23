<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\NewsletterSubscriber;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Services\EmailRenderer;
use App\Domains\Notifications\Services\NotificationService;
use App\Http\Controllers\Api\EmailPreferencesController;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Branded HTML emails, trip reminders, abandoned searches, promotions, unsubscribe. */
class CustomerEmailsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['mail.default' => 'array']);
        $this->seed(RolePermissionSeeder::class);
    }

    protected function sent(): \Illuminate\Support\Collection
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage());
    }

    protected function booking($tenant, User $by, array $over = []): Booking
    {
        return Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $tenant->id, 'created_by_user_id' => $by->id, 'module' => 'flight', 'status' => Booking::STATUS_TICKETED,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00',
            'markup_amount' => '300.00', 'commission_amount' => '0.00', 'currency' => 'INR', 'total_amount' => '5000.00', 'passenger_count' => 1,
            'contact_email' => 'traveller@example.com', 'travel_date_start' => now()->addDay()->toDateString(),
            'metadata' => ['origin' => 'MAA', 'destination' => 'DEL'],
        ], $over));
    }

    public function test_booking_email_is_branded_html_with_plain_text_and_partner_colours(): void
    {
        $master = $this->createMasterTenant();
        $partner = $this->createChildTenant($master, \App\Domains\Tenancy\Models\Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Holidays', 'config' => ['theme' => ['primary_color' => '#0a7d55']]]);
        $user = $this->createUserForTenant($partner, User::ROLE_CUSTOMER);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $this->booking($partner, $user));

        $mail = $this->sent()->first();
        $this->assertNotNull($mail);
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('Booking confirmed', $html);
        $this->assertStringContainsString('#0a7d55', $html, 'partner colour');
        $this->assertStringContainsString('Acme Holidays', $html);
        $this->assertStringNotContainsString('FyndMyTrip', $html, 'no platform name on a partner email');
        $this->assertStringContainsString('View my booking', $html);
        $this->assertMatchesRegularExpression('/Booking ID<\/td>\s*<td[^>]*>[^<]+</', $html);
        $this->assertStringContainsString('Dear', (string) $mail->getTextBody(), 'plain-text part kept');
    }

    public function test_booking_confirmed_email_carries_the_ticket_pdf(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $booking = $this->booking($master, $user, ['booking_code' => 'FMTFL99']);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $booking);

        $mail = $this->sent()->first();
        $this->assertNotNull($mail);
        $files = $mail->getAttachments();
        $this->assertCount(1, $files, 'the e-ticket is attached');
        $this->assertSame('FMTFL99-eticket.pdf', $files[0]->getFilename());
        $this->assertSame('application/pdf', $files[0]->getMediaType().'/'.$files[0]->getMediaSubtype());
        $this->assertStringStartsWith('%PDF', $files[0]->getBody());

        // Other messages (and bookings without a ticket, like visas) carry no file.
        app('mailer')->getSymfonyTransport()->messages()->splice(0);
        app(NotificationService::class)->sendForBooking('booking_cancelled', $booking, ['reason' => 'test']);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $this->booking($master, $user, ['module' => 'visa']));
        foreach ($this->sent() as $m) {
            $this->assertCount(0, $m->getAttachments());
        }
    }

    public function test_trip_reminder_goes_once_the_day_before(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $this->booking($master, $user);
        $this->booking($master, $user, ['travel_date_start' => now()->addDays(5)->toDateString()]);
        $this->artisan('notifications:trip-reminders')->assertSuccessful();
        $this->artisan('notifications:trip-reminders')->assertSuccessful();
        $this->assertSame(1, NotificationLog::withoutTenantScope()->where('template_key', 'trip_reminder')->where('channel', 'email')->count());
        $this->assertStringContainsString('Your trip is coming up', (string) $this->sent()->first()->getHtmlBody());
    }

    public function test_abandoned_search_only_with_consent_and_without_booking_and_unsubscribe_works(): void
    {
        $master = $this->createMasterTenant();
        $yes = $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'yes@example.com']);
        $yes->forceFill(['marketing_consent' => true])->save();
        $no = $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'no@example.com']);
        foreach ([$yes, $no] as $u) {
            Sanctum::actingAs($u);
            $this->postJson('/api/flights/search', ['trip_type' => 'one_way', 'origin' => 'MAA', 'destination' => 'DEL', 'departure_date' => now()->addDays(9)->toDateString(), 'adults' => 1, 'cabin_class' => 'economy']);
        }
        $this->assertSame(1, SearchEvent::query()->count(), 'only the consenting customer is recorded');
        SearchEvent::query()->update(['searched_at' => now()->subHours(3)]);

        $this->artisan('notifications:abandoned-searches')->assertSuccessful();
        $mails = $this->sent();
        $this->assertCount(1, $mails);
        $html = (string) $mails->first()->getHtmlBody();
        $this->assertStringContainsString('MAA → DEL', $html);
        $this->assertStringContainsString('/flights?from=MAA', $html);
        $this->assertStringContainsString('Unsubscribe', $html);

        // Second run: nothing new.
        $this->artisan('notifications:abandoned-searches')->assertSuccessful();
        $this->assertCount(1, $this->sent());

        // The signed link turns offers off; a tampered one is refused.
        $this->app['auth']->forgetGuards();
        $link = EmailPreferencesController::link('yes@example.com');
        $this->get($link.'x')->assertForbidden();
        $this->get($link)->assertOk()->assertSee('You are unsubscribed');
        $this->assertFalse((bool) $yes->fresh()->marketing_consent);
    }

    public function test_promotion_reaches_opted_in_people_only(): void
    {
        $master = $this->createMasterTenant();
        NewsletterSubscriber::query()->create(['tenant_id' => $master->id, 'email' => 'sub@example.com', 'subscribed_at' => now()]);
        NewsletterSubscriber::query()->create(['tenant_id' => $master->id, 'email' => 'gone@example.com', 'subscribed_at' => now(), 'unsubscribed_at' => now()]);
        $u = $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'fan@example.com']);
        $u->forceFill(['marketing_consent' => true])->save();
        $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'quiet@example.com']);

        $this->artisan('promotions:send', ['--title' => 'Monsoon sale', '--text' => 'Up to 20% off domestic flights.', '--code' => 'MONSOON20'])->assertSuccessful();
        $to = $this->sent()->map(fn ($m) => $m->getTo()[0]->getAddress())->sort()->values()->all();
        $this->assertSame(['fan@example.com', 'sub@example.com'], $to);
        $html = (string) $this->sent()->first()->getHtmlBody();
        $this->assertStringContainsString('Monsoon sale', $html);
        $this->assertStringContainsString('MONSOON20', $html);
        $this->assertStringContainsString('Unsubscribe', $html);
    }

    public function test_renderer_turns_label_lines_into_a_table_and_link_into_a_button(): void
    {
        $html = app(EmailRenderer::class)->render('fare_drop', 'Price drop', "Hello A,\n\nTrip: MAA → DEL\n\nBook now: https://x.test/f\n\nBrand", ['unsubscribe_url' => 'https://x.test/u'], ['brand_name' => 'Brand', 'support_email' => 's@x.test', 'support_phone' => null, 'primary_color' => '#111111', 'accent_color' => '#222222']);
        $this->assertStringContainsString('>Book now</a>', $html);
        $this->assertStringContainsString('MAA → DEL', $html);
        $this->assertStringContainsString('https://x.test/u', $html);
    }

    public function test_master_emails_use_the_fyndmytrip_wordmark_and_partners_keep_their_own(): void
    {
        config(['services.platform.site_url' => 'https://fyndmytrip.com/']);
        $master = $this->createMasterTenant();
        $this->assertSame('https://fyndmytrip.com/logo-light.png', EmailRenderer::brand($master, [])['logo_url']);
        $this->assertSame('https://fyndmytrip.com/logo-light.png', EmailRenderer::brand(null, [])['logo_url']);

        $wl = $this->createChildTenant($master, 'white_label');
        $this->assertNull(EmailRenderer::brand($wl, [])['logo_url']);
        $wl->forceFill(['logo_url' => 'https://partner.example/logo.png'])->save();
        $this->assertSame('https://partner.example/logo.png', EmailRenderer::brand($wl->fresh(), [])['logo_url']);
    }
}
