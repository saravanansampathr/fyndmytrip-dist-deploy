<?php
/*
 * Holiday packages listed more than once (Dec 22 2026, Saravanan: "Delete all the duplicate
 * holiday packages"). Run from the API folder:
 *   php ~/deploy-uploads/dec20/holiday_duplicates.php            report only (changes nothing)
 *   php ~/deploy-uploads/dec20/holiday_duplicates.php --delete   delete the copies listed as GO
 * A duplicate set = same account, same name (case and spacing ignored), same nights and days,
 * same destination. In each set the copy KEPT is the one with bookings, enquiries, quotes,
 * wishlists or leads, then the one with a cover image, then the most complete (photos,
 * itinerary days, prices), then the oldest. A copy is never deleted while it has bookings,
 * enquiries, quotes, wishlists or leads: it is listed as HOLD instead.
 * --delete stops unless a database dump from the last hour is in
 * ~/deploy-backups/holiday-dups-<env>/db.sql.gz.
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$delete = in_array('--delete', $argv, true);
$norm = fn ($s) => trim(preg_replace('/\s+/', ' ', mb_strtolower(str_replace(['—', '–'], '-', (string) $s))));
$pk = DB::table('holiday_packages')->get();
$groups = [];
foreach ($pk as $p) {
    $groups[implode('|', [$p->tenant_id ?? 'platform', $norm($p->name), $p->duration_nights, $p->duration_days, $norm($p->destination_city)])][] = $p;
}
$has = fn ($t) => DB::getSchemaBuilder()->hasTable($t);
$refs = function ($p) use ($has) {
    $slug = $p->slug;
    $r = [
        'bookings' => DB::table('bookings')->where('module', 'holiday')->where(fn ($q) => $q->where('metadata->package_id', $p->id)->orWhere('metadata->package_slug', $slug))->count(),
        'enquiries' => $has('holiday_enquiries') ? DB::table('holiday_enquiries')->where('holiday_package_id', $p->id)->count() : 0,
        'quotes' => $has('quote_items') ? DB::table('quote_items')->where('module', 'holiday')->where(fn ($q) => $q->where('source', 'like', '%"'.$slug.'"%')->orWhere('source', 'like', '%"package_id":'.$p->id.'%'))->count() : 0,
        'wishlists' => $has('wishlist_items') ? DB::table('wishlist_items')->where('module', 'holiday')->where(fn ($q) => $q->where('subject_key', 'like', '%'.$slug.'%')->orWhere('url', 'like', '%/packages/'.$slug.'%'))->count() : 0,
        'leads' => $has('marketing_leads') ? DB::table('marketing_leads')->where(fn ($q) => $q->where('subject_ref', $slug)->orWhere('subject_ref', (string) $p->id))->count() : 0,
    ];
    $r['linked'] = array_sum($r);
    $r['complete'] = ($has('holiday_package_media') ? DB::table('holiday_package_media')->where('holiday_package_id', $p->id)->count() : 0)
        + DB::table('holiday_package_itinerary_days')->where('holiday_package_id', $p->id)->count()
        + DB::table('holiday_package_price_tiers')->where('holiday_package_id', $p->id)->count();
    $r['cover'] = trim((string) $p->cover_image_url) !== '' ? 1 : 0;

    return $r;
};
$sets = 0; $go = []; $hold = [];
foreach ($groups as $rows) {
    if (count($rows) < 2) continue;
    $sets++;
    $info = [];
    foreach ($rows as $p) $info[$p->id] = $refs($p);
    usort($rows, fn ($a, $b) => [$info[$b->id]['linked'] > 0, $info[$b->id]['cover'], $info[$b->id]['complete'], -$b->id] <=> [$info[$a->id]['linked'] > 0, $info[$a->id]['cover'], $info[$a->id]['complete'], -$a->id]);
    $keep = array_shift($rows);
    $k = $info[$keep->id];
    printf("SET %d: %s (%sN/%sD, %s)\n  KEEP #%d %s  [%s, cover %s, linked %d, details %d]\n", $sets, $keep->name, $keep->duration_nights, $keep->duration_days, $keep->destination_city ?: '-', $keep->id, $keep->slug, $keep->status, $k['cover'] ? 'yes' : 'no', $k['linked'], $k['complete']);
    foreach ($rows as $p) {
        $i = $info[$p->id];
        $tag = $i['linked'] > 0 ? 'HOLD' : 'GO';
        printf("  %-4s #%d %s  [%s, cover %s, bookings %d, enquiries %d, quotes %d, wishlists %d, leads %d, details %d]\n", $tag, $p->id, $p->slug, $p->status, $i['cover'] ? 'yes' : 'no', $i['bookings'], $i['enquiries'], $i['quotes'], $i['wishlists'], $i['leads'], $i['complete']);
        $tag === 'GO' ? $go[] = $p->id : $hold[] = $p->id;
    }
}
printf("\nTOTAL: %d packages, %d duplicate sets, %d copies to delete, %d copies held (linked)\n", count($pk), $sets, count($go), count($hold));
echo 'GO_IDS='.implode(',', $go)."\n";
if ($delete) {
    if (! $go) { echo "nothing to delete\n"; exit; }
    // A database dump from the last hour must exist (see the README: dbdump).
    $dumps = glob(getenv('HOME').'/deploy-backups/holiday-dups-*/db.sql.gz') ?: [];
    $fresh = array_filter($dumps, fn ($f) => filesize($f) > 1000 && filemtime($f) > time() - 3600);
    if (! $fresh) { echo "STOP: no database backup from the last hour in ~/deploy-backups/holiday-dups-*/db.sql.gz\n"; exit(1); }
    // Itinerary days, prices, rates, media and price history go with each copy (cascade);
    // enquiries keep their record with the package link cleared (none on GO copies anyway).
    $n = DB::transaction(fn () => DB::table('holiday_packages')->whereIn('id', $go)->delete());
    echo "DELETED: $n\n";
}
