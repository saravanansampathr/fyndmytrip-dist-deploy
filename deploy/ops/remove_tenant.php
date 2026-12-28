<?php
/*
 * Remove one tenant (and the tenants under it) with every row that belongs to it, after a backup.
 * Written Dec 23 2026 to remove the demo "Acme Travel (White-Label demo)" tenant on demo.
 *
 * Run from the API folder:
 *   php artisan tinker --execute="\$argv=['', 2, 'plan']; require '$HOME/deploy-uploads/dec20/remove_tenant.php';"
 *   modes: plan   counts only, changes nothing
 *          backup writes every row it would remove to ~/deploy-backups/remove-tenant-<id>/rows.json.gz
 *          apply  backup (if missing), then deletes those rows in one transaction
 *
 * What counts as "belonging": the tenant and its sub-tenants (parent_tenant_id), any row with a
 * tenant_id among them, the users of those tenants, and then any row that points at a row already
 * in the set through a foreign key or a user column (user_id, created_by, ...). Rows that also
 * point at another tenant are listed as "shared" and stop the apply.
 */
$tid = (int) ($argv[1] ?? 0);
$mode = $argv[2] ?? 'plan';
if ($tid <= 1 || !in_array($mode, ['plan', 'backup', 'apply'], true)) { echo "usage: <tenant id> plan|backup|apply\n"; return; }
$db = DB::connection();
$schema = $db->getDatabaseName();

$tenants = [$tid];
for ($i = 0; $i < 10; $i++) {
    $more = $db->table('tenants')->whereIn('parent_tenant_id', $tenants)->whereNotIn('id', $tenants)->pluck('id')->all();
    if (!$more) break;
    $tenants = array_merge($tenants, $more);
}
$tables = array_map(fn ($r) => $r->t, $db->select('SELECT TABLE_NAME t FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE="BASE TABLE"', [$schema]));
$cols = [];
foreach ($db->select('SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=?', [$schema]) as $r) $cols[$r->t][] = $r->c;
$fks = $db->select('SELECT TABLE_NAME t, COLUMN_NAME c, REFERENCED_TABLE_NAME rt, REFERENCED_COLUMN_NAME rc FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? AND REFERENCED_TABLE_NAME IS NOT NULL', [$schema]);
// Columns that hold a user id without a foreign key.
$userCols = ['user_id', 'created_by', 'updated_by', 'owner_id', 'requested_by', 'approved_by', 'checked_by', 'causer_id'];

$set = ['tenants' => array_fill_keys($tenants, true)];
$add = function ($t, $ids) use (&$set) { $n = 0; foreach ($ids as $id) { if (!isset($set[$t][$id])) { $set[$t][$id] = true; $n++; } } return $n; };
foreach ($tables as $t) {
    if ($t !== 'tenants' && in_array('tenant_id', $cols[$t] ?? [], true) && in_array('id', $cols[$t] ?? [], true)) {
        $add($t, $db->table($t)->whereIn('tenant_id', $tenants)->pluck('id')->all());
    }
}
for ($round = 0; $round < 12; $round++) {
    $grew = 0;
    foreach ($fks as $fk) {
        if (empty($set[$fk->rt]) || $fk->rc !== 'id' || !in_array('id', $cols[$fk->t] ?? [], true)) continue;
        foreach (array_chunk(array_keys($set[$fk->rt]), 500) as $chunk) $grew += $add($fk->t, $db->table($fk->t)->whereIn($fk->c, $chunk)->pluck('id')->all());
    }
    if (!empty($set['users'])) {
        foreach ($tables as $t) {
            if (!in_array('id', $cols[$t] ?? [], true)) continue;
            foreach ($userCols as $c) {
                if (!in_array($c, $cols[$t], true)) continue;
                if ($c === 'owner_id' && in_array('owner_type', $cols[$t], true)) {
                    $grew += $add($t, $db->table($t)->where('owner_type', 'user')->whereIn('owner_id', array_keys($set['users']))->pluck('id')->all());
                    continue;
                }
                $grew += $add($t, $db->table($t)->whereIn($c, array_keys($set['users']))->pluck('id')->all());
            }
        }
    }
    if (!$grew) break;
}

// Link tables without an id column: rows are matched by their foreign key.
$links = [];
foreach ($fks as $fk) {
    if (empty($set[$fk->rt]) || $fk->rc !== 'id' || in_array('id', $cols[$fk->t] ?? [], true)) continue;
    $n = $db->table($fk->t)->whereIn($fk->c, array_keys($set[$fk->rt]))->count();
    if ($n) $links[] = [$fk->t, $fk->c, $fk->rt, $n];
}

// Rows in the set that also carry another tenant's id are shared: stop and report.
$shared = [];
foreach ($set as $t => $ids) {
    if ($t === 'tenants' || !in_array('tenant_id', $cols[$t] ?? [], true)) continue;
    $q = $db->table($t)->whereIn('id', array_keys($ids))->whereNotNull('tenant_id')->whereNotIn('tenant_id', $tenants);
    // A wallet that a removed login owns under another tenant (zero-balance copies) goes with the login.
    if ($t === 'wallets' && !empty($set['users'])) $q->where(fn ($w) => $w->where('owner_type', '!=', 'user')->orWhereNotIn('owner_id', array_keys($set['users'])));
    $n = $q->count();
    if ($n) $shared[$t] = $n;
}
$money = $db->table('wallets')->whereIn('id', array_keys($set['wallets'] ?? []))->sum('balance');
echo 'tenants: ' . implode(',', $tenants) . "\n";
foreach ($set as $t => $ids) echo str_pad($t, 34) . count($ids) . "\n";
foreach ($links as $l) echo str_pad($l[0] . ' (by ' . $l[1] . ')', 34) . $l[3] . "\n";
echo 'wallet balance in set: ' . $money . "\n";
echo $shared ? 'SHARED rows (other tenants): ' . json_encode($shared) . "\n" : "shared rows: none\n";
if ($mode === 'plan') { echo "PLAN-OK\n"; return; }

$dir = getenv('HOME') . "/deploy-backups/remove-tenant-$tid";
@mkdir($dir, 0700, true);
$file = "$dir/rows.json.gz";
if (!is_file($file)) {
    $dump = [];
    foreach ($set as $t => $ids) foreach (array_chunk(array_keys($ids), 500) as $chunk) foreach ($db->table($t)->whereIn('id', $chunk)->get() as $row) $dump[$t][] = $row;
    foreach ($links as $l) $dump[$l[0]] = array_merge($dump[$l[0]] ?? [], $db->table($l[0])->whereIn($l[1], array_keys($set[$l[2]]))->get()->all());
    file_put_contents($file, gzencode(json_encode(['tenant' => $tid, 'tenants' => $tenants, 'taken_at' => date('c'), 'rows' => $dump], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 9));
    echo "backup written: $file (" . filesize($file) . " bytes)\n";
} else echo "backup kept: $file\n";
if ($mode === 'backup') { echo "BACKUP-OK\n"; return; }
if ($shared) { echo "STOP: shared rows found, nothing deleted\n"; return; }

$db->statement('SET FOREIGN_KEY_CHECKS=0');
try {
    $db->transaction(function () use ($db, $set, $links) {
        foreach ($links as $l) $db->table($l[0])->whereIn($l[1], array_keys($set[$l[2]]))->delete();
        foreach ($set as $t => $ids) foreach (array_chunk(array_keys($ids), 500) as $chunk) $db->table($t)->whereIn('id', $chunk)->delete();
    });
} finally { $db->statement('SET FOREIGN_KEY_CHECKS=1'); }
// Nothing left that points at the removed rows.
$left = [];
foreach ($fks as $fk) {
    if (empty($set[$fk->rt]) || $fk->rc !== 'id') continue;
    $n = $db->table($fk->t)->whereIn($fk->c, array_keys($set[$fk->rt]))->count();
    if ($n) $left[$fk->t . '.' . $fk->c] = $n;
}
foreach ($tables as $t) if (in_array('tenant_id', $cols[$t] ?? [], true)) { $n = $db->table($t)->whereIn('tenant_id', $tenants)->count(); if ($n) $left[$t . '.tenant_id'] = $n; }
echo $left ? 'LEFT: ' . json_encode($left) . "\n" : "nothing references the removed rows\n";
echo "APPLY-OK\n";
