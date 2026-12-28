<?php
// Moves the super admin login from one email to another, keeping the same
// login (password, role, history). Prints no password or hash.
// Run from the API folder:
//   cd ~/api.fyndmytrip.com && php ~/deploy-uploads/saemail/change_super_admin_email.php plan
//   ... apply   (changes the email and name, signs that login out everywhere)
//   ... check   (shows both addresses)
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;

const OLD_EMAIL = 'admin@fyndmytrip.com';
const NEW_EMAIL = 'saravanan@afynd.com';
const NEW_NAME = 'Saravanan';

$mode = $argv[1] ?? 'plan';

function show(string $email): void
{
    foreach (User::query()->where('email', $email)->get() as $u) {
        printf("  %-26s id=%-5d role=%-12s status=%-8s name=%s 2fa=%s\n", $email, $u->id, $u->role, $u->status, $u->name, $u->two_factor_confirmed_at ? 'on' : 'off');
    }
    if (! User::query()->where('email', $email)->exists()) {
        printf("  %-26s none\n", $email);
    }
}

echo "Now:\n";
show(OLD_EMAIL);
show(NEW_EMAIL);
if ($mode === 'check') {
    exit(0);
}

$old = User::query()->where('email', OLD_EMAIL)->get();
if ($old->count() !== 1 || $old[0]->role !== User::ROLE_SUPER_ADMIN || $old[0]->status !== 'active') {
    fwrite(STDERR, "STOP: expected exactly one active super admin with ".OLD_EMAIL."\n");
    exit(1);
}
if (User::query()->where('email', NEW_EMAIL)->exists()) {
    fwrite(STDERR, "STOP: ".NEW_EMAIL." is already used by a login. Nothing changed.\n");
    exit(1);
}
$user = $old[0];
echo "Plan: login id {$user->id} becomes ".NEW_EMAIL." (name ".NEW_NAME."). Password and role stay the same.\n";
if ($mode !== 'apply') {
    echo "Plan only. Run with apply to make the change.\n";
    exit(0);
}

Illuminate\Support\Facades\DB::transaction(function () use ($user) {
    $user->forceFill(['email' => NEW_EMAIL, 'name' => NEW_NAME])->save();
    $user->tokens()->delete();
    App\Support\Security\SecurityEvents::record('contact_changed', ['email' => OLD_EMAIL, 'new_email' => NEW_EMAIL, 'by' => 'server script'], $user->id, $user->tenant_id);
});
echo "Done. That login is now ".NEW_EMAIL." and was signed out everywhere.\n";
show(NEW_EMAIL);
