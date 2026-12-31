<?php
// Applies edits.json to the API on the server: each edit replaces one exact
// block (anchor) with the new text, so changes other releases made to the
// same files stay. Stops, changing nothing, if any anchor is not found
// exactly once (it lists every such edit first, so they can all be fixed at once). Safe to run twice (an edit whose marker is already there is
// skipped).
//   php apply_edits.php <api_root> check|apply [edits file]
$root = rtrim($argv[1] ?? '', '/');
$mode = $argv[2] ?? 'check';
if (!is_dir($root) || !in_array($mode, ['check', 'apply'], true)) { fwrite(STDERR, "usage: php apply_edits.php <api_root> check|apply [edits file]\n"); exit(1); }
$edits = json_decode(file_get_contents(__DIR__ . '/' . ($argv[3] ?? 'edits.json')), true);
$files = [];
$failed = 0;
foreach ($edits as $e) {
    $p = $root . '/' . $e['file'];
    $s = $files[$p] ?? @file_get_contents($p);
    if ($s === false) { fwrite(STDERR, "missing file: {$e['file']}\n"); exit(1); }
    if (strpos($s, $e['marker']) !== false) { echo "{$e['file']}: already done (" . substr($e['marker'], 0, 50) . ")\n"; $files[$p] = $s; continue; }
    $n = substr_count($s, $e['anchor']);
    if ($n !== 1) { fwrite(STDERR, "{$e['file']}: anchor found {$n} times, expected 1: stop and check\n---\n" . substr($e['anchor'], 0, 300) . "\n"); $failed++; $files[$p] = $s; continue; }
    $s = str_replace($e['anchor'], $e['text'], $s);
    echo "{$e['file']}: will change (" . substr($e['marker'], 0, 50) . ")\n";
    $files[$p] = $s;
}
if ($failed) { fwrite(STDERR, "{$failed} edit(s) did not match: nothing changed\n"); exit(1); }
if ($mode === 'apply') {
    foreach ($files as $p => $s) { file_put_contents($p, $s); }
    echo "APPLIED\n";
} else {
    echo "EDITS-CHECK-OK\n";
}
