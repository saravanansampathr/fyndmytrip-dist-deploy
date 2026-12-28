<?php
// WhatsApp live release: adds only these changes to the API files, each file all or nothing.
// php apply.php <api dir>   Run again: says ALREADY.
$api = rtrim($argv[1], '/');
$edits = json_decode(file_get_contents(__DIR__.'/edits.json'), true);
$byFile = [];
foreach ($edits as $e) { $byFile[$e['file']][] = $e; }
$bad = 0;
foreach ($byFile as $file => $list) {
    $p = "$api/$file";
    $s = file_get_contents($p);
    $orig = $s; $state = 'EDITED';
    foreach ($list as $e) {
        if (substr_count($s, $e['new']) >= 1 && $e['new'] !== $e['old'] && strpos($s, $e['new']) !== false && substr_count($s, $e['old']) === 0) { continue; }
        $n = substr_count($s, $e['old']);
        if ($n !== 1) { $state = "ANCHOR-MISSING($n)"; break; }
        $s = str_replace($e['old'], $e['new'], $s);
    }
    if ($state === 'EDITED' && $s === $orig) { $state = 'ALREADY'; }
    if ($state === 'EDITED') { file_put_contents($p, $s); }
    if (str_starts_with($state, 'ANCHOR')) { $bad++; }
    echo "$state $file\n";
}
exit($bad ? 1 : 0);
