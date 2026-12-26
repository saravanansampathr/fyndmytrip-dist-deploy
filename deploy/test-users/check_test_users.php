<?php
// Read-only: are the demo / test logins present and active? Changes nothing,
// prints no password or hash. Run from the API folder:
//   php deploy-uploads/sec1/check_test_users.php        (path relative to ~)
//   cd ~/<api dir> && php ~/deploy-uploads/sec1/check_test_users.php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$emails = ['admin@fyndmytrip.com', 'staff@fyndmytrip.com', 'customer@fyndmytrip.com', 'admin@acmetravel.fyndmytrip.com',
    'agent@acmetravel.fyndmytrip.com', 'subagent@acmetravel.fyndmytrip.com', 'agent@fyndmytrip.com', 'api@fyndmytrip.com'];
$need2fa = (array) (app(App\Domains\Settings\Services\SettingsService::class)->get('security')['require_2fa_roles'] ?? []);
printf("%-36s %-14s %-10s %-44s %-9s %-4s %-4s %s\n", 'email', 'role', 'status', 'account (type)', 'acct', 'pass', '2fa', 'last sign-in');
foreach ($emails as $e) {
    $users = App\Models\User::query()->where('email', $e)->get();
    if ($users->isEmpty()) {
        printf("%-36s MISSING\n", $e);
        continue;
    }
    foreach ($users as $u) {
        $t = $u->tenant;
        printf("%-36s %-14s %-10s %-44s %-9s %-4s %-4s %s\n", $e, $u->role, $u->status,
            mb_substr(($t?->name ?? '-').' ('.($t?->type ?? '-').')', 0, 44), $t?->status ?? '-',
            $u->password_hash ? 'yes' : 'no', $u->two_factor_confirmed_at ? 'on' : 'off', $u->last_login_at ?? 'never');
    }
}
echo 'Roles that must use two-factor: '.(implode(', ', $need2fa) ?: 'none')."\n";
