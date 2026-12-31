<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Notifications\Services\EmailRenderer;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Support\TenantMailBranding;
use Illuminate\Console\Command;

/**
 * Writes every email the platform sends, in the branded layout, as HTML files
 * with sample data (nothing is sent to anyone), plus an index.html linking
 * them. Used to check the design in a browser and by the "Email previews"
 * workflow, which screenshots each one on desktop, phone and in dark mode.
 *
 *   php artisan email:previews storage/app/email-previews
 *   php artisan email:previews /tmp/previews --tenant=12   (a real tenant's logo, colours, contacts and social links)
 *
 * Without --tenant, the samples use FyndMyTrip's details and placeholder
 * social links (the real ones come from Admin settings → Platform settings).
 */
class EmailPreviews extends Command
{
    protected $signature = 'email:previews {dir : Folder to write the HTML files to} {--tenant= : Tenant id to brand the samples with}';

    protected $description = 'Write every platform email as an HTML preview with sample data (sends nothing)';

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        @mkdir($dir, 0775, true);

        $tenants = $this->option('tenant')
            ? ['tenant' => Tenant::query()->findOrFail((int) $this->option('tenant'))]
            : ['fyndmytrip' => $this->sampleMaster(), 'partner' => $this->samplePartner()];

        $index = [];
        foreach ($tenants as $key => $tenant) {
            $brand = EmailRenderer::brand($tenant, TenantMailBranding::resolve($tenant));
            $brand = $this->option('tenant') ? $brand : $this->withSampleCompany($brand, $key);
            foreach ($this->samples($tenant, $brand) as $name => [$subject, $html]) {
                if ($key === 'partner' && ! in_array($name, ['booking_confirmed', 'visa_checklist', 'login_otp', 'holiday_details'], true)) {
                    continue; // the partner set only shows how a white-label brand looks
                }
                $file = "{$key}-{$name}.html";
                file_put_contents("{$dir}/{$file}", $html);
                $index[] = [$file, $subject, $key];
            }
        }

        $rows = implode('', array_map(fn ($r) => '<li><a href="'.e($r[0]).'">'.e($r[1]).'</a> <small>('.e($r[2]).')</small></li>', $index));
        file_put_contents("{$dir}/index.html", '<!doctype html><meta charset="utf-8"><title>Email previews</title><h1>Email previews</h1><ol>'.$rows.'</ol>');
        $this->info(count($index).' previews written to '.$dir);

        return self::SUCCESS;
    }

    /** @return array<string, array{0:string, 1:string}> */
    protected function samples(Tenant $tenant, array $brand): array
    {
        $renderer = app(EmailRenderer::class);
        $site = BrandedMail::siteUrl($tenant);
        $vars = $this->sampleVars($brand, $site);
        $out = [];

        // 1. The messages admins edit (Admin settings → Messages), with their built-in text.
        foreach ((array) config('notification_templates.events') as $event => $def) {
            if (empty($def['email'])) {
                continue;
            }
            $subject = NotificationService::render($def['email']['subject'] ?? $def['label'], $vars);
            $text = NotificationService::render($def['email']['body'], $vars);
            $out[$event] = [$subject, $renderer->render($event, $subject, $text, $vars, $brand)];
        }

        // 2. The built-in emails (BrandedMail), with text shaped like the code that sends them.
        $b = $brand['brand_name'];
        $help = trim(($brand['support_phone'] ?? '').' or '.($brand['support_email'] ?? ''), ' or');
        foreach ($this->builtIns($b, $help, $site) as $name => [$subject, $text, $opts]) {
            $out[$name] = [$subject, $renderer->render($opts['event'] ?? $name, $subject, $text, $opts['vars'] ?? [], $brand, $opts)];
        }

        return $out;
    }

    /** @return array<string, array{0:string, 1:string, 2:array}> */
    protected function builtIns(string $b, string $help, string $site): array
    {
        return [
            'visa_checklist' => ['Russia visa: your document checklist',
                "Hi Saravanan,\n\nHere is the document checklist for a Russia visa for Indian passport holders. Keep these ready before you apply.\n\nVisa type: 30 days tourist (e-Visa)\nProcessing time: 5 working days\nStay allowed: 30 days\nValidity: 90 days\nEntry: Single entry\n\nMust-have documents:\n- Passport copy\n- Photograph: The photo must be rectangular (with the 35x45 aspect ratio)\n- Personal Details: Personal Details, including Job Details, Educational Details, Parents' Details, and Spouse Details (if married).\n\nVisa rules, fees and documents are set by each country and can change. Our visa desk confirms the latest list before you apply.\n\nQuestions? Reach our visa desk on {$help}.",
                ['event' => 'visa_checklist', 'heading' => 'Your Russia visa checklist', 'cta' => ['label' => 'See visa options', 'url' => $site.'/visa?q=Russia']]],
            'holiday_details' => ['Your requested details: Magical Kerala 5N/6D',
                "Hi Asha,\n\nThank you for your interest in Magical Kerala 5N/6D. The full itinerary is attached as a PDF.\n\nDuration: 5 nights / 6 days\nDestinations: Cochin, Munnar, Thekkady, Alleppey\nStarting from: INR 24,999 per person\n\nDay-by-day itinerary:\n- Day 1: Arrive in Cochin, Fort Kochi walk and Kathakali show\n- Day 2: Drive to Munnar, tea gardens and Mattupetty dam\n- Day 3: Eravikulam National Park and spice plantation\n- Day 4: Thekkady, Periyar lake boat ride\n- Day 5: Alleppey houseboat with all meals\n- Day 6: Drop at Cochin airport\n\nInclusions:\n+ 5 nights in 3-star hotels and houseboat\n+ Daily breakfast, all meals on the houseboat\n+ Private car with driver for the whole trip\n\nExclusions:\n- Flights and train tickets\n- Entry tickets and camera fees\n\nPricing by occupancy:\nTwin sharing: INR 24,999 per person\nSingle: INR 38,500 per person\n\nReady to book, or have questions? Call us on {$help}.",
                ['event' => 'holiday_details', 'heading' => 'Magical Kerala 5N/6D', 'cta' => ['label' => 'View the package', 'url' => $site.'/packages']]],
            'holiday_customise' => ['Your customised quote request: Magical Kerala 5N/6D',
                "Hi Asha,\n\nWe have your request to customise Magical Kerala 5N/6D (reference HE-24117).\n\n- Nights: 5 to 6\n- Hotel: 3-star to 4-star\n- Note: We are travelling with our parents, please add a wheelchair-friendly car.\n\nOur holiday desk will send your revised quote shortly. You can confirm the booking once you are happy with it.",
                ['event' => 'holiday_customise']],
            'signup_code' => ["482913 is your {$b} code",
                "Hi Asha,\n\nUse this code to create your account and carry on with your application.\n\nIf you did not ask for this, you can ignore this email.",
                ['event' => 'signup_code', 'code' => '482913', 'code_note' => 'It works once and expires in 15 minutes.']],
            'password_reset' => ['Your password reset code',
                "Hi Asha,\n\nWe got a request to reset the password of your {$b} account. Enter this code on the reset screen and choose a new password.\n\nIf you didn't ask for this, you can ignore this email. Your password stays the same.",
                ['event' => 'password_reset', 'code' => 'K7Q2M9XD', 'code_note' => 'The code expires in 60 minutes.']],
            'login_changed' => ['Your login was changed',
                "Hello Ravi,\n\nYour password was reset by an administrator of your account (Priya Nair) on 31 Dec 2026, 1:20 PM.\n\nIf you did not ask for this, contact your account administrator or {$b} support straight away.",
                ['event' => 'login_changed']],
            'wallet' => ['Wallet credited: INR 10,000.00',
                "Hello Ravi,\n\nYour wallet was credited for a wallet top-up.\n\nAmount: INR 10,000.00\nReference: TOPUP-88213\nBalance now: INR 42,500.00\nDate: 31 Dec 2026, 1:20 PM",
                ['event' => 'wallet', 'cta' => ['label' => 'Open my wallet', 'url' => $site.'/wallet']]],
            'wallet_credit' => ['Your credit terms have been updated',
                "Hello Ravi,\n\nYour credit terms have been updated.\n\nCredit limit: INR 2,00,000.00 (was INR 1,00,000.00)\nPayment terms: 15 days\nNext due date: 15 Jan 2027\n\nRemarks: Raised for the holiday season.",
                ['event' => 'wallet_credit']],
            'offline_payment' => ['Your offline payment request was not approved',
                "Hello Ravi,\n\nYour offline payment claim of INR 25,000 (NEFT, ref UTR8812345) could not be verified and was not credited to your wallet.\n\nReason: The amount is not in our bank statement yet.\n\nIf you believe this is a mistake, please contact support with your transaction proof.",
                ['event' => 'offline_payment']],
            'group_booking' => ['Group booking request received: GRP-1042',
                "Hello Ravi,\n\nWe have your group booking request.\n\nReference: GRP-1042\nTrip: Chennai to Dubai, 14 Feb 2027\nTravellers: 24 adults\n\nOur groups desk will send fares within one working day.",
                ['event' => 'group_booking']],
            'agent_application' => ['Your partner application is approved',
                "Hello Ravi,\n\nGood news: your partner application for Sunrise Travels is approved. You can now sign in and start booking.\n\nSign in: {$site}/login",
                ['event' => 'agent_application']],
            'kyc_reminder' => ['Your GST certificate expires on 2027-01-15',
                "Hello,\n\nThe GST certificate on file for Sunrise Travels expires on 2027-01-15. Please send us the renewed document so your account stays active.",
                ['event' => 'kyc_reminder']],
            'report' => ["{$b}: Weekly report, 2026-12-24 to 2026-12-30",
                "Attached is your Weekly Overview report for 2026-12-24 to 2026-12-30.\n\nBookings: 142\nTotal collected: INR 18,42,500.00\nNet profit: INR 1,21,300.00\n\nThis is an automated report. Replies to this email are not monitored.",
                ['event' => 'report']],
            'briefing' => ['Your morning briefing: 31 Dec 2026',
                "Good morning! Here is today's briefing.\n\n- 18 bookings yesterday, INR 2,45,000 collected\n- 2 paid bookings waiting for tickets\n- 3 refunds waiting for approval\n\nMore in the portal: Admin → AI & automation.",
                ['event' => 'briefing']],
        ];
    }

    protected function sampleVars(array $brand, string $site): array
    {
        return [
            'customer_name' => 'Asha Raman', 'booking_code' => 'FMTFL261231001', 'service' => 'Flight', 'trip' => 'Chennai (MAA) → Delhi (DEL)',
            'travel_date' => '14 Jan 2027', 'amount' => 'INR 6,842.00', 'refund_amount' => 'INR 5,900.00', 'refund_to' => 'your card ending 4421',
            'ticket_numbers' => '6E-2281 / PNR K7Q2MX', 'status' => 'confirmed', 'reason' => 'The airline did not confirm the seat in time.',
            'brand_name' => $brand['brand_name'], 'support_email' => $brand['support_email'] ?? '', 'support_phone' => $brand['support_phone'] ?? '',
            'manage_url' => $site.'/my-trips', 'pay_url' => $site.'/my-trips', 'otp' => '482913', 'minutes' => '10',
            'offer_title' => 'New Year sale: up to 20% off domestic flights', 'offer_text' => 'Book by 5 January and save on every domestic route.', 'coupon_code' => 'NEWYEAR20',
            'unsubscribe_url' => $site.'/unsubscribe?t=sample', 'item' => 'your trip to Goa', 'new_price' => 'INR 4,250', 'old_price' => 'INR 5,100',
            'quote_code' => 'Q-2207', 'quote_url' => $site.'/quote/sample', 'decision' => 'accepted', 'company_name' => 'Sunrise Travels',
            'supplier_ref' => 'TJ-889123', 'step' => 'Refund approved', 'review_url' => $site.'/review/sample', 'search_url' => $site.'/flights',
            'link' => $site, 'cta_url' => $site, 'url' => $site,
        ];
    }

    protected function sampleMaster(): Tenant
    {
        $t = new Tenant(['name' => 'FyndMyTrip (Master)', 'support_email' => 'care@fyndmytrip.com', 'support_phone' => '+91 98405 94820']);
        $t->type = Tenant::TYPE_MASTER;
        $t->config = ['social_links' => ['facebook' => 'https://www.facebook.com/', 'instagram' => 'https://www.instagram.com/', 'twitter' => 'https://x.com/', 'linkedin' => 'https://www.linkedin.com/', 'youtube' => 'https://www.youtube.com/', 'whatsapp_number' => '919840594820']];

        return $t;
    }

    protected function samplePartner(): Tenant
    {
        $t = new Tenant(['name' => 'Sunrise Holidays', 'support_email' => 'help@sunriseholidays.example', 'support_phone' => '+91 90000 12345', 'logo_url' => 'https://fyndmytrip.com/logo.png']);
        $t->type = 'white_label';
        $t->config = ['theme' => ['primary_color' => '#0f4c5c', 'accent_color' => '#e36414'], 'social_links' => ['instagram' => 'https://www.instagram.com/']];

        return $t;
    }

    /** Company line and address for the samples (a real tenant's come from Admin settings → Pages → Company details). */
    protected function withSampleCompany(array $brand, string $key): array
    {
        if ($key === 'partner') {
            return ['brand_line' => 'Sunrise Holidays is operated by Sunrise Holidays Private Limited. Bookings run on the FyndMyTrip platform.', 'address' => 'Chennai, Tamil Nadu', 'site_url' => 'https://sunriseholidays.example', 'site_label' => 'sunriseholidays.example'] + $brand;
        }

        return ['brand_line' => 'FyndMyTrip is a brand of Afynd Private Limited and a product of FyndTech, a division of Afynd Private Limited.', 'address' => '17/3A2 Gandhi Road, Alwar Thiru Nagar, Chennai 600087'] + $brand;
    }
}
