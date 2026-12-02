<?php

namespace App\Domains\Auth\Services;

use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use App\Support\TenantMailBranding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "Login with OTP": a 6-digit one-time code sent to the account's email
 * and/or mobile that signs it in without the password.
 *
 *  - Only a keyed hash (HMAC with the app key) of the code is stored.
 *  - A new code replaces any earlier one for the account.
 *  - A code works once, for config security.otp_login.minutes, and is
 *    thrown away after max_attempts wrong tries.
 *  - Sending is limited per account (resend_seconds between codes,
 *    per_hour in total) on top of the route's per-address limit and the
 *    bot check; AuthController keeps the response the same whether or not
 *    an account exists.
 */
class LoginOtpService
{
    public function __construct(protected NotificationService $notify) {}

    public static function config(string $key)
    {
        return config("security.otp_login.{$key}");
    }

    /**
     * Sends a new code to $user. $via is what the person typed: 'email'
     * sends to the email; 'phone' sends an SMS, and also the email when the
     * account has one (so the code still arrives while no SMS provider is
     * connected, or the SMS is slow).
     *
     * @return string[] channels the code went out on ([] = nothing sent)
     */
    public function issue(User $user, ?Tenant $site, string $via, ?string $ip = null): array
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutes = max(1, (int) self::config('minutes'));

        $brand = TenantMailBranding::resolve($site ?? $user->tenant);
        $vars = [
            'otp' => $code,
            'minutes' => (string) $minutes,
            'customer_name' => trim((string) $user->name) ?: 'there',
            'brand_name' => $brand['brand_name'] ?? config('app.name'),
            'support_email' => $brand['support_email'] ?? '',
            'support_phone' => $brand['support_phone'] ?? '',
        ];

        $sent = [];
        $tenant = $site ?? $user->tenant;
        if ($via === 'phone' && $user->phone) {
            $log = $this->safeSend('sms', $user->phone, $vars, $tenant);
            if ($log && $log->status !== 'failed') {
                $sent[] = 'sms';
            }
        }
        if ($user->email && ($via === 'email' || $via === 'phone')) {
            $log = $this->safeSend('email', $user->email, $vars, $tenant);
            if ($log && $log->status !== 'failed') {
                $sent[] = 'email';
            }
        }
        if (! $sent) {
            return [];
        }

        DB::transaction(function () use ($user, $code, $minutes, $sent, $ip) {
            // One live code per account: an earlier one stops working.
            DB::table('login_otps')->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'updated_at' => now()]);
            DB::table('login_otps')->insert([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'channels' => implode(',', $sent),
                'code_hash' => self::hash($user->id, $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes($minutes),
                'ip' => $ip,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $sent;
    }

    /**
     * The account (of $candidates, the ones allowed on this site) whose live
     * code is $code, or null. A wrong code counts against every live code
     * of these accounts; a code that reaches max_attempts stops working.
     * With $consume false a right code is only checked, not used up.
     *
     * @param  Collection<int, User>  $candidates
     */
    public function verify(Collection $candidates, string $code, bool $consume = true): ?User
    {
        $code = preg_replace('/\D/', '', $code);
        if ($candidates->isEmpty()) {
            return null;
        }
        $max = max(1, (int) self::config('max_attempts'));
        $rows = DB::table('login_otps')
            ->whereIn('user_id', $candidates->pluck('id'))
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', $max)
            ->orderByDesc('id')->get();

        foreach ($rows as $row) {
            if (strlen($code) === 6 && hash_equals($row->code_hash, self::hash($row->user_id, $code))) {
                if (! $consume) {
                    return $candidates->firstWhere('id', $row->user_id); // only looking (2FA still to ask)
                }
                // Used up at once, so the same code cannot sign in twice
                // (the update only wins if nobody else consumed it first).
                $won = DB::table('login_otps')->where('id', $row->id)->whereNull('consumed_at')
                    ->update(['consumed_at' => now(), 'updated_at' => now()]);

                return $won ? $candidates->firstWhere('id', $row->user_id) : null;
            }
        }

        foreach ($rows as $row) {
            $attempts = $row->attempts + 1;
            DB::table('login_otps')->where('id', $row->id)->update([
                'attempts' => $attempts,
                'consumed_at' => $attempts >= $max ? now() : null,
                'updated_at' => now(),
            ]);
        }

        return null;
    }

    public static function hash(int $userId, string $code): string
    {
        return hash_hmac('sha256', $userId.'|'.$code, (string) config('app.key'));
    }

    protected function safeSend(string $channel, string $to, array $vars, ?Tenant $tenant)
    {
        try {
            return $this->notify->send('login_otp', $channel, $to, $vars, $tenant);
        } catch (\Throwable $e) {
            Log::warning("Login code by {$channel} failed: ".$e->getMessage());

            return null;
        }
    }
}
