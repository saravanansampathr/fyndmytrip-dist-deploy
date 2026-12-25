<?php

namespace App\Console\Commands;

use App\Domains\Auth\Services\TwoFactorService;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Console\Command;

/**
 * Makes two-factor sign-in compulsory for the admin roles (Saravanan,
 * Dec 23: "Require two-factor"), the same setting as Admin settings →
 * Security & health → "Roles that must use two-factor login".
 *
 * So that nobody is locked out, it refuses until at least one active super
 * admin has two-factor on (that super admin can then reset anyone else's).
 * Everyone else in these roles is sent to Login security at their next
 * sign-in and can do nothing else until they set it up (EnforceTwoFactorSetup).
 *
 *   php artisan security:require-two-factor            (super_admin, staff, partner_admin)
 *   php artisan security:require-two-factor --list     (who still has to set it up; changes nothing)
 *   php artisan security:require-two-factor --off      (stop requiring it)
 */
class RequireTwoFactor extends Command
{
    public const ADMIN_ROLES = [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN];

    protected $signature = 'security:require-two-factor {--list : Only list admins without two-factor} {--off : Stop requiring two-factor}';

    protected $description = 'Require two-factor sign-in for super admin, staff and partner admin logins';

    public function handle(SettingsService $settings, TwoFactorService $twoFactor): int
    {
        $admins = User::query()->whereIn('role', self::ADMIN_ROLES)->where('status', User::STATUS_ACTIVE)->orderBy('role')->orderBy('email')->get();
        $without = $admins->reject(fn (User $u) => $twoFactor->isEnabled($u));
        $required = (array) ($settings->get('security')['require_2fa_roles'] ?? []);

        $this->line('Roles that must use two-factor now: '.($required ? implode(', ', $required) : 'none'));
        $this->line("Active admin logins: {$admins->count()}, without two-factor yet: {$without->count()}");
        foreach ($without as $u) {
            $this->line("  - {$u->email} ({$u->role})");
        }
        if ($this->option('list')) {
            return self::SUCCESS;
        }

        if ($this->option('off')) {
            $settings->put('security', ['require_2fa_roles' => array_values(array_diff($required, self::ADMIN_ROLES))]);
            SecurityEvents::record('two_factor_optional', ['roles' => self::ADMIN_ROLES, 'by' => 'server command']);
            $this->info('Two-factor is no longer required for admin roles.');

            return self::SUCCESS;
        }

        $enrolledSuperAdmin = $admins->first(fn (User $u) => $u->role === User::ROLE_SUPER_ADMIN && $twoFactor->isEnabled($u));
        if (! $enrolledSuperAdmin) {
            $this->error('No active super admin has two-factor on yet, so nothing was changed.');
            $this->line('First, a super admin signs in, opens Login security (/account-security), sets up two-factor and keeps the recovery codes. Then run this again.');

            return self::FAILURE;
        }

        $settings->put('security', ['require_2fa_roles' => array_values(array_unique(array_merge($required, self::ADMIN_ROLES)))]);
        SecurityEvents::record('two_factor_required', ['roles' => self::ADMIN_ROLES, 'without_yet' => $without->count(), 'by' => 'server command']);
        $this->info('Two-factor is now required for: '.implode(', ', self::ADMIN_ROLES).". Super admin {$enrolledSuperAdmin->email} already has it.");

        return self::SUCCESS;
    }
}
