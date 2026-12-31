<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Find my booking (Dec 26 2026): a guest has no account, so "My trips" can't
 * show their booking. Booking ID + email sends a one-time link; the link
 * opens a guest session for that booking only, where they can view and
 * cancel it. A guest's refund goes back to how they paid, not to a wallet.
 */
class ManageBookingTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    /** @var array<int, array{event: string, to: string, vars: array}> */
    public array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();

        $supplier = Supplier::create([
            'code' => 'MOCKAIR',
            'name' => 'Mock Flight Supplier',
            'supported_modules' => ['flight'],
            'adapter_class' => \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::class,
        ]);
        TenantSupplierConfig::create([
            'tenant_id' => $this->master->id,
            'supplier_id' => $supplier->id,
            'credentials_encrypted' => ['api_key' => 'test'],
            'is_active' => true,
            'priority_order' => 1,
        ]);

        // Record the emails instead of sending them.
        $test = $this;
        $this->app->bind(NotificationService::class, fn ($app) => new class($app->make(\App\Domains\Notifications\Services\ChannelSender::class), $app->make(\App\Domains\Settings\Services\SettingsService::class), $test) extends NotificationService
        {
            public function __construct($sender, $settings, private $test)
            {
                parent::__construct($sender, $settings);
            }

            public function send(string $event, string $channel, string $to, array $vars, ?Tenant $tenant, ?int $bookingId = null): ?\App\Domains\Notifications\Models\NotificationLog
            {
                $this->test->sent[] = ['event' => $event, 'to' => $to, 'vars' => $vars];

                return null;
            }
        });
    }

    protected function asBearer(?string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $token ? $this->withHeader('Authorization', 'Bearer '.$token) : $this->withoutHeader('Authorization');
    }

    /** A paid, ticketed guest flight booking. */
    protected function paidGuestBooking(string $email = 'asha@example.test'): Booking
    {
        $date = now()->addDays(12)->toDateString();
        $offer = $this->postJson('/api/flights/search', [
            'origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => $date,
        ])->assertOk()->json('data.legs.0.offers');
        // Mock fares are refundable or not by date; this test cancels for a refund, so take a refundable one.
        $offer = collect($offer)->first(fn ($o) => ($o['is_refundable'] ?? false) === true) ?? $offer[0];
        $hold = $this->postJson('/api/flights/guest-bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => $date,
            'guest_name' => 'Asha Rao', 'guest_email' => $email, 'guest_phone' => '9000000001',
            'contact_email' => $email, 'contact_phone' => '9000000001',
            'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao', 'gender' => 'female']],
        ])->assertCreated();
        $id = $hold->json('data.id');
        $token = $hold->json('token');
        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();
        $this->asBearer($token)->postJson('/api/payments/checkout', ['booking_id' => $id, 'method' => 'upi'])->assertOk();
        $this->asBearer($token)->postJson("/api/flights/bookings/{$id}/pay", ['method' => 'upi', 'fmt_checked' => true])
            ->assertOk()->assertJsonPath('data.status', Booking::STATUS_TICKETED);
        $this->asBearer(null);

        return Booking::withoutTenantScope()->findOrFail($id);
    }

    protected function linkToken(): string
    {
        $link = collect($this->sent)->firstWhere('event', 'manage_booking_link');
        $this->assertNotNull($link, 'no Find my booking email was sent');
        $this->assertMatchesRegularExpression('#/manage-booking\?t=([A-Za-z0-9]{48})$#', $link['vars']['manage_url']);

        return substr($link['vars']['manage_url'], -48);
    }

    public function test_guest_gets_a_one_time_link_and_can_view_and_cancel_their_booking(): void
    {
        $booking = $this->paidGuestBooking();
        $this->sent = [];

        // Wrong email: same answer, nothing sent.
        $generic = $this->postJson('/api/manage-booking/request', ['booking' => $booking->booking_code, 'email' => 'someone@example.test'])
            ->assertOk()->json('message');
        $this->assertSame([], $this->sent);
        // Unknown booking ID: same answer.
        $this->postJson('/api/manage-booking/request', ['booking' => 'FMTXX00000000', 'email' => 'asha@example.test'])
            ->assertOk()->assertJsonPath('message', $generic);

        // Right ID (lower case) and email (other case): the link goes to the booking's email.
        $this->postJson('/api/manage-booking/request', ['booking' => strtolower($booking->booking_code), 'email' => 'Asha@Example.test'])
            ->assertOk()->assertJsonPath('message', $generic);
        $this->assertSame('asha@example.test', $this->sent[0]['to']);
        $token = $this->linkToken();

        $open = $this->postJson('/api/manage-booking/open', ['token' => $token])->assertOk()
            ->assertJsonPath('booking.id', $booking->id)
            ->assertJsonPath('booking.can_cancel', true)
            ->assertJsonPath('booking.ticket_path', "flights/bookings/{$booking->id}/ticket.pdf");
        $this->assertStringNotContainsString('asha@', $open->json('booking.contact_email'));
        // The link works once.
        $this->postJson('/api/manage-booking/open', ['token' => $token])->assertStatus(410);

        $session = $open->json('token');
        $this->asBearer($session)->getJson("/api/manage-booking/{$booking->id}")->assertOk()->assertJsonPath('data.status', Booking::STATUS_TICKETED);
        $this->asBearer($session)->getJson("/api/my-bookings/{$booking->id}/cancellation-quote")->assertOk();
        // Still a guest session: nothing else of an account.
        $this->asBearer($session)->postJson('/api/wallet/topup', ['amount' => 100])->assertUnauthorized();

        $cancel = $this->asBearer($session)->postJson("/api/my-bookings/{$booking->id}/cancel", ['reason' => 'Plans changed'])->assertOk();
        $booking->refresh();
        $this->assertNotSame(Booking::STATUS_TICKETED, $booking->status);
        $refund = RefundTransaction::query()->where('booking_id', $booking->id)->first();
        // A guest has no wallet: the refund goes back to how they paid.
        $this->assertNotNull($refund, 'no refund was started: '.$cancel->json('message'));
        $this->assertSame(RefundTransaction::METHOD_GATEWAY, $refund->method);
        $this->assertStringContainsString('card, UPI or bank account', $cancel->json('message'));
    }

    public function test_the_link_only_opens_its_own_booking(): void
    {
        $mine = $this->paidGuestBooking('asha@example.test');
        $other = $this->paidGuestBooking('ravi@example.test');
        $this->sent = [];
        $this->postJson('/api/manage-booking/request', ['booking' => $mine->booking_code, 'email' => 'asha@example.test'])->assertOk();
        $session = $this->postJson('/api/manage-booking/open', ['token' => $this->linkToken()])->assertOk()->json('token');

        $this->asBearer($session)->getJson("/api/manage-booking/{$other->id}")->assertForbidden();
        $this->asBearer($session)->postJson("/api/my-bookings/{$other->id}/cancel")->assertForbidden();
    }

    public function test_a_booking_made_from_an_account_gets_a_sign_in_email_and_no_link(): void
    {
        $user = $this->createUserForTenant($this->master, 'customer', ['email' => 'kiran@example.test']);
        $booking = Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id,
            'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR',
            'travel_date_start' => now()->addDays(10),
            'status' => Booking::STATUS_TICKETED,
            'created_by_user_id' => $user->id,
            'gross_amount' => 1000,
            'total_amount' => 1000,
            'supplier_net_amount' => 900,
            'contact_email' => 'kiran@example.test',
        ]);

        $this->postJson('/api/manage-booking/request', ['booking' => $booking->booking_code ?? $booking->booking_reference, 'email' => 'kiran@example.test'])->assertOk();
        $this->assertSame('manage_booking_sign_in', $this->sent[0]['event']);
        $this->assertStringContainsString('/login?redirect=', $this->sent[0]['vars']['manage_url']);
        $this->assertStringNotContainsString('manage-booking?t=', $this->sent[0]['vars']['manage_url']);
    }

    public function test_one_email_a_minute_per_booking(): void
    {
        $booking = $this->paidGuestBooking();
        $this->sent = [];
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/manage-booking/request', ['booking' => $booking->booking_code, 'email' => 'asha@example.test'])->assertOk();
        }
        $this->assertCount(1, $this->sent);
    }

    public function test_guest_confirmation_emails_point_to_find_my_booking(): void
    {
        $booking = $this->paidGuestBooking();
        $vars = app(NotificationService::class)->bookingVars($booking);
        $this->assertStringContainsString('/manage-booking?booking='.$booking->booking_code, $vars['manage_url']);
    }
}
