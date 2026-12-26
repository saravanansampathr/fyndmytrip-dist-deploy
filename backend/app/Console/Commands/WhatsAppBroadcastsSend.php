<?php

namespace App\Console\Commands;

use App\Domains\WhatsApp\Services\Broadcasts;
use Illuminate\Console\Command;

/** Sends started WhatsApp broadcasts a little at a time (scheduled every minute). */
class WhatsAppBroadcastsSend extends Command
{
    protected $signature = 'whatsapp:broadcasts';

    protected $description = 'Send the next messages of started WhatsApp broadcasts';

    public function handle(Broadcasts $broadcasts): int
    {
        $sent = $broadcasts->sendDue((int) config('whatsapp.broadcasts.per_minute', 300));
        if ($sent) {
            $this->line("Sent {$sent} broadcast messages.");
        }

        return self::SUCCESS;
    }
}
