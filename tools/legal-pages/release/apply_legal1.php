<?php
// Legal pages release 1: edits three shared API files (routes/api.php,
// SeoService.php, CmsPageController.php) in place, each edit replacing an
// exact passage, so changes other releases made elsewhere in them stay.
// Safe to run twice (an edit already made is skipped).
//   php apply_legal1.php <api_root> check|apply
$root = rtrim($argv[1] ?? '', '/');
$mode = $argv[2] ?? 'check';
if (! is_dir($root) || ! in_array($mode, ['check', 'apply'], true)) { fwrite(STDERR, "usage: php apply_legal1.php <api_root> check|apply\n"); exit(1); }
$edits = json_decode(file_get_contents(__DIR__.'/edits-legal1.json'), true);
$files = [];
foreach ($edits as $i => $e) {
    $p = $root.'/'.$e['file'];
    $s = $files[$p] ?? @file_get_contents($p);
    if ($s === false) { fwrite(STDERR, "missing file: {$e['file']}\n"); exit(1); }
    if (substr_count($s, $e['new']) >= 1) { echo "{$e['file']} edit ".($i + 1).": already done (OK)\n"; $files[$p] = $s; continue; }
    $n = substr_count($s, $e['old']);
    if ($n !== 1) { fwrite(STDERR, "{$e['file']} edit ".($i + 1).": passage found {$n} times, expected 1: stop and compare\n"); exit(1); }
    $files[$p] = str_replace($e['old'], $e['new'], $s);
    echo "{$e['file']} edit ".($i + 1).": will apply\n";
}
if ($mode === 'apply') {
    foreach ($files as $p => $s) { file_put_contents($p, $s); }
    echo "APPLIED\n";
} else {
    echo "CHECK-OK\n";
}
