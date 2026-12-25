<?php
/**
 * FyndMyTrip legal pages, site part: patches the website that is on the
 * server now, so every layer other releases added stays.
 *
 *   php patch_legal_pages.php <site folder> <layer .js> check|apply
 *
 * In the running bundle it
 *   - replaces the Admin settings → Pages screen (FmtAsPages) with the new
 *     one: company details, visual editor, "Use original text";
 *   - points the router's catch-all at FmtCmsAny, so any published page
 *     (cookie policy, grievance redressal, pages added in the admin) opens
 *     at /<address> instead of sending visitors to the home page;
 *   - adds Cookie policy and Grievance redressal to the footer's Legal links
 *     and renames "Terms & conditions" there to "Terms of use".
 * The patched bundle, and every chunk that imports it, is written under a
 * new file name (old files stay, so a page already open keeps working), and
 * index.html and seo/shell.html are pointed at it. seo/pages.json gets the
 * two new pages, so search engines and link previews see them.
 *
 * check changes nothing. apply refuses to run twice (it looks for the layer).
 * Works on PHP 7.4+.
 */

if ($argc < 4 || ! in_array($argv[3], ['check', 'apply'], true)) {
    fwrite(STDERR, "usage: php patch_legal_pages.php <site folder> <legal_pages.src.js> check|apply\n");
    exit(2);
}
$site = rtrim($argv[1], '/');
$layerFile = $argv[2];
$apply = $argv[3] === 'apply';
const MARK = '/* fyndmytrip legal pages layer';

function fail($msg)
{
    fwrite(STDERR, "STOP: $msg\n");
    exit(1);
}

function once($hay, $needle, $what)
{
    $n = substr_count($hay, $needle);
    if ($n !== 1) {
        fail("$what found $n times in the bundle (expected once)");
    }
}

$index = @file_get_contents("$site/index.html");
$shell = @file_get_contents("$site/seo/shell.html");
if ($index === false || $shell === false) {
    fail('index.html or seo/shell.html not found in '.$site);
}
if (! preg_match('#/assets/(index-[0-9A-Za-z_-]+\.js)#', $index, $m)) {
    fail('index.html has no main bundle');
}
$main = $m[1];
if (strpos($shell, "/assets/$main") === false) {
    fail('index.html and seo/shell.html run different bundles');
}
$js = file_get_contents("$site/assets/$main");
echo "site runs assets/$main\n";

$update = strpos($js, MARK) !== false;

// 1. Admin → Pages screen: from its function (or, on an update, the layer) to the next section's marker.
$startNeedle = $update ? MARK : 'function FmtAsPages(){';
$endNeedle = '/* ---------- Failed bookings ---------- */';
once($js, $startNeedle, 'the Pages screen');
once($js, $endNeedle, 'the marker after the Pages screen');
$start = strpos($js, $startNeedle);
$end = strpos($js, $endNeedle);
if ($end < $start) {
    fail('the Pages screen is not where expected');
}
once($js, 'function FmtCmsPage(', 'the website page component');

$layer = @file_get_contents($layerFile);
if ($layer === false || strpos($layer, MARK) === false) {
    fail('layer file missing or not the legal pages layer');
}
if ($update) {
    if (! preg_match('#\(0,U\.jsx\)\(([A-Za-z_$][\w$]*),\{to:`/`,replace:!0\}\);return /\^\[a-z0-9\]#', $js, $nm)) {
        fail('the layer in the bundle has no navigate name');
    }
    $layer = str_replace('__NAV__', $nm[1], $layer);
    if (substr($js, $start, $end - $start) === $layer."\n") {
        echo "the legal pages layer in this bundle is already this version: nothing to do\n";
        echo $apply ? "SITE-OK\n" : "CHECK-OK\n";
        exit(0);
    }
    echo "the bundle has an earlier legal pages layer: it will be replaced\n";
}

// 2. Router catch-all: today it sends every unknown address to the home page.
if ($update) {
    // already done by the earlier layer
} elseif (preg_match_all('#path:`\*`,element:\(0,U\.jsx\)\(([A-Za-z_$][\w$]*),\{to:`/`,replace:!0\}\)#', $js, $cm) !== 1) {
    fail('the router catch-all was not found once');
}
$footOld = '{to:`/disclaimer`,label:`Disclaimer`}';
$termsOld = '{to:`/terms-and-conditions`,label:`Terms & conditions`}';
$renameTerms = false;
$catchOld = null;
if (! $update) {
    $nav = $cm[1][0];
    $catchOld = $cm[0][0];
    // 3. Footer links.
    once($js, $footOld, 'the footer Disclaimer link');
    $renameTerms = substr_count($js, $termsOld) === 1;
    $layer = str_replace('__NAV__', $nav, $layer);
    echo "pages screen: found; catch-all: found (navigate = $nav); footer: found; terms label: ".($renameTerms ? 'found' : 'not found, left as is')."\n";
}

// seo/pages.json
$cfgFile = "$site/seo/pages.json";
$cfg = json_decode((string) @file_get_contents($cfgFile), true);
if (! is_array($cfg) || ! isset($cfg['pages']['/disclaimer'])) {
    fail('seo/pages.json missing or has no /disclaimer page');
}
echo "seo/pages.json: found\n";

if (! $apply) {
    echo "CHECK-OK\n";
    exit(0);
}

// ---- apply ----
$new = substr($js, 0, $start).$layer."\n".substr($js, $end);
if (! $update) {
    $new = str_replace($catchOld, 'path:`*`,element:(0,U.jsx)(FmtCmsAny,{})', $new);
    $new = str_replace($footOld, $footOld.',{to:`/cookie-policy`,label:`Cookie policy`},{to:`/grievance-redressal`,label:`Grievance redressal`}', $new);
}
if ($renameTerms) {
    $new = str_replace($termsOld, '{to:`/terms-and-conditions`,label:`Terms of use`}', $new);
}

// Files to rename: the main bundle and every asset that (directly or not) imports it.
$assets = array_values(array_filter(scandir("$site/assets"), function ($f) {
    return preg_match('/\.js$/', $f);
}));
$content = [];
foreach ($assets as $f) {
    $content[$f] = $f === $main ? $new : file_get_contents("$site/assets/$f");
}
$rename = [$main => true];
do {
    $grew = false;
    foreach ($assets as $f) {
        if (isset($rename[$f])) {
            continue;
        }
        foreach (array_keys($rename) as $r) {
            if (strpos($content[$f], $r) !== false) {
                $rename[$f] = true;
                $grew = true;
                break;
            }
        }
    }
} while ($grew);

$tag = substr(hash('sha256', $new), 0, 8);
$map = [];
foreach (array_keys($rename) as $f) {
    $map[$f] = $f === $main
        ? 'index-'.$tag.'.js'
        : preg_replace('/(-lg[0-9a-f]{6})*\.js$/', '', $f).'-lg'.substr(hash('sha256', $f.$tag), 0, 6).'.js';
}
foreach ($map as $old => $to) {
    if (file_exists("$site/assets/$to")) {
        fail("assets/$to already exists");
    }
}
foreach ($map as $old => $to) {
    $body = strtr($content[$old], $map);
    file_put_contents("$site/assets/$to", $body);
    echo "wrote assets/$to (from $old)\n";
}
foreach (["$site/index.html", "$site/seo/shell.html"] as $p) {
    $h = strtr(file_get_contents($p), $map);
    file_put_contents($p, $h);
}

// SEO pages for the two new addresses.
foreach (['/cookie-policy' => 'Cookie Policy', '/grievance-redressal' => 'Grievance Redressal Policy'] as $path => $name) {
    if (! isset($cfg['pages'][$path])) {
        $cfg['pages'][$path] = ['module' => null, 'title' => "$name | {brand}", 'description' => '', 'h1' => $name,
            'body' => '<h1>'.htmlspecialchars($name).'</h1>', 'jsonld' => [], 'breadcrumbs' => [['/', 'Home'], [$path, $name]], 'priority' => '0.3'];
    }
    if (isset($cfg['routes']) && is_array($cfg['routes']) && ! in_array($path, $cfg['routes'], true)) {
        $cfg['routes'][] = $path;
    }
}
if (isset($cfg['footer']) && is_string($cfg['footer']) && strpos($cfg['footer'], '/cookie-policy') === false) {
    $cfg['footer'] .= ' · <a href="/cookie-policy">Cookie policy</a> · <a href="/grievance-redressal">Grievance redressal</a>';
    $cfg['footer'] = str_replace('>Terms &amp; conditions</a>', '>Terms of use</a>', $cfg['footer']);
}
file_put_contents($cfgFile, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

echo "site now runs assets/{$map[$main]}\n";
echo "SITE-OK\n";
