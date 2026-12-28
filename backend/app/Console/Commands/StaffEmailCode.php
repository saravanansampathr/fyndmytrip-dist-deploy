<?php

namespace App\Console\Commands;

use App\Domains\Auth\Services\TwoFactorService;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Console\Command;

/**
 * Staff sign in with their password plus a 6-digit code sent to their email (Saravanan,
 * Dec 28 2026: "2FA needed by staff, one is password and other is Email OTP"). The setting is
 * Security > email_code_roles. Anyone with the authenticator app on keeps using the app.
 *
 *   php artisan security:staff-email-code          (super admin and staff)
 *   php artisan security:staff-email-code --list   (who gets which second step; changes nothing)
 *   php artisan security:staff-email-code --off    (password only again, apart from app users)
 */
class StaffEmailCode extends Command
{
    public const ROLES = [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF];

    protected $signature = 'security:staff-email-code {--list : Only show who gets which second step} {--off : Stop asking for the email code}';

    protected $description = 'Ask super admin and staff logins for a code sent to their email after the password';

    public function handle(SettingsService $settings, TwoFactorService $twoFactor): int
    {
        $roles = (array) ($settings->get('security')['email_code_roles'] ?? []);
        $this->line('Roles asked for an email code now: '.($roles ? implode(', ', $roles) : 'none'));
        $staff = User::query()->whereIn('role', self::ROLES)->where('status', User::STATUS_ACTIVE)->orderBy('role')->orderBy('email')->get();
        foreach ($staff as $u) {
            $how = $twoFactor->isEnabled($u) ? 'authenticator app' : ($u->email ? 'email code' : 'NO EMAIL: cannot get a code');
            $this->line("  - {$u->email} ({$u->role}): {$how}");
        }
        if ($this->option('list')) {
            return self::SUCCESS;
        }
        if ($this->option('off')) {
            $settings->put('security', ['email_code_roles' => array_values(array_diff($roles, self::ROLES))]);
            SecurityEvents::record('staff_email_code_off', ['roles' => self::ROLES, 'by' => 'server command']);
            $this->info('Staff no longer get an email code at sign-in.');

            return self::SUCCESS;
        }
        $settings->put('security', ['email_code_roles' => array_values(array_unique(array_merge($roles, self::ROLES)))]);
        SecurityEvents::record('staff_email_code_on', ['roles' => self::ROLES, 'by' => 'server command']);
        $this->info('Super admin and staff now enter a code from their email after the password (authenticator app users keep the app).');

        return self::SUCCESS;
    }
}
