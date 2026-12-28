<?php
/*
 * Do the holiday cover photos exist on disk? (Dec 22 2026). Read only. Run from the API folder:
 *   php ~/deploy-uploads/dec20/holiday_cover_files.php
 * For each package's cover_image_url under /storage/, checks the file in storage/app/public
 * (and its -w800 / -w480 sizes, which the site asks for first).
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$rows = DB::table('holiday_packages')->orderBy('id')->get(['id', 'name', 'status', 'destination_city', 'cover_image_url']);
$miss = []; $missSize = 0; $ok = 0; $other = 0;
foreach ($rows as $p) {
    $u = (string) $p->cover_image_url;
    if (! preg_match('#/storage/(.+)$#', parse_url($u, PHP_URL_PATH) ?? '', $m)) { $other++; continue; }
    $f = storage_path('app/public/'.$m[1]);
    if (! is_file($f) || filesize($f) < 500) { $miss[] = $p; continue; }
    $ok++;
    foreach (['-w800', '-w480'] as $s) {
        if (! is_file(preg_replace('/(\.\w+)$/', $s.'$1', $f))) { $missSize++; break; }
    }
}
echo "packages: ".count($rows).", cover file present: $ok, cover file missing: ".count($miss).", smaller sizes missing: $missSize, cover not under /storage: $other\n";
echo "public/storage link: ".(is_link(public_path('storage')) || is_dir(public_path('storage')) ? 'present' : 'MISSING')."\n";
foreach (array_slice($miss, 0, 60) as $p) echo "MISSING #{$p->id} [{$p->status}] {$p->name} | {$p->destination_city}\n";
