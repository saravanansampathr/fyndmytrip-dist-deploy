<?php

namespace App\Console\Commands;

use App\Domains\WhatsApp\Services\WhatsAppAddon;
use Illuminate\Console\Command;

/**
 * The paid WhatsApp add-on's monthly fee: taken from the wallet of each tenant
 * billed that way (while the platform switch allows it), otherwise listed for
 * invoicing. Safe to run any number of times in a month.
 *
 *   php artisan whatsapp:addon-charges
 */
class WhatsAppAddonCharges extends Command
{
    protected $signature = 'whatsapp:addon-charges';

    protected $description = 'Charge or list this month\'s WhatsApp add-on fees';

    public function handle(WhatsAppAddon $addon): int
    {
        $r = $addon->chargeMonth();
        $this->info("WhatsApp add-on {$this->now()}: {$r['charged']} charged, {$r['due']} due (wallet low), {$r['to_invoice']} to invoice, {$r['skipped']} waiting for wallet charging to be switched on.");

        return self::SUCCESS;
    }

    protected function now(): string
    {
        return now()->format('Y-m');
    }
}
