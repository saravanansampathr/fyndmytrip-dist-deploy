<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\PartnerFinance\Services\CreditBillService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Monthly (1st, 08:00): emails every partner that owes credit its open bills
 * with ageing and a CSV. Only while Partner finance settings → "Email credit
 * statements" is on (off by default).
 */
class SendCreditStatements extends Command
{
    protected $signature = 'credit:statements {--force : Send even when the setting is off}';

    protected $description = 'Email credit statements with ageing to partners that owe credit';

    public function handle(CreditBillService $bills, SettingsService $settings): int
    {
        if (! $this->option('force') && ! $settings->value('finance', 'credit_statement_emails', false)) {
            $this->info('Credit statement emails are switched off.');

            return self::SUCCESS;
        }
        $sent = 0;
        Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_USER)->where('balance', '<', 0)->orderBy('id')
            ->each(function (Wallet $w) use ($bills, &$sent) {
                $owner = User::query()->with('tenant.parent')->find($w->owner_id);
                if (! $owner || ! $owner->email || $owner->role === User::ROLE_CUSTOMER) {
                    return;
                }
                $out = $bills->forWallet($w);
                $s = $out['summary'];
                $lines = ["Hi {$owner->name},", '', 'Here is your credit statement on '.now()->format('d M Y').'.', '',
                    "Credit limit: {$s['credit_limit']}", "Credit used: {$s['credit_used']}", "Overdue: {$s['overdue']}", '',
                    'Ageing (days since the bill):'];
                foreach ($out['ageing'] as $bucket => $amount) {
                    $lines[] = "  {$bucket} days: {$amount}";
                }
                if ((float) $s['interest_open']['amount'] > 0) {
                    $lines[] = '';
                    $lines[] = "Interest on overdue credit so far: {$s['interest_open']['amount']} ({$s['interest_open']['rate_percent']}% a year).";
                }
                $lines[] = '';
                $lines[] = 'Every open bill is in the attached file and on Credit bills in your portal.';
                $csv = fopen('php://temp', 'r+');
                \App\Support\Security\CsvSafe::put($csv, ['Bill', 'Date', 'Booking', 'Description', 'Amount', 'Outstanding', 'Due date', 'Days', 'Overdue']);
                foreach ($out['bills'] as $b) {
                    \App\Support\Security\CsvSafe::put($csv, [$b['bill_number'], $b['date'], $b['booking'], $b['description'], $b['amount'], $b['outstanding'], $b['due_date'], $b['days'], $b['overdue'] ? 'yes' : 'no']);
                }
                rewind($csv);
                try {
                    BrandedMail::send($owner->email, 'Your credit statement', implode("\n", $lines), $owner->tenant?->parent ?? $owner->tenant,
                        ['attachments' => [['data' => stream_get_contents($csv), 'name' => 'credit-bills.csv', 'mime' => 'text/csv']]]);
                    $sent++;
                } catch (\Throwable $e) {
                    Log::warning('Credit statement not sent', ['wallet_id' => $w->id, 'error' => $e->getMessage()]);
                }
            });
        $this->info("Credit statements sent: {$sent}.");

        return self::SUCCESS;
    }
}
