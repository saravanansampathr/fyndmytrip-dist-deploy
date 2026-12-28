<?php
// Dry run for the WhatsApp live release: changes nothing.
// php check.php <api dir>
$api = rtrim($argv[1], '/');
$edits = json_decode(file_get_contents(__DIR__.'/edits.json'), true);
foreach ($edits as $i => $e) {
    $s = @file_get_contents("$api/{$e['file']}");
    if ($s === false) { echo "#$i NOFILE {$e['file']}\n"; continue; }
    $o = substr_count($s, $e['old']); $n = $e['new'] !== $e['old'] ? substr_count($s, $e['new']) : 0;
    $st = $n >= 1 && $o === 0 ? 'ALREADY' : ($o === 1 ? 'OK' : "MISSING($o)");
    if ($st !== 'OK') echo "#$i $st {$e['file']}\n";
}
// New files: already there? Classes they use that live lacks?
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/files', FilesystemIterator::SKIP_DOTS));
$missing = [];
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen(__DIR__.'/files/'));
    if (file_exists("$api/$rel")) echo "EXISTS $rel\n";
    if (! str_ends_with($rel, '.php')) continue;
    preg_match_all('/^use (App\\\\[A-Za-z0-9_\\\\]+)/m', file_get_contents($f->getPathname()), $m);
    preg_match_all('/\\\\(App\\\\[A-Za-z0-9_\\\\]+)::/', file_get_contents($f->getPathname()), $m2);
    foreach (array_merge($m[1], $m2[1]) as $cls) {
        $p = 'app/'.str_replace('\\', '/', substr($cls, 4)).'.php';
        if (! file_exists("$api/$p") && ! file_exists(__DIR__."/files/$p")) $missing[$cls] = $rel;
    }
}
foreach ($missing as $c => $by) echo "NEEDS $c (by $by)\n";
echo "CHECK-DONE\n";
