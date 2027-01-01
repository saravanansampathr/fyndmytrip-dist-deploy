<?php

namespace App\Console\Commands;

use App\Domains\Crm\Services\PaymentRequestService;
use App\Domains\Marketing\Models\Lead;
use Illuminate\Console\Command;

/**
 * Every 5 minutes (routes/console.php):
 *  1. payment links the gateway reported paid (webhook or its return page) whose customer
 *     never came back to the page: checked with the gateway and the booking confirmed;
 *  2. unpaid links past their date: expired, their held booking released quietly;
 *  3. lead follow-ups that are due: one bell notice to the person the lead is with.
 */
class RunPaymentRequests extends Command
{
    protected $signature = 'crm:payment-requests';

    protected $description = 'Confirm paid payment links, expire old ones and remind lead follow-ups';

    public function handle(PaymentRequestService $requests): int
    {
        $paid = $requests->completeArrived();
        $expired = $requests->expireDue();
        $reminded = $this->followUps();
        $this->info("Confirmed {$paid} paid links, expired {$expired}, follow-up reminders {$reminded}.");

        return self::SUCCESS;
    }

    protected function followUps(): int
    {
        if (! class_exists(\App\Domains\Notifications\Services\InAppNotifier::class)) {
            return 0;
        }
        $n = 0;
        Lead::query()->whereNotNull('follow_up_at')->where('follow_up_at', '<=', now())->whereNotNull('assigned_to')
            ->whereNotIn('stage', [Lead::STAGE_WON, Lead::STAGE_LOST])->with('assignee')->orderBy('id')
            ->chunkById(200, function ($leads) use (&$n) {
                foreach ($leads as $lead) {
                    $details = $lead->details ?? [];
                    if (! empty($details['follow_up_reminded_at']) || ! $lead->assignee) {
                        continue;
                    }
                    app(\App\Domains\Notifications\Services\InAppNotifier::class)->notify($lead->assignee, 'lead_follow_up', "Follow up: {$lead->name}",
                        trim(($lead->subject ? $lead->subject.' · ' : '').($lead->phone ?: $lead->email)), '/admin/leads/'.$lead->id, 'lead', $lead->id);
                    $details['follow_up_reminded_at'] = now()->toIso8601String();
                    $lead->forceFill(['details' => $details])->saveQuietly();
                    $n++;
                }
            });

        return $n;
    }
}
