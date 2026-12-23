<?php
// Adds the six missing test logins on a FyndMyTrip API (Saravanan, Dec 23,
// "Add them on live"). Safe to run twice: anything already there is left
// alone. Run from the API folder:
//   cd ~/api.fyndmytrip.com && php ~/deploy-uploads/testusers/add_test_users.php          (shows the plan, changes nothing)
//   cd ~/api.fyndmytrip.com && php ~/deploy-uploads/testusers/add_test_users.php --apply  (adds them)
//
// What it does, and what it never does:
// - Each login gets a long random password that is never shown or stored
//   anywhere: nobody can sign in until the owner sets one with
//   "Forgot password". No API key is made; the owner makes it in admin.
// - Wallets start at zero with no credit.
// - Every test organisation is named "... [TEST]" and carries
//   config.test_account = true; every login is named "... [TEST]". The ids
//   are also written to storage/app/test-accounts.json, so the logins and
//   what they book can be found and removed later (see REMOVE.md).
// - The white-label gets no subdomain, so no public brand site appears.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$apply = in_array('--apply', $argv, true);
$today = now()->toDateString();
$tag = ['test_account' => true, 'test_added_at' => $today, 'test_note' => 'Temporary test organisation. Remove before going live with real users.'];

$master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->firstOrFail();
app(TenantContext::class)->set($master)->bypass();
echo ($apply ? 'APPLYING' : 'PLAN ONLY (add --apply to make the changes)').' on '.config('app.url').' (master: '.$master->name.")\n";

// Organisations: [key, name, type, parent key, extra attributes]
$orgs = [
    ['wl', 'Acme Travel (White-Label demo) [TEST]', Tenant::TYPE_WHITE_LABEL, 'master', ['legal_name' => 'Acme Travel (test)']],
    ['agent', 'Acme Agent — Downtown Branch [TEST]', Tenant::TYPE_AGENT, 'wl', []],
    ['sub', 'Downtown Sub-Agent — Kiosk 3 [TEST]', Tenant::TYPE_SUB_AGENT, 'agent', []],
    ['direct', 'Direct Agent (no white-label) [TEST]', Tenant::TYPE_AGENT, 'master', []],
    ['api', 'Connect API Demo Partner [TEST]', Tenant::TYPE_API_PARTNER, 'master', []],
];
// Logins: [email, name, role, organisation key]
$logins = [
    ['customer@fyndmytrip.com', 'Demo Customer [TEST]', User::ROLE_CUSTOMER, 'master'],
    ['admin@acmetravel.fyndmytrip.com', 'Acme Partner Admin [TEST]', User::ROLE_PARTNER_ADMIN, 'wl'],
    ['agent@acmetravel.fyndmytrip.com', 'Downtown Agent [TEST]', User::ROLE_AGENT, 'agent'],
    ['subagent@acmetravel.fyndmytrip.com', 'Kiosk 3 Sub-Agent [TEST]', User::ROLE_SUB_AGENT, 'sub'],
    ['agent@fyndmytrip.com', 'Direct Agent Admin [TEST]', User::ROLE_AGENT, 'direct'],
    ['api@fyndmytrip.com', 'API Partner Staff [TEST]', User::ROLE_API_USER, 'api'],
];

$manifestPath = storage_path('app/test-accounts.json');
$manifest = is_file($manifestPath) ? (json_decode((string) file_get_contents($manifestPath), true) ?: []) : [];
$manifest += ['note' => 'Test logins added '.$today.'. Remove with the steps in REMOVE.md before real use.', 'tenant_ids' => [], 'user_ids' => []];

$run = function () use ($apply, $orgs, $logins, $master, $tag, &$manifest) {
    $byKey = ['master' => $master];
    foreach ($orgs as [$key, $name, $type, $parentKey, $extra]) {
        $parent = $byKey[$parentKey] ?? null;
        $existing = Tenant::query()->where('name', $name)->first()
            ?? Tenant::query()->where('name', str_replace(' [TEST]', '', $name))->where('type', $type)->first();
        if ($existing) {
            echo "  organisation exists, left as is: {$existing->name} (#{$existing->id})\n";
            $byKey[$key] = $existing;
            continue;
        }
        if (! $parent || ! $parent->exists) {
            echo "  would add organisation: {$name} ({$type}) under the new parent\n";
            $byKey[$key] = new Tenant(['name' => $name]);
            continue;
        }
        echo '  '.($apply ? 'adding' : 'would add')." organisation: {$name} ({$type}) under {$parent->name}\n";
        if ($apply) {
            $t = app(TenantService::class)->createTenant(array_merge(['type' => $type, 'name' => $name, 'status' => Tenant::STATUS_ACTIVE, 'config' => $tag], $extra), $parent);
            $manifest['tenant_ids'][] = $t->id;
            $byKey[$key] = $t;
        } else {
            $byKey[$key] = new Tenant(['name' => $name]);
        }
    }

    foreach ($logins as [$email, $name, $role, $orgKey]) {
        $found = User::query()->where('email', $email)->first();
        if ($found) {
            echo "  login exists, left as is: {$email} ({$found->role})\n";
            continue;
        }
        $org = $byKey[$orgKey];
        echo '  '.($apply ? 'adding' : 'would add')." login: {$email} as {$role} in {$org->name}\n";
        if (! $apply) {
            continue;
        }
        app(TenantContext::class)->set($org)->bypass();
        $u = new User(['tenant_id' => $org->id, 'name' => $name, 'email' => $email, 'role' => $role, 'status' => User::STATUS_ACTIVE,
            // A random password nobody knows: the owner sets the real one with "Forgot password".
            'password_hash' => Hash::make(Str::random(64))]);
        $u->save();
        Wallet::query()->firstOrCreate(['tenant_id' => $org->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $u->id]);
        $manifest['user_ids'][] = $u->id;
    }
};

if ($apply) {
    DB::transaction($run);
    $manifest['tenant_ids'] = array_values(array_unique($manifest['tenant_ids']));
    $manifest['user_ids'] = array_values(array_unique($manifest['user_ids']));
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT)."\n");
    echo "Written: storage/app/test-accounts.json (tenant ids: ".implode(',', $manifest['tenant_ids']).'; user ids: '.implode(',', $manifest['user_ids']).")\n";
} else {
    $run();
}
app(TenantContext::class)->clear();

// Can the reset emails arrive? Reads DNS and the cPanel mail folders only.
echo "\nMail check (for Forgot password):\n";
echo '  mail sender: '.config('mail.default').', from '.config('mail.from.address')."\n";
foreach (['fyndmytrip.com', 'acmetravel.fyndmytrip.com'] as $domain) {
    $mx = array_map(fn ($r) => $r['target'], dns_get_record($domain, DNS_MX) ?: []);
    echo "  {$domain}: MX ".($mx ? implode(', ', $mx) : 'none (mail to this domain cannot arrive)')."\n";
}
$home = getenv('HOME') ?: dirname(getcwd());
foreach ($logins as [$email]) {
    [$local, $domain] = explode('@', $email);
    $box = "{$home}/mail/{$domain}/{$local}";
    echo "  {$email}: ".(is_dir($box) ? 'mailbox exists on this cPanel' : 'no mailbox on this cPanel (may still have a forwarder)')."\n";
}
