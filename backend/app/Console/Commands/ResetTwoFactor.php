<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Console\Command;

/**
 * Last resort when a super admin loses both their phone and their recovery
 * codes: run on the server (cPanel Terminal), which only the hosting
 * account's owner can reach. For anyone else, a super admin uses Tenants →
 * Manage users → Reset two-factor instead.
 *
 *   php artisan security:reset-two-factor admin@example.com
 */
class ResetTwoFactor extends Command
{
    protected $signature = 'security:reset-two-factor {email : The login to reset} {--force : Do not ask to confirm}';

    protected $description = 'Turn off two-factor for one login so it can be set up again (last resort)';

    public function handle(): int
    {
        $users = User::query()->where('email', $this->argument('email'))->get();
        if ($users->count() !== 1) {
            $this->error($users->isEmpty() ? 'No login with that email.' : 'More than one login has that email; reset it from the portal instead.');

            return self::FAILURE;
        }
        $u = $users->first();
        if (! $this->option('force') && ! $this->confirm("Turn off two-factor for {$u->email} ({$u->role}) and sign them out everywhere?")) {
            return self::FAILURE;
        }

        $u->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
        $u->tokens()->delete();
        SecurityEvents::record('admin_reset_2fa', ['label' => $u->email, 'target_user_id' => $u->id, 'by' => 'server command'], null, $u->tenant_id);
        $this->info("Two-factor is off for {$u->email}. If their role requires it, they set it up again at the next sign-in.");

        return self::SUCCESS;
    }
}
