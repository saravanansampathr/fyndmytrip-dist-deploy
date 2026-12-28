<?php
/*
 * Holiday packages that show no cover photo (Dec 22 2026, Saravanan: "all holiday packages
 * individually no cover images too"). Read only: changes nothing. Run from the API folder:
 *   php ~/deploy-uploads/dec20/holiday_no_cover.php
 * The package page never shows a photo that needs a credit (gallery caption "Photo: ...,
 * via Wikimedia Commons" and the like): FyndMyTrip uses no credit-required photos. So a package
 * whose cover and gallery photos all need a credit shows a drawing instead of a photo.
 * This lists those packages by destination, so the right photos can be added.
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$pk = DB::table('holiday_packages')->orderBy('destination_country')->orderBy('destination_city')->orderBy('id')
    ->get(['id', 'name', 'status', 'destination_city', 'destination_country', 'cover_image_url']);
$media = DB::table('holiday_package_media')->where('media_type', 'image')->get(['holiday_package_id', 'url', 'caption'])->groupBy('holiday_package_id');
$none = [];
foreach ($pk as $p) {
    $m = $media[$p->id] ?? collect();
    $credited = $m->filter(fn ($x) => str_starts_with((string) $x->caption, 'Photo: '))->pluck('url')->all();
    $photos = array_unique(array_filter(array_merge([$p->cover_image_url], $m->pluck('url')->all())));
    $free = array_values(array_diff($photos, $credited));
    if (! $free) $none[] = $p;
}
$active = count(array_filter($none, fn ($p) => $p->status === 'active'));
echo "packages: ".count($pk).", showing no photo (all their photos need a credit): ".count($none)." ($active of them active)\n";
$by = collect($none)->groupBy(fn ($p) => trim(($p->destination_city ?: '?').', '.($p->destination_country ?: '?')));
echo "destinations that need photos: ".$by->count()."\n\nBY DESTINATION\n";
foreach ($by->sortByDesc(fn ($g) => $g->count()) as $d => $g) echo str_pad((string) $g->count(), 5, ' ', STR_PAD_LEFT)."  $d\n";
echo "\nPACKAGES\n";
foreach ($none as $p) echo "#{$p->id} [{$p->status}] {$p->name} | {$p->destination_city}, {$p->destination_country}\n";
