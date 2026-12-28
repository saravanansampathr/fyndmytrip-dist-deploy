<?php
// Read-only scan for leftovers inside a FyndMyTrip top folder (site/ and api/).
// Usage: php junk-scan.php /home/saisaran1987/fyndmytrip.com [--prune]
// --prune removes the approved leftovers: website asset files no page uses and older than
// 2 days (so pages already open in a browser keep working), cPanel's .htaccess.cpanel-backup,
// the stray api/cover_image_url and the test-run cache api/.phpunit.result.cache.
// Prints: stray files by kind, and website asset files that nothing references.
$top = rtrim($argv[1] ?? '', '/');
if (!is_dir("$top/site") || !is_dir("$top/api")) { fwrite(STDERR, "not a top folder: $top\n"); exit(1); }
$skip = ['/api/vendor/', '/api/node_modules/', '/api/storage/app/public/', '/api/storage/app/backups/', '/api/storage/framework/', '/.well-known/'];
$pat = '/(\.(zip|tgz|tar|gz|bak|old|orig|tmp|swp|sql|log|sha256|diff|patch)$|~$|^error_log$|^\.DS_Store$|^(phpinfo|info|test|debug|adminer)\.php$|^(apply_edits|write_mycnf)\.php$|^edits.*\.json$|^SHA256SUMS|^deploy-.*\.sh$|copy|backup)/i';
$hits = []; $total = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($top, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname(); $rel = substr($p, strlen($top));
    if (str_starts_with($rel, '/backups/') || str_starts_with($rel, '/tools/')) continue;
    foreach ($skip as $s) if (str_contains($rel, $s)) continue 2;
    if ($f->isLink()) continue;
    if (preg_match($pat, $f->getFilename())) { $hits[] = sprintf('%8d KB  %s  %s', $f->getSize() / 1024, date('Y-m-d', $f->getMTime()), $rel); $total += $f->getSize(); }
}
sort($hits);
echo "== stray files (" . count($hits) . ", " . round($total / 1048576, 1) . " MB)\n" . implode("\n", $hits) . "\n";
// storage sizes
foreach (['storage/logs', 'storage/framework/views', 'storage/framework/cache', 'storage/framework/sessions'] as $d) {
    $s = 0; $n = 0; if (is_dir("$top/api/$d")) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$top/api/$d", FilesystemIterator::SKIP_DOTS)) as $f) { $s += $f->getSize(); $n++; }
    echo "== api/$d: $n files, " . round($s / 1048576, 1) . " MB\n";
}
foreach (glob("$top/api/storage/logs/*") as $l) printf("   %s %s MB %s\n", basename($l), round(filesize($l) / 1048576, 1), date('Y-m-d', filemtime($l)));
// unreferenced website assets: start from the html pages, follow every file name found inside
$site = "$top/site"; $assets = glob("$site/assets/*");
$names = array_map('basename', $assets);
$seen = []; $queue = array_merge(glob("$site/*.html"), glob("$site/seo/*.html"), glob("$site/*.js"), glob("$site/*.php"), glob("$site/seo/*.json"));
while ($queue) {
    $file = array_pop($queue); if (isset($seen[$file])) continue; $seen[$file] = 1;
    $txt = @file_get_contents($file); if ($txt === false) continue;
    foreach ($names as $n) if (!isset($seen["$site/assets/$n"]) && str_contains($txt, $n)) $queue[] = "$site/assets/$n";
}
$unused = []; $us = 0;
foreach ($assets as $a) if (!isset($seen[$a])) { $unused[] = basename($a); $us += filesize($a); }
echo "== website assets: " . count($assets) . " files, " . count($unused) . " not used by any page (" . round($us / 1048576, 1) . " MB)\n";
echo "   e.g. " . implode(' ', array_slice($unused, 0, 6)) . "\n";
echo "== top of site/: " . implode(' ', array_map('basename', glob("$site/{,.}*", GLOB_BRACE))) . "\n";
echo "== top of api/: " . implode(' ', array_map('basename', glob("$top/api/{,.}*", GLOB_BRACE))) . "\n";
echo "== api/public: " . implode(' ', array_map('basename', glob("$top/api/public/{,.}*", GLOB_BRACE))) . "\n";

if (in_array('--prune', $argv, true)) {
    $cut = time() - 2 * 86400; $n = 0; $mb = 0;
    foreach ($unused as $u) { $f = "$site/assets/$u"; if (is_file($f) && filemtime($f) < $cut) { $mb += filesize($f); unlink($f); $n++; } }
    echo "== removed $n unused asset files (" . round($mb / 1048576, 1) . " MB)\n";
    foreach (["$top/api/public/.htaccess.cpanel-backup", "$top/api/cover_image_url", "$top/api/.phpunit.result.cache"] as $f) if (is_file($f)) { unlink($f); echo "== removed " . substr($f, strlen($top)) . "\n"; }
}
