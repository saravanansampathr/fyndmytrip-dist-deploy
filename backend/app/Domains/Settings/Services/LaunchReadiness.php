<?php

namespace App\Domains\Settings\Services;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Visa\Models\VisaProduct;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * "Can fyndmytrip.com take a real booking yet?" One list, in the order
 * things block the first booking: take payments, have something to sell,
 * tell the customer, protect the site, business details.
 *
 * Each item: key, group, level (ok | warn | fail), title, message, where
 * (the admin page that fixes it, or null). `php artisan launch:check`
 * prints it; Admin → Launch readiness shows it.
 */
class LaunchReadiness
{
    /** Services sold through supplier APIs or the site's own inventory. */
    public const SUPPLIER_MODULES = ['flight', 'hotel', 'bus', 'cab', 'insurance', 'cruise', 'activity'];

    protected const INVENTORY = [
        'flight' => \App\Domains\Inventory\Models\FlightInventoryItem::class,
        'hotel' => \App\Domains\Inventory\Models\HotelInventoryItem::class,
        'bus' => \App\Domains\Inventory\Models\BusInventoryItem::class,
        'cab' => \App\Domains\Inventory\Models\CabInventoryItem::class,
        'insurance' => \App\Domains\Inventory\Models\InsuranceInventoryItem::class,
        'cruise' => \App\Domains\Inventory\Models\CruiseInventoryItem::class,
        'activity' => \App\Domains\Inventory\Models\ActivityInventoryItem::class,
    ];

    public function __construct(protected GatewayClient $gateways)
    {
    }

    public function run(): array
    {
        $out = [];
        $add = function (string $group, string $key, string $level, string $title, string $message, ?string $where = null) use (&$out) {
            $out[] = compact('group', 'key', 'level', 'title', 'message', 'where');
        };
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        $prod = app()->environment('production');
        // The demo site also runs APP_ENV=production; it is the one hidden
        // from Google (SEO_ALLOW_INDEXING=false). Demo payments and demo
        // suppliers are expected there and only block on the live site.
        $liveSite = $prod && (bool) config('seo.allow_indexing', true);

        // ---------------------------------------------------------- payments
        $sim = (bool) config('security.allow_simulated_payments');
        try {
            $active = PaymentGatewayConfig::query()->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('tenant_id')->when($master, fn ($q2) => $q2->orWhere('tenant_id', $master->id)))
                ->get();
            $working = $active->filter(fn ($c) => in_array($c->gateway, GatewayClient::SUPPORTED, true) && $this->gateways->hasKeys($c));
            $live = $working->filter(fn ($c) => $this->gateways->isLive($c));
            $cannot = $active->reject(fn ($c) => in_array($c->gateway, GatewayClient::SUPPORTED, true))->pluck('gateway')->unique();

            if ($live->isNotEmpty()) {
                $add('payments', 'gateway', 'ok', 'Payment gateway', 'Taking real payments through '.$live->pluck('gateway')->unique()->map(fn ($g) => ucfirst($g))->implode(' and ').'.', '/gateway-settings');
            } elseif ($working->isNotEmpty()) {
                $add('payments', 'gateway', $liveSite ? 'fail' : 'warn', 'Payment gateway',
                    ucfirst($working->first()->gateway).' has TEST keys. Customers cannot pay with real money until the live keys are saved (Razorpay rzp_live_…, Stripe sk_live_…, PayU, Cashfree or CCAvenue with Mode set to live).', '/gateway-settings');
            } else {
                $add('payments', 'gateway', $sim ? 'warn' : 'fail', 'Payment gateway',
                    'No payment gateway keys are saved, so no customer can pay online.'.($sim ? ' (Demo payments are on, so this site still confirms test bookings.)' : ' Add Razorpay, PayU, Cashfree or CCAvenue (India) and/or Stripe (international cards).'), '/gateway-settings');
            }
            if ($cannot->isNotEmpty()) {
                $add('payments', 'gateway_unsupported', 'warn', 'Gateways that cannot charge yet',
                    $cannot->map(fn ($g) => ucfirst($g))->implode(', ').' is switched on, but checkout cannot charge through it.', '/gateway-settings');
            }
            $noHook = $live->filter(fn ($c) => empty(($c->credentials_encrypted ?? [])['webhook_secret'] ?? null))->pluck('gateway')->unique();
            if ($live->isNotEmpty()) {
                $add('payments', 'webhook', $noHook->isEmpty() ? 'ok' : 'warn', 'Payment webhook secret', $noHook->isEmpty()
                    ? 'Payment notifications can be verified.'
                    : 'Add the webhook secret for '.$noHook->map(fn ($g) => ucfirst($g))->implode(', ').' so a payment is still confirmed when the customer closes the page.', '/gateway-settings');
            }
        } catch (Throwable $e) {
            $add('payments', 'gateway', 'fail', 'Payment gateway', 'Could not read the payment gateways: '.$e->getMessage());
        }
        $add('payments', 'simulated', $sim && $liveSite ? 'fail' : 'ok', 'Demo payments', $sim
            ? ($liveSite ? 'Demo payments are ON at the live site: bookings are confirmed with no money taken. Set PAYMENTS_ALLOW_SIMULATED=false.' : 'Demo payments are on (fine for the demo site only).')
            : 'Demo payments are off.');

        // ------------------------------------------------------------- supply
        $enabled = $master && is_array($master->enabled_modules) && $master->enabled_modules ? $master->enabled_modules : Tenant::ALL_MODULES;
        try {
            $configs = $master ? TenantSupplierConfig::withoutTenantScope()->where('tenant_id', $master->id)
                ->where('is_active', true)->with('supplier')->get() : collect();
            foreach (self::SUPPLIER_MODULES as $module) {
                if (! in_array($module, $enabled, true)) {
                    continue;
                }
                $real = $configs->filter(fn ($c) => $c->supplier && ! str_starts_with($c->supplier->code, 'MOCK')
                    && in_array($module, (array) $c->supplier->supported_modules, true));
                $ready = $real->filter(fn ($c) => SupplierOrchestrator::isIntegrated($c->supplier, $module) && ! empty($c->credentials_encrypted));
                $waiting = $real->reject(fn ($c) => SupplierOrchestrator::isIntegrated($c->supplier, $module));
                $demo = $configs->filter(fn ($c) => $c->supplier && str_starts_with($c->supplier->code, 'MOCK')
                    && in_array($module, (array) $c->supplier->supported_modules, true));
                $own = $this->ownInventory($module, $master);
                $label = ['flight' => 'Flights', 'hotel' => 'Hotels', 'bus' => 'Buses', 'cab' => 'Cabs', 'insurance' => 'Travel insurance', 'cruise' => 'Cruises', 'activity' => 'Activities'][$module];

                if ($ready->isNotEmpty()) {
                    $add('supply', 'supplier_'.$module, 'ok', $label, 'Sold through '.$ready->map(fn ($c) => $c->supplier->name)->implode(', ').'.', '/supplier-connections');
                } elseif ($own > 0) {
                    $add('supply', 'supplier_'.$module, 'ok', $label, $own.' item(s) of your own inventory on sale (no supplier API connected).', '/supplier-connections');
                } elseif ($demo->isNotEmpty() && ! $liveSite) {
                    $add('supply', 'supplier_'.$module, 'warn', $label, 'Only the demo supplier answers searches here (fine for the demo site).', '/supplier-connections');
                } else {
                    $why = $waiting->isNotEmpty()
                        ? $waiting->map(fn ($c) => $c->supplier->name)->implode(', ').' is saved, but its '.$module.' API is not built yet: send us their API documentation and a test login.'
                        : 'No supplier is connected. Add the supplier\'s login in Supplier connections.';
                    $add('supply', 'supplier_'.$module, $module === 'flight' || $module === 'hotel' ? 'fail' : 'warn', $label, 'Searches show no results. '.$why, '/supplier-connections');
                }
            }
        } catch (Throwable $e) {
            $add('supply', 'suppliers', 'fail', 'Suppliers', 'Could not read the supplier connections: '.$e->getMessage());
        }
        try {
            $holidays = HolidayPackage::query()->where('status', HolidayPackage::STATUS_ACTIVE)->count();
            $add('supply', 'holidays', $holidays > 0 ? 'ok' : 'warn', 'Holidays', $holidays > 0 ? $holidays.' holiday packages on sale.' : 'No holiday package is published.', '/packages');
            $visas = VisaProduct::query()->where('status', VisaProduct::STATUS_ACTIVE)->count();
            $add('supply', 'visas', $visas > 0 ? 'ok' : 'warn', 'Visas', $visas > 0 ? $visas.' visa products on sale.' : 'No visa product is published.', '/visa');
        } catch (Throwable) {
        }

        // ------------------------------------------------------ notifications
        $mailer = (string) config('mail.default');
        $mailOk = ! in_array($mailer, ['log', 'array', ''], true);
        $add('messages', 'email', $mailOk ? 'ok' : 'fail', 'Emails (tickets, invoices, sign-in codes)', $mailOk
            ? 'Sent through '.$mailer.' from '.config('mail.from.address').'.'
            : 'MAIL_MAILER='.$mailer.': no email leaves the server, so customers get no ticket or sign-in code.');
        try {
            $sms = NotificationGatewayConfig::query()->where('channel', NotificationGatewayConfig::CHANNEL_SMS)->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('tenant_id')->when($master, fn ($q2) => $q2->orWhere('tenant_id', $master->id)))->exists();
            $add('messages', 'sms', $sms ? 'ok' : 'warn', 'SMS', $sms ? 'An SMS gateway is connected.' : 'No SMS gateway yet. Bookings still work: tickets and sign-in codes go by email.', '/gateway-settings');
            $wa = NotificationGatewayConfig::query()->where('channel', NotificationGatewayConfig::CHANNEL_WHATSAPP)->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('tenant_id')->when($master, fn ($q2) => $q2->orWhere('tenant_id', $master->id)))->exists();
            $add('messages', 'whatsapp', $wa ? 'ok' : 'warn', 'WhatsApp', $wa ? 'A WhatsApp gateway is connected.' : 'No WhatsApp gateway yet (optional).', '/gateway-settings');
        } catch (Throwable) {
        }

        // ------------------------------------------------------- protection
        $add('site', 'debug', config('app.debug') && $prod ? 'fail' : 'ok', 'Error pages', config('app.debug') && $prod
            ? 'APP_DEBUG is on: error pages can show keys. Set APP_DEBUG=false.' : 'Error pages hide technical details.');
        $add('site', 'captcha', config('security.captcha.secret') ? 'ok' : 'warn', 'Bot check', config('security.captcha.secret')
            ? 'Sign-up, sign-in, search and guest checkout are protected from bots.' : 'No bot check (CAPTCHA_PROVIDER / CAPTCHA_SECRET).');
        $beat = Cache::get(SystemStatus::HEARTBEAT_KEY);
        $cronOk = $beat && now()->diffInMinutes(\Carbon\Carbon::parse($beat), true) <= 10;
        $add('site', 'cron', $cronOk ? 'ok' : 'fail', 'Scheduled jobs (cron)', $cronOk
            ? 'Running: held fares are released, reminders and refunds go out on time.'
            : 'The schedule:run cron job has not run in the last 10 minutes: held seats are not released and reminders stop.');
        $backup = Cache::get(SystemStatus::BACKUP_KEY);
        $backupOk = $backup && ($backup['ok'] ?? false) && now()->diffInHours(\Carbon\Carbon::parse($backup['at']), true) <= 30;
        $add('site', 'backup', $backupOk ? 'ok' : 'warn', 'Database backup', $backupOk ? 'Last backup '.\Carbon\Carbon::parse($backup['at'])->diffForHumans().'.' : 'No database backup in the last 30 hours.');

        // ------------------------------------------------------- business
        if ($master) {
            $gstin = (string) \App\Domains\Booking\Services\GstService::gstin($master->business_registration_no);
            $missing = collect(['legal name' => $master->legal_name, 'support email' => $master->support_email, 'support phone' => $master->support_phone, 'GSTIN' => $gstin])
                ->filter(fn ($v) => trim((string) $v) === '')->keys();
            $add('business', 'company', $missing->isEmpty() ? 'ok' : 'warn', 'Company details on tickets and invoices', $missing->isEmpty()
                ? ($master->legal_name.' with support '.$master->support_email.'.')
                : 'Missing: '.$missing->implode(', ').'.', '/platform-settings');
        }

        return $out;
    }

    /** Summary: ready when nothing fails. */
    public function summary(): array
    {
        $items = $this->run();
        $count = fn ($l) => count(array_filter($items, fn ($i) => $i['level'] === $l));

        return ['ready' => $count('fail') === 0, 'fail' => $count('fail'), 'warn' => $count('warn'), 'ok' => $count('ok'), 'items' => $items, 'checked_at' => now()->toIso8601String()];
    }

    protected function ownInventory(string $module, ?Tenant $master): int
    {
        $class = self::INVENTORY[$module] ?? null;
        if (! $class || ! $master) {
            return 0;
        }
        try {
            $q = method_exists($class, 'withoutTenantScope') ? $class::withoutTenantScope() : $class::query();

            return $q->where('tenant_id', $master->id)->where('status', 'active')->count();
        } catch (Throwable) {
            return 0;
        }
    }
}
