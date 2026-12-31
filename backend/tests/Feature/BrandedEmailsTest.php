<?php

namespace Tests\Feature;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Notifications\Services\EmailRenderer;
use App\Domains\Notifications\Services\NotificationService;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Every email the platform sends uses the one branded layout (Saravanan, Dec 31 2026:
 * "visa and holidays email and OTP, passwords or any email templates ... need a proper
 * formation with font and size, proper signature, logo and social icons").
 */
class BrandedEmailsTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.platform.site_url' => 'https://fyndmytrip.com', 'mail.default' => 'array']);
    }

    private function last(): \Symfony\Component\Mime\Email
    {
        return app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    }

    private function master(): \App\Domains\Tenancy\Models\Tenant
    {
        $m = $this->createMasterTenant();
        $m->forceFill([
            'name' => 'FyndMyTrip (Master)', 'support_email' => 'care@fyndmytrip.com', 'support_phone' => '+91 98405 94820',
            'legal_name' => 'AFYND PRIVATE LIMITED', 'business_address' => "17/3A2 Gandhi Road\nChennai 600087",
            'config' => ['social_links' => ['facebook' => 'https://www.facebook.com/fmt-test', 'instagram' => 'http://insecure.example/x', 'whatsapp_number' => '919840594820']],
        ])->save();

        return $m->fresh();
    }

    public function test_visa_checklist_is_a_branded_email_with_lists_button_and_signature(): void
    {
        $this->master();
        $this->postJson('/api/visa-checklists/ru', ['name' => 'saravanan s', 'email' => 'ravi@example.com'])->assertOk();
        $mail = $this->last();
        $html = (string) $mail->getHtmlBody();
        $text = (string) $mail->getTextBody();

        $this->assertSame('Russia visa: your document checklist', $mail->getSubject());
        $this->assertStringContainsString('https://fyndmytrip.com/logo-light.png', $html);
        $this->assertStringContainsString('Your Russia visa checklist', $html);
        $this->assertStringContainsString('Hi Saravanan,', $html, 'first name, capitalised');
        $this->assertStringContainsString('<h2', $html, 'document groups are headings');
        $this->assertStringContainsString('<strong>Photograph</strong>', $html, 'list items keep their label in bold');
        $this->assertStringContainsString('See visa options', $html);
        $this->assertStringContainsString('FyndMyTrip Visa desk', $html);
        $this->assertStringContainsString('mailto:care@fyndmytrip.com', $html);
        // Signature (Saravanan, Dec 31): no phone number, a button to the website's contact page with the chat open, in a new tab.
        $this->assertStringNotContainsString('98405', strip_tags($html), 'no phone number shown (the WhatsApp icon links to wa.me)');
        $this->assertStringNotContainsString('tel:', $html);
        $this->assertStringContainsString('href="https://fyndmytrip.com/contact-us?chat=1" target="_blank"', $html);
        $this->assertStringContainsString('Chat with us or get help', $html);
        // The same wordmark with TM in the header (white copy) and the footer (colour copy).
        $this->assertStringContainsString('src="https://fyndmytrip.com/logo.png"', $html);
        $this->assertStringNotContainsString('— FyndMyTrip', $html);
        // Social icons: only https links the tenant saved, plus WhatsApp.
        $this->assertStringContainsString('https://fyndmytrip.com/email/social/facebook.png', $html);
        $this->assertStringContainsString('https://wa.me/919840594820', $html);
        $this->assertStringNotContainsString('insecure.example', $html);
        $this->assertStringContainsString('17/3A2 Gandhi Road, Chennai 600087', $html);
        $this->assertStringContainsString('a product of AFYND PRIVATE LIMITED', $html);
        // The plain-text part stays readable, with the same signature.
        $this->assertStringContainsString("Warm regards,\nFyndMyTrip Visa desk", $text);
        $this->assertStringNotContainsString('98405', $text);
        $this->assertStringContainsString('- Passport copy', $text);
    }

    public function test_a_signed_in_traveller_is_greeted_by_their_account_name(): void
    {
        $master = $this->master();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'saravanan@example.com', 'name' => 'Saravanan Sampath']);
        $this->actingAs($user, 'sanctum')->postJson('/api/visa-checklists/ru', ['name' => 'Saravanna', 'email' => 'saravanan@example.com'])->assertOk();
        $this->assertStringContainsString('Hi Saravanan,', (string) $this->last()->getHtmlBody());
    }

    public function test_password_reset_and_signup_codes_sit_in_a_code_box(): void
    {
        $master = $this->master();
        $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'asha@example.com', 'name' => 'Asha Raman']);
        $this->postJson('/api/auth/forgot-password', ['email' => 'asha@example.com'])->assertOk();
        $mail = $this->last();
        preg_match('/reset code is: ([A-Z0-9]{8})/', (string) $mail->getTextBody(), $m);
        $html = (string) $mail->getHtmlBody();
        $this->assertNotEmpty($m[1] ?? null);
        $this->assertStringContainsString('Reset your password', $html);
        $this->assertStringContainsString('Your code', $html);
        $this->assertSame(1, substr_count($html, $m[1].'</div>'), 'the code is shown once, in its box');
        $this->assertStringContainsString('Hi Asha,', $html);

        $this->postJson('/api/auth/quick-signup', ['name' => 'Meena K', 'email' => 'meena@example.com', 'phone' => '+919812345678'])->assertOk();
        $mail = $this->last();
        preg_match('/code is (\d{6})/', (string) $mail->getTextBody(), $c);
        $this->assertStringContainsString($c[1].'</div>', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('Confirm your email', (string) $mail->getHtmlBody());
    }

    public function test_every_admin_message_renders_in_the_layout(): void
    {
        $master = $this->master();
        $brand = EmailRenderer::brand($master, TenantMailBranding::resolve($master));
        $vars = ['customer_name' => 'Asha', 'booking_code' => 'FMT1', 'otp' => '482913', 'minutes' => '10', 'brand_name' => 'FyndMyTrip', 'manage_url' => 'https://fyndmytrip.com/my-trips', 'unsubscribe_url' => 'https://fyndmytrip.com/u'];
        foreach (config('notification_templates.events') as $event => $def) {
            if (empty($def['email'])) {
                continue;
            }
            $html = app(EmailRenderer::class)->render($event, 'Subject', NotificationService::render($def['email']['body'], $vars), $vars, $brand);
            $this->assertStringContainsString('Warm regards', $html, $event);
            $this->assertStringContainsString('logo-light.png', $html, $event);
        }
        $otp = app(EmailRenderer::class)->render('login_otp', 'Code', NotificationService::render(config('notification_templates.events.login_otp.email.body'), $vars), $vars, $brand);
        $this->assertStringContainsString('482913</div>', $otp);
        $this->assertStringNotContainsString('expires in 10 minutes.</div>', $otp, 'the text already says it: no second line in the box');
        $this->assertSame(1, substr_count($otp, '482913</div>'));
    }

    public function test_a_partner_brand_never_shows_the_platform_address_or_social_links(): void
    {
        $master = $this->master();
        $wl = $this->createChildTenant($master, 'white_label', ['name' => 'Sunrise Holidays', 'support_email' => 'help@sunrise.example']);
        $html = BrandedMail::html('Hello', "Hi Asha,\n\nYour request is in.", $wl, ['event' => 'holiday_customise']);
        $this->assertStringContainsString('Sunrise Holidays Holiday desk', $html);
        $this->assertStringNotContainsString('Gandhi Road', $html);
        $this->assertStringNotContainsString('facebook', $html);
        $this->assertStringNotContainsString('logo-light.png', $html);
    }

    public function test_plain_text_part_drops_the_old_sign_off_and_adds_the_signature(): void
    {
        $text = BrandedMail::plainText("Hello,\n\nDone.\n\n— FyndMyTrip", ['brand_name' => 'FyndMyTrip', 'support_email' => 'care@fyndmytrip.com', 'support_phone' => '+91 98405 94820'], ['event' => 'wallet']);
        $this->assertSame("Hello,\n\nDone.\n\nWarm regards,\nFyndMyTrip Accounts team\nfyndmytrip.com | care@fyndmytrip.com\nChat with us or get help: https://fyndmytrip.com/contact-us?chat=1\n", $text);
    }
}
