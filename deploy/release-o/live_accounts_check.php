<?php
/*
 * Are existing users, bookings and wallet money linked up, and can people reset their password?
 * (Dec 22 2026). Read only: changes nothing, sends nothing. Run from the API folder:
 *   php ~/deploy-uploads/dec20/live_accounts_check.php
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$o = fn ($k, $v) => print(str_pad($k, 52).': '.(is_array($v) ? json_encode($v) : $v)."\n");
echo "== USERS\n";
$o('users', DB::table('users')->count());
$o('by role', DB::table('users')->selectRaw('role, count(*) n')->groupBy('role')->pluck('n', 'role')->all());
$o('guest accounts (checkout without sign-up)', DB::table('users')->where('is_guest', true)->count());
$o('accounts with no password set', DB::table('users')->where(fn ($q) => $q->whereNull('password_hash')->orWhere('password_hash', ''))->count());
$o('accounts not active', DB::table('users')->where('status', '!=', 'active')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
$o('signed in at least once', DB::table('users')->whereNotNull('last_login_at')->count());
if (Schema::hasTable('legacy_import_map')) {
    $o('old-site records imported (by kind)', DB::table('legacy_import_map')->selectRaw('entity, count(*) n')->groupBy('entity')->pluck('n', 'entity')->all());
}
echo "\n== BOOKINGS\n";
$o('bookings', DB::table('bookings')->count());
$o('by module', DB::table('bookings')->selectRaw('module, count(*) n')->groupBy('module')->pluck('n', 'module')->all());
$o('with no account linked', DB::table('bookings')->whereNull('created_by_user_id')->count());
$o('linked to an account that no longer exists', DB::table('bookings')->whereNotNull('created_by_user_id')->whereNotExists(fn ($q) => $q->from('users')->whereColumn('users.id', 'bookings.created_by_user_id'))->count());
$o('linked to a customer account (shows in My Trips)', DB::table('bookings')->join('users', 'users.id', '=', 'bookings.created_by_user_id')->where('users.role', 'customer')->where('users.is_guest', false)->count());
$o('linked to agent / staff accounts', DB::table('bookings')->join('users', 'users.id', '=', 'bookings.created_by_user_id')->where('users.role', '!=', 'customer')->count());
$g = DB::table('bookings')->join('users as g', 'g.id', '=', 'bookings.created_by_user_id')->where('g.is_guest', true)
    ->whereExists(fn ($q) => $q->from('users as r')->whereColumn('r.email', 'bookings.contact_email')->where('r.is_guest', false))->count();
$o('guest bookings whose email has a full account', $g);
echo "\n== WALLETS\n";
$o('wallets', DB::table('wallets')->count());
$o('by owner type', DB::table('wallets')->selectRaw('owner_type, count(*) n')->groupBy('owner_type')->pluck('n', 'owner_type')->all());
$o('ledger entries (credits / debits)', DB::table('wallet_ledger_entries')->selectRaw('entry_type, count(*) n')->groupBy('entry_type')->pluck('n', 'entry_type')->all());
$o('ledger entries with no wallet', DB::table('wallet_ledger_entries')->whereNotExists(fn ($q) => $q->from('wallets')->whereColumn('wallets.id', 'wallet_ledger_entries.wallet_id'))->count());
$userOwned = DB::table('wallets')->where('owner_type', 'like', '%User%')->orWhere('owner_type', 'user');
$o('user wallets whose user is missing', (clone $userOwned)->whereNotExists(fn ($q) => $q->from('users')->whereColumn('users.id', 'wallets.owner_id'))->count());
$sums = DB::table('wallet_ledger_entries')->selectRaw("wallet_id, sum(case when entry_type='credit' then amount else -amount end) s")->groupBy('wallet_id')->pluck('s', 'wallet_id');
$bad = 0; $ex = [];
foreach (DB::table('wallets')->get(['id', 'balance']) as $w) {
    $s = (float) ($sums[$w->id] ?? 0);
    if (abs($s - (float) $w->balance) > 0.009) { $bad++; if (count($ex) < 5) $ex[] = "#{$w->id} balance {$w->balance} vs ledger ".round($s, 2); }
}
$o('wallets whose balance = sum of their ledger', DB::table('wallets')->count() - $bad);
$o('wallets that do not add up', $bad.($ex ? ' e.g. '.implode('; ', $ex) : ''));
$o('total balance held in wallets (INR)', round((float) DB::table('wallets')->sum('balance'), 2));
echo "\n== PASSWORD RESET\n";
$o('reset codes table', Schema::hasTable('password_reset_tokens') ? 'present' : 'MISSING');
$o('reset codes asked for in the last 30 days', Schema::hasTable('password_reset_tokens') ? DB::table('password_reset_tokens')->where('created_at', '>=', now()->subDays(30))->count() : '-');
$m = config('mail.default'); $c = config("mail.mailers.$m", []);
$o('mail sender', $m.(isset($c['host']) ? ' via '.$c['host'].':'.($c['port'] ?? '') : ''));
$o('from address set', config('mail.from.address') ? 'yes' : 'NO');
if (($c['transport'] ?? '') === 'smtp' && ! empty($c['host'])) {
    $s = @fsockopen((($c['encryption'] ?? $c['scheme'] ?? '') === 'ssl' || ($c['port'] ?? 0) == 465 ? 'ssl://' : '').$c['host'], (int) ($c['port'] ?? 587), $en, $es, 8);
    $o('mail server reachable (connect only, nothing sent)', $s ? 'yes: '.trim((string) fgets($s, 200)) : "NO ($es)");
    $s && fclose($s);
}
$log = storage_path('logs/laravel.log');
if (is_file($log)) {
    $tail = shell_exec('tail -c 3000000 '.escapeshellarg($log));
    $o('mail errors in the recent log', preg_match_all('/(Swift|Symfony\\\\Component\\\\Mailer|Failed to authenticate|Connection could not be established|mail).{0,40}(exception|error|failed)/i', (string) $tail));
}
