<?php

namespace Tests\Feature;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Marketing\Models\Lead;
use App\Domains\Marketing\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Leads from the website: holiday itinerary, visa checklist, quick sign-up at visa Apply. */
class LeadCaptureTest extends TestCase
{
    use InteractsWithTenants;
    use RefreshDatabase;

    private function sentMail(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->all();
    }

    private function lastCode(): string
    {
        $msgs = $this->sentMail();
        $text = end($msgs)->getOriginalMessage()->getTextBody();
        preg_match('/\b(\d{6})\b/', $text, $m);

        return $m[1];
    }

    public function test_holiday_itinerary_is_emailed_with_the_pdf_and_saved_as_a_lead(): void
    {
        $this->createMasterTenant();
        $p = HolidayPackage::create(['name' => 'Kerala backwaters', 'package_type' => 'tour', 'duration_nights' => 3, 'duration_days' => 4, 'net_price' => 10000, 'status' => HolidayPackage::STATUS_ACTIVE]);

        $this->postJson("/api/packages/{$p->slug}/enquire", ['name' => 'Asha', 'email' => 'Asha@Example.com', 'phone' => '+919876543210', 'itinerary_pdf' => true, 'marketing_consent' => false])->assertSuccessful();

        $lead = Lead::query()->sole();
        $this->assertSame([Lead::SOURCE_HOLIDAY_ITINERARY, 'Kerala backwaters', 'asha@example.com', '+919876543210', false], [$lead->source, $lead->subject, $lead->email, $lead->phone, $lead->marketing_consent]);
        $this->assertSame(0, NewsletterSubscriber::query()->count(), 'no promotions without the tick');
        $mail = collect($this->sentMail())->last()->getOriginalMessage();
        $this->assertCount(1, $mail->getAttachments());
        $this->assertStringEndsWith('-itinerary.pdf', $mail->getAttachments()[0]->getFilename());
    }

    public function test_visa_checklist_is_emailed_and_the_tick_joins_the_offers_list(): void
    {
        $this->createMasterTenant();
        $this->postJson('/api/visa-checklists/pe', ['name' => 'Ravi', 'email' => 'ravi@example.com', 'phone' => '+91 98765 43210', 'marketing_consent' => true])
            ->assertOk()->assertJsonPath('message', 'We have emailed the Peru visa checklist to ravi@example.com.');
        $this->assertSame(['visa_checklist', 'PE', true], [Lead::query()->sole()->source, Lead::query()->sole()->subject_ref, Lead::query()->sole()->marketing_consent]);
        $this->assertSame(1, NewsletterSubscriber::query()->where('email', 'ravi@example.com')->count());
        $text = collect($this->sentMail())->last()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('Original Passport', $text);
        $this->postJson('/api/visa-checklists/zz', ['name' => 'Ravi', 'email' => 'ravi@example.com'])->assertNotFound();
    }

    public function test_quick_signup_creates_the_account_and_signs_in(): void
    {
        $this->createMasterTenant();
        $this->postJson('/api/auth/quick-signup', ['name' => 'Meena K', 'email' => 'meena@example.com', 'phone' => '+919812345678', 'source' => 'visa_apply', 'subject' => 'Peru', 'subject_ref' => 'PE'])->assertOk();
        $this->assertSame(0, User::query()->where('email', 'meena@example.com')->count(), 'no account before the code');

        $this->postJson('/api/auth/quick-signup/verify', ['email' => 'meena@example.com', 'code' => '000000'])->assertStatus(422);
        $res = $this->postJson('/api/auth/quick-signup/verify', ['email' => 'meena@example.com', 'code' => $this->lastCode()])->assertCreated();
        $this->assertNotEmpty($res->json('token'));
        $user = User::query()->where('email', 'meena@example.com')->sole();
        $this->assertSame([User::ROLE_CUSTOMER, '+919812345678', false], [$user->role, $user->phone, (bool) $user->marketing_consent]);
        $this->assertSame($user->id, Lead::query()->sole()->user_id);
    }

    public function test_quick_signup_with_an_existing_email_signs_in_with_a_code(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER, ['email' => 'old@example.com']);
        $this->postJson('/api/auth/quick-signup', ['name' => 'Old', 'email' => 'old@example.com', 'phone' => '+919800000001'])->assertOk();
        $res = $this->postJson('/api/auth/quick-signup/verify', ['email' => 'old@example.com', 'code' => $this->lastCode()])->assertOk();
        $this->assertSame($user->id, $res->json('user.id'));
        $this->assertSame(1, User::query()->where('email', 'old@example.com')->count());
    }
}
