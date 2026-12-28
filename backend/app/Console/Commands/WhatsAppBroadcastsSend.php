<?php

namespace App\Console\Commands;

use App\Domains\WhatsApp\Services\Broadcasts;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\NumberHealth;
use App\Domains\WhatsApp\Services\WhatsAppSpend;
use Illuminate\Console\Command;

/**
 * Sends started WhatsApp broadcasts a little at a time, and emails spend-limit
 * and number-quality alerts (scheduled every minute; Meta is asked about
 * quality at most every 10 minutes per number).
 */
class WhatsAppBroadcastsSend extends Command
{
    protected $signature = 'whatsapp:broadcasts';

    protected $description = 'Send the next messages of started WhatsApp broadcasts';

    public function handle(Broadcasts $broadcasts, WhatsAppSpend $spend, NumberHealth $health, Conversations $conversations): int
    {
        $sent = $broadcasts->sendDue((int) config('whatsapp.broadcasts.per_minute', 300));
        if ($sent) {
            $this->line("Sent {$sent} broadcast messages.");
        }
        if ($alerts = $spend->sendAlerts()) {
            $this->line("Sent {$alerts} spend-limit alert emails.");
        }
        foreach ($conversations->metaGateways() as $gateway) {
            if ($health->alertOnChange($gateway)) {
                $this->line("Number #{$gateway->id}: quality or limit changed, managers emailed.");
            }
        }

        return self::SUCCESS;
    }
}
