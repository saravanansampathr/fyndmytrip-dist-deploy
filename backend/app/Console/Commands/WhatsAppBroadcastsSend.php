<?php

namespace App\Console\Commands;

use App\Domains\WhatsApp\Services\Broadcasts;
use App\Domains\WhatsApp\Services\WhatsAppSpend;
use Illuminate\Console\Command;

/** Sends started WhatsApp broadcasts a little at a time, and emails spend-limit alerts (scheduled every minute). */
class WhatsAppBroadcastsSend extends Command
{
    protected $signature = 'whatsapp:broadcasts';

    protected $description = 'Send the next messages of started WhatsApp broadcasts';

    public function handle(Broadcasts $broadcasts, WhatsAppSpend $spend): int
    {
        $sent = $broadcasts->sendDue((int) config('whatsapp.broadcasts.per_minute', 300));
        if ($sent) {
            $this->line("Sent {$sent} broadcast messages.");
        }
        if ($alerts = $spend->sendAlerts()) {
            $this->line("Sent {$alerts} spend-limit alert emails.");
        }

        return self::SUCCESS;
    }
}
