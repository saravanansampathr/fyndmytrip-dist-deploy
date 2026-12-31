<?php

namespace App\Domains\PartnerFinance\Services;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Log;

/**
 * Low balance alert (gap 30 of the TripJack comparison).
 *
 * A partner sets its own level on its wallet (low_balance_alert_below). While the
 * money it can spend (balance plus unused credit) is under that level, the portal
 * shows a banner with a Recharge button, and the hourly wallet:low-balance-alerts
 * job emails the login at most once a day. Back above the level, the next drop
 * alerts again.
 */
class LowBalanceAlertService
{
    public function spendable(Wallet $wallet): BigDecimal
    {
        $credit = $wallet->credit_status === Wallet::CREDIT_STATUS_ACTIVE ? BigDecimal::of((string) $wallet->credit_limit) : BigDecimal::zero();

        return BigDecimal::of((string) $wallet->balance)->plus($credit)->toScale(2);
    }

    public function isLow(Wallet $wallet): bool
    {
        return $wallet->low_balance_alert_below !== null && (float) $wallet->low_balance_alert_below > 0
            && $this->spendable($wallet)->isLessThan((string) $wallet->low_balance_alert_below);
    }

    public function status(Wallet $wallet): array
    {
        return [
            'alert_below' => $wallet->low_balance_alert_below !== null ? (string) $wallet->low_balance_alert_below : null,
            'spendable' => (string) $this->spendable($wallet),
            'balance' => (string) $wallet->balance,
            'credit_limit' => (string) $wallet->credit_limit,
            'currency' => $wallet->currency,
            'low' => $this->isLow($wallet),
        ];
    }

    /** @return int emails sent */
    public function run(): int
    {
        $sent = 0;
        Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_USER)->whereNotNull('low_balance_alert_below')
            ->where('low_balance_alert_below', '>', 0)->orderBy('id')->each(function (Wallet $w) use (&$sent) {
                if (! $this->isLow($w)) {
                    if ($w->low_balance_alerted_at) {
                        $w->forceFill(['low_balance_alerted_at' => null])->save();
                    }

                    return;
                }
                if ($w->low_balance_alerted_at && $w->low_balance_alerted_at->gt(now()->subDay())) {
                    return;
                }
                $owner = User::query()->with('tenant.parent')->find($w->owner_id);
                if (! $owner || ! $owner->email || $owner->role === User::ROLE_CUSTOMER) {
                    return;
                }
                $money = fn ($v) => ($w->currency === 'INR' ? '₹' : $w->currency.' ').number_format((float) (string) $v, 2);
                $text = "Hi {$owner->name},\n\nThe money you can spend in your wallet is now {$money($this->spendable($w))}, below the level of "
                    ."{$money($w->low_balance_alert_below)} you set. Bookings stop when it runs out.\n\n"
                    ."To add money, open Wallet in your portal and choose Recharge, or send a bank deposit from Offline payments.\n\n"
                    ."You can change this level in Wallet → Low balance alert.";
                try {
                    BrandedMail::send($owner->email, 'Your wallet balance is low', $text, $owner->tenant?->parent ?? $owner->tenant);
                    $w->forceFill(['low_balance_alerted_at' => now()])->save();
                    $sent++;
                } catch (\Throwable $e) {
                    Log::warning('Low balance alert not sent', ['wallet_id' => $w->id, 'error' => $e->getMessage()]);
                }
            });

        return $sent;
    }
}
