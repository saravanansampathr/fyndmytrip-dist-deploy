<?php
/**
 * FyndMyTrip website: the HTML for every page, with its own search-engine
 * tags, for whichever site is being visited (the main site or a white-label
 * partner's domain). Also answers /sitemap.xml, /robots.txt and /store/.
 *
 * Generated into the website folder by tools/seo/build_seo.py; .htaccess
 * sends every URL that is not a real file here. For each page it writes the
 * title, description, canonical link, robots rule, Open Graph / Twitter tags,
 * schema.org JSON-LD and the page's headline, text and links into the app's
 * index.html, so search engines and link previews see the real page before
 * the app starts. Fixed pages come from seo/pages.json (tools/seo/seo_data.py);
 * pages from the database (holiday packages, destinations, visas, policy
 * pages), the site's name and contact, and admin overrides come from the API
 * (GET /api/seo/page, /api/seo/sitemap), cached here for 15 minutes. When the
 * API cannot be reached the page still loads with its fixed tags.
 *
 * Works on PHP 7.2+ with or without the curl extension.
 */

$FMT_DIR = __DIR__;
// Global on purpose: the helpers below read it (also when this file is included from a function).
$FMT_CFG = $GLOBALS['FMT_CFG'] = json_decode((string) @file_get_contents($FMT_DIR.'/seo/pages.json'), true);
if (! is_array($FMT_CFG)) {
    fmt_plain_app();
}

function fmt_plain_app()
{
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__.'/index.html');
    exit;
}

function fmt_e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fmt_host()
{
    $h = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h);

    return preg_match('/^[a-z0-9.-]{1,253}$/', $h) ? $h : '';
}

function fmt_cache_dir()
{
    $d = rtrim(sys_get_temp_dir(), '/').'/fmt-seo-'.substr(md5(__DIR__), 0, 10);
    if (! is_dir($d)) {
        @mkdir($d, 0700, true);
    }

    return $d;
}

/** Now and then (1 request in 200), delete cached answers older than two days. */
function fmt_cache_sweep()
{
    if (mt_rand(1, 200) !== 1) {
        return;
    }
    foreach ((array) glob(fmt_cache_dir().'/*.json') as $f) {
        if (is_file($f) && time() - (int) @filemtime($f) > 172800) {
            @unlink($f);
        }
    }
}

/** GET an API path with this site's host; cached 15 min, stale copy kept for a day if the API is down. */
function fmt_api($path, $query, $host, $ttl = 900)
{
    global $FMT_CFG;
    $url = rtrim($FMT_CFG['api'], '/').$path.($query ? '?'.http_build_query($query) : '');
    $file = fmt_cache_dir().'/'.md5($host.'|'.$url).'.json';
    $age = is_file($file) ? time() - filemtime($file) : null;
    if ($age !== null && $age < $ttl) {
        $hit = json_decode((string) @file_get_contents($file), true);
        if (is_array($hit)) {
            return $hit;
        }
    }
    $headers = ['Accept: application/json', 'X-Storefront-Host: '.$host, 'User-Agent: FyndMyTrip-website-seo/1.0'];
    $body = null;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => 8, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }
    $json = ($code === 200 && is_string($body)) ? json_decode($body, true) : null;
    if (is_array($json) && isset($json['data'])) {
        // Only cache hosts the API knows (a made-up Host header must not fill the disk).
        $known = isset($json['data']['site']['host']) && in_array($host, [$json['data']['site']['host'], 'www.'.$json['data']['site']['host']], true);
        // Pages that don't exist are not cached: random addresses must not fill the disk.
        $worth = ! empty($json['data']['page']) || ($query['path'] ?? '') === '/' || ($query['path'] ?? null) === null;
        if ($worth && ($known || $host === ($FMT_CFG['host'] ?? ''))) {
            fmt_cache_sweep();
            @file_put_contents($file.'.tmp', json_encode($json['data']));
            @rename($file.'.tmp', $file);
        }

        return $json['data'];
    }
    if ($age !== null && $age < 86400) {
        $hit = json_decode((string) @file_get_contents($file), true);
        if (is_array($hit)) {
            return $hit;
        }
    }

    return null;
}

/** The site when the API gives none: this host, the build's brand. Never indexable: when unsure, keep pages out of Google. */
function fmt_default_site($host)
{
    global $FMT_CFG;

    return [
        'name' => $FMT_CFG['brand'], 'origin' => $host ? 'https://'.$host : $FMT_CFG['site'], 'host' => $host,
        'is_partner' => $host !== ($FMT_CFG['host'] ?? ''), 'logo' => null, 'email' => null, 'phone' => null,
        'address' => null, 'social' => [], 'modules' => $FMT_CFG['modules'], 'indexable' => false,
    ];
}

/**
 * Puts the site's name and address into a text. The name is typed by a
 * partner (or a public agent sign-up), so in HTML ($html = true) it is
 * escaped: a name like <img onerror=...> must show as text, never run.
 * Plain-text fields (title, description) are escaped later by fmt_e().
 */
function fmt_brand($s, $site, $html = false)
{
    $name = $html ? fmt_e($site['name']) : (string) $site['name'];
    $origin = $html ? fmt_e($site['origin']) : (string) $site['origin'];

    return str_replace(['{brand}', '{origin}'], [$name, $origin], (string) $s);
}

/** Only the 'body' and 'footer' fields of seo/pages.json are HTML. */
function fmt_brand_deep($v, $site, $html = false)
{
    if (is_string($v)) {
        return fmt_brand($v, $site, $html);
    }
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            $v[$k] = fmt_brand_deep($x, $site, $html || in_array($k, ['body', 'footer', 'html'], true));
        }
    }

    return $v;
}

function fmt_route_match($path)
{
    global $FMT_CFG;
    foreach ($FMT_CFG['routes'] as $r) {
        $parts = [];
        foreach (explode('/', $r) as $seg) {
            $parts[] = ($seg !== '' && $seg[0] === ':') ? '[^/]+' : preg_quote($seg, '#');
        }
        if (preg_match('#^'.implode('/', $parts).'$#', $path)) {
            return true;
        }
    }

    return false;
}

function fmt_is_private($path)
{
    global $FMT_CFG;
    foreach ($FMT_CFG['private'] as $p) {
        if ($path === $p || strpos($path, rtrim($p, '/').'/') === 0) {
            return true;
        }
    }

    return (bool) preg_match('#/checkout$#', $path);
}

function fmt_json_ld($graph)
{
    return '<script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@graph' => array_values($graph)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP).'</script>';
}

function fmt_abs($url, $site)
{
    if (! $url) {
        return null;
    }
    if (strpos($url, '//') === 0) {
        return 'https:'.$url;
    }

    return preg_match('#^https?://#', $url) ? $url : $site['origin'].'/'.ltrim($url, '/');
}

function fmt_org($site, $data)
{
    if (isset($data['organization']) && is_array($data['organization'])) {
        return $data['organization'];
    }

    return array_filter(['@type' => 'TravelAgency', '@id' => $site['origin'].'/#org', 'name' => $site['name'], 'url' => $site['origin'].'/', 'logo' => $site['logo']]);
}

function fmt_head($m)
{
    $h = ['<title>'.fmt_e($m['title']).'</title>', '<meta name="description" content="'.fmt_e($m['description']).'" />',
        '<meta name="robots" content="'.fmt_e($m['robots']).'" />'];
    if ($m['canonical']) {
        $h[] = '<link rel="canonical" href="'.fmt_e($m['canonical']).'" />';
    }
    $h[] = '<meta property="og:type" content="'.fmt_e($m['og_type']).'" />';
    $h[] = '<meta property="og:site_name" content="'.fmt_e($m['site']['name']).'" />';
    $h[] = '<meta property="og:locale" content="en_IN" />';
    $h[] = '<meta property="og:title" content="'.fmt_e($m['title']).'" />';
    $h[] = '<meta property="og:description" content="'.fmt_e($m['description']).'" />';
    $h[] = '<meta property="og:url" content="'.fmt_e($m['url']).'" />';
    if ($m['image']) {
        $h[] = '<meta property="og:image" content="'.fmt_e($m['image']).'" />';
        $h[] = '<meta property="og:image:alt" content="'.fmt_e($m['h1'] ?: $m['title']).'" />';
    }
    $h[] = '<meta name="twitter:card" content="'.($m['image'] && $m['og_type'] !== 'website' ? 'summary_large_image' : 'summary').'" />';
    $h[] = '<meta name="twitter:title" content="'.fmt_e($m['title']).'" />';
    $h[] = '<meta name="twitter:description" content="'.fmt_e($m['description']).'" />';
    if ($m['image']) {
        $h[] = '<meta name="twitter:image" content="'.fmt_e($m['image']).'" />';
    }
    if ($m['graph']) {
        $h[] = fmt_json_ld($m['graph']);
    }
    // For the app: landing-page filters and the tags already set.
    $h[] = '<script>window.FMT_SEO_PAGE='.json_encode(['path' => $m['path'], 'public' => ! empty($m['public']), 'title' => $m['title'], 'description' => $m['description'], 'params' => $m['params'] ?: null, 'status' => $m['status'], 'indexable' => (bool) $m['site']['indexable'], 'origin' => $m['site']['origin']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP).'</script>';

    return "\n    ".implode("\n    ", $h)."\n";
}

function fmt_send($html, $status, $robots)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    if (strpos($robots, 'noindex') !== false) {
        header('X-Robots-Tag: '.$robots);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $html;
    }
    exit;
}

function fmt_redirect($to)
{
    header('Location: '.$to, true, 301);
    header('Cache-Control: max-age=3600');
    exit;
}

$host = fmt_host();
$mode = $_GET['fmt_seo'] ?? 'page';
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) parse_url($uri, PHP_URL_PATH);
$qs = (string) parse_url($uri, PHP_URL_QUERY);
$qs = preg_replace('/(^|&)fmt_seo=[^&]*/', '', $qs);
$qs = ltrim((string) $qs, '&');

// ---------------------------------------------------------------- robots.txt
if ($mode === 'robots') {
    $data = fmt_api('/seo/page', ['path' => '/'], $host);
    $site = $data['site'] ?? fmt_default_site($host);
    // AI crawlers and AI page fetchers may not read or train on the site (the
    // website's .htaccess also refuses them). Search engines may index it.
    // Signed-in pages are not listed here: listing them would hand out a map
    // of the back office, and each of them already tells search engines
    // "noindex, nofollow" itself.
    $out = ['# '.$site['name'].' content, design and prices may not be copied, scraped or used to train AI.', ''];
    foreach (['GPTBot', 'ChatGPT-User', 'OAI-SearchBot', 'ClaudeBot', 'Claude-User', 'Claude-SearchBot', 'anthropic-ai', 'PerplexityBot', 'Perplexity-User', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'Bytespider', 'Amazonbot', 'meta-externalagent', 'meta-externalfetcher', 'FacebookBot', 'Diffbot', 'cohere-ai', 'cohere-training-data-crawler', 'YouBot', 'AI2Bot', 'ImagesiftBot', 'Timpibot', 'omgili', 'MistralAI-User', 'DuckAssistBot', 'PanguBot', 'Webzio-Extended', 'GoogleOther'] as $bot) {
        $out[] = 'User-agent: '.$bot;
    }
    $out[] = 'Disallow: /';
    $out[] = '';
    $out[] = 'User-agent: *';
    $out[] = 'Allow: /';
    $out[] = 'Disallow: /*/checkout';
    $out[] = 'Disallow: /seo/';
    $out[] = '';
    $out[] = 'Sitemap: '.$site['origin'].'/sitemap.xml';
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo implode("\n", $out)."\n";
    exit;
}

// --------------------------------------------------------------- sitemap.xml
if ($mode === 'sitemap') {
    $data = fmt_api('/seo/sitemap', [], $host, 3600);
    $site = $data['site'] ?? (fmt_api('/seo/page', ['path' => '/'], $host)['site'] ?? fmt_default_site($host));
    $mods = $site['modules'];
    $urls = [];
    $today = gmdate('Y-m-d');
    foreach ($FMT_CFG['pages'] as $path => $p) {
        if (! empty($p['module']) && ! in_array($p['module'], $mods, true)) {
            continue;
        }
        $urls[$path] = ['path' => $path, 'lastmod' => $FMT_CFG['built'] ?? $today, 'priority' => $p['priority'] ?? '0.6'];
    }
    foreach (($data['urls'] ?? []) as $u) {
        if (isset($u['path']) && preg_match('#^/[a-z0-9/_.-]*$#', $u['path'])) {
            $urls[$u['path']] = $u;
        }
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo '<?xml version="1.0" encoding="UTF-8"?>'."\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'."\n";
    foreach ($urls as $u) {
        echo '  <url><loc>'.fmt_e($site['origin'].($u['path'] === '/' ? '/' : $u['path'])).'</loc>';
        if (! empty($u['lastmod'])) {
            echo '<lastmod>'.fmt_e(substr((string) $u['lastmod'], 0, 10)).'</lastmod>';
        }
        echo '<priority>'.fmt_e($u['priority'] ?? '0.6').'</priority>';
        $img = fmt_abs($u['image'] ?? null, $site);
        if ($img && preg_match('#^https://#', $img)) {
            echo '<image:image><image:loc>'.fmt_e($img).'</image:loc>'.(! empty($u['image_title']) ? '<image:title>'.fmt_e($u['image_title']).'</image:title>' : '').'</image:image>';
        }
        echo "</url>\n";
    }
    echo "</urlset>\n";
    exit;
}

// ------------------------------------------------------------ store (templates)
if ($mode === 'store') {
    $tpl = @file_get_contents($FMT_DIR.'/store/index.html');
    if ($tpl === false) {
        fmt_plain_app();
    }
    $data = fmt_api('/seo/page', ['path' => '/'], $host);
    $site = $data['site'] ?? fmt_default_site($host);
    $ov = $data['override'] ?? null;
    $robots = $site['indexable'] ? 'index, follow, max-image-preview:large, max-snippet:-1' : 'noindex, follow';
    $list = [];
    foreach (['flight' => 'Flights', 'hotel' => 'Hotels', 'bus' => 'Buses', 'holiday' => 'Holidays'] as $k => $label) {
        if (in_array($k, $site['modules'], true)) {
            $list[] = $label;
        }
    }
    $list = $list ?: ['Travel'];
    $what = count($list) > 1 ? implode(', ', array_slice($list, 0, -1)).' & '.end($list) : $list[0];
    $m = [
        'path' => '/store/', 'status' => 200, 'params' => null, 'robots' => $robots, 'site' => $site, 'og_type' => 'website', 'h1' => '',
        'title' => $site['name'].': Book '.$what.' Online',
        'description' => 'Search and book '.strtolower($what).' with '.$site['name'].'. Live prices with taxes included, secure payment and instant confirmation.',
        'url' => $site['origin'].'/store/', 'canonical' => $site['origin'].'/store/', 'image' => fmt_abs($site['logo'], $site),
    ];
    $m['graph'] = [fmt_org($site, $data ?: []), ['@type' => 'WebPage', 'name' => $m['title'], 'url' => $m['url'], 'description' => $m['description'], 'inLanguage' => 'en', 'isPartOf' => ['@id' => $site['origin'].'/#website']]];
    $tpl = preg_replace('#<title>.*?</title>#s', '', $tpl, 1);
    $tpl = preg_replace('#<meta name="description"[^>]*>#', '', $tpl, 1);
    $tpl = preg_replace('#(<meta name="viewport"[^>]*>)#', '$1'.str_replace(['\\', '$'], ['\\\\', '\\$'], fmt_head($m)), $tpl, 1);
    // Text for crawlers inside the page area (the store replaces it when it starts).
    $links = ['flight' => ['/flights', 'Flights'], 'hotel' => ['/hotels', 'Hotels'], 'bus' => ['/buses', 'Bus tickets'], 'holiday' => ['/packages', 'Holiday packages'], 'visa' => ['/visa', 'Visa']];
    $pre = '<h1>'.fmt_e('Book '.$what.' online with '.$site['name']).'</h1><p>'.fmt_e($m['description']).'</p><p>'
        .fmt_e('Compare fares and room rates from trusted suppliers, see every tax and fee before you pay, and get your e-ticket or voucher by email and WhatsApp the moment your booking is confirmed. Help is on hand before, during and after your trip.').'</p><nav>';
    foreach ($links as $k => $l) {
        if (in_array($k, $site['modules'], true)) {
            $pre .= '<a href="'.fmt_e($l[0]).'">'.fmt_e($l[1]).'</a> ';
        }
    }
    $pre .= '<a href="/about-us">About us</a> <a href="/contact-us">Contact us</a></nav>';
    $tpl = preg_replace('#(<main id="page"[^>]*>)\s*(</main>)#', '$1'.str_replace(['\\', '$'], ['\\\\', '\\$'], $pre).'$2', $tpl, 1);
    fmt_send($tpl, 200, $robots);
}

// --------------------------------------------------------------------- pages
// One address per page: no trailing slash; public catalogue pages in lower
// case (other paths keep their case: they can carry tokens).
$decoded = rawurldecode($rawPath);
$path = '/'.trim($decoded, '/');
if (preg_match('#^/[A-Za-z0-9/_.-]*$#', $path)) {
    $lower = strtolower($path);
    $fold = $lower !== $path && (isset($FMT_CFG['pages'][$lower]) || preg_match('#^/(packages|holidays|visa)(/|$)#', $lower));
    if ($fold || ($path !== $decoded && $rawPath !== '/')) {
        fmt_redirect(($fold ? $lower : $path).($qs !== '' ? '?'.$qs : ''));
    }
}

$shell = @file_get_contents($FMT_DIR.'/seo/shell.html');
if ($shell === false) {
    fmt_plain_app();
}
if ($path === '/holidays') {
    fmt_redirect('/packages'.($qs !== '' ? '?'.$qs : ''));
}
$static = $FMT_CFG['pages'][$path] ?? null;
$private = fmt_is_private($path);
$known = $static || fmt_route_match($path);
$data = ($known && ! $private) ? fmt_api('/seo/page', ['path' => $path], $host) : (($private || ! $known) ? fmt_api('/seo/page', ['path' => '/'], $host) : null);
$site = $data['site'] ?? fmt_default_site($host);
$page = ($known && ! $private) ? ($data['page'] ?? null) : null;
$ov = ($known && ! $private) ? ($data['override'] ?? null) : null;

if ($page && ($page['status'] ?? 200) === 301 && ! empty($page['redirect'])) {
    fmt_redirect($page['redirect']);
}
$status = ! $known ? 404 : (int) ($page['status'] ?? 200);
// The API did not answer (and no cached copy): tell crawlers to come back later instead of indexing a bare page.
$apiDown = $known && ! $private && $data === null;
if ($apiDown) {
    $status = 503;
    header('Retry-After: 300');
}
$moduleOff = $static && ! empty($static['module']) && ! in_array($static['module'], $site['modules'], true);
if ($moduleOff) {
    $status = 404;
}
$st = $static ? fmt_brand_deep($static, $site) : [];

if ($status === 404) {
    $title = 'Page not found | '.$site['name'];
    $desc = 'This page is not available on '.$site['name'].'. Search flights, hotels, buses and holidays from the home page.';
} elseif ($private) {
    $title = $site['name'];
    $desc = $st['description'] ?? '';
} else {
    $title = $ov['title'] ?? ($page['title'] ?? ($st['title'] ?? $site['name']));
    $desc = $ov['description'] ?? ($page['description'] ?? ($st['description'] ?? ''));
}
if (function_exists('mb_strlen') && mb_strlen($desc) > 160) {
    $cut = mb_substr($desc, 0, 159);
    $desc = rtrim(mb_substr($cut, 0, (int) mb_strrpos($cut, ' ')), ' ,.;:').'…';
}
if ($desc === '') {
    $desc = 'Book flights, hotels, bus tickets, holiday packages and visas with '.$site['name'].'. Clear prices, secure payment and instant confirmation.';
}
$noindexFollow = in_array($path, $FMT_CFG['noindex_follow'], true);
$indexable = $site['indexable'] && $status === 200 && ! $private && ! $noindexFollow;
$robots = $private ? 'noindex, nofollow' : ($indexable ? 'index, follow, max-image-preview:large, max-snippet:-1' : 'noindex, follow');
$url = $site['origin'].($path === '/' ? '/' : $path);
$image = fmt_abs($page['image'] ?? ($st['image'] ?? null), $site) ?: fmt_abs($site['logo'], $site);
$h1 = $page['h1'] ?? ($st['h1'] ?? '');

// Structured data: the business, the website (home), this page, its breadcrumb trail and its own nodes.
$graph = [];
if ($status === 200 && ! $private) {
    $graph[] = fmt_org($site, $data ?: []);
    if ($path === '/') {
        $graph[] = ['@type' => 'WebSite', '@id' => $site['origin'].'/#website', 'name' => $site['name'], 'url' => $site['origin'].'/', 'inLanguage' => 'en',
            'publisher' => ['@id' => $site['origin'].'/#org'],
            'potentialAction' => in_array('holiday', $site['modules'], true) ? ['@type' => 'SearchAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $site['origin'].'/packages?q={search_term_string}'], 'query-input' => 'required name=search_term_string'] : null];
        $graph[count($graph) - 1] = array_filter($graph[count($graph) - 1]);
    }
    $crumbs = $page['breadcrumbs'] ?? ($st['breadcrumbs'] ?? null);
    $graph[] = array_filter(['@type' => 'WebPage', '@id' => $url.'#webpage', 'url' => $url, 'name' => $title, 'description' => $desc, 'inLanguage' => 'en',
        'isPartOf' => ['@type' => 'WebSite', '@id' => $site['origin'].'/#website', 'name' => $site['name'], 'url' => $site['origin'].'/'],
        'primaryImageOfPage' => $image ? ['@type' => 'ImageObject', 'url' => $image] : null,
        'breadcrumb' => $crumbs && count($crumbs) > 1 ? ['@id' => $url.'#breadcrumb'] : null]);
    if ($crumbs && count($crumbs) > 1) {
        $items = [];
        foreach (array_values($crumbs) as $i => $c) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[1], 'item' => $site['origin'].($c[0] === '/' ? '/' : $c[0])];
        }
        $graph[] = ['@type' => 'BreadcrumbList', '@id' => $url.'#breadcrumb', 'itemListElement' => $items];
    }
    foreach (array_merge($st['jsonld'] ?? [], $page['jsonld'] ?? []) as $node) {
        if (is_array($node)) {
            $graph[] = $node;
        }
    }
}

$m = ['path' => $path, 'status' => $status, 'public' => $status === 200 && ! $private, 'params' => $page['params'] ?? ($st['params'] ?? null), 'robots' => $robots, 'site' => $site,
    'og_type' => $page['og_type'] ?? 'website', 'title' => $title, 'description' => $desc, 'url' => $url,
    'canonical' => ($status === 200 && ! $private) ? $url : null, 'image' => $image, 'h1' => $h1, 'graph' => $graph];

// The page's text for search engines (the app replaces it when it starts).
$body = '';
if ($status === 200 && ! $private) {
    $body = $page && isset($page['html']) ? '<h1>'.fmt_e($h1).'</h1>'.$page['html'] : ($st['body'] ?? '');
    if (! empty($page['html_append'])) {
        $body .= $page['html_append'];
    }
    $nav = '';
    foreach ($FMT_CFG['nav'] as $n) {
        if (empty($n[2]) || in_array($n[2], $site['modules'], true)) {
            $nav .= '<a href="'.fmt_e($n[0]).'">'.fmt_e($n[1]).'</a> ';
        }
    }
    $crumbHtml = '';
    if (! empty($crumbs) && count($crumbs) > 2) {
        $parts = [];
        foreach ($crumbs as $i => $c) {
            $parts[] = $i === count($crumbs) - 1 ? '<span>'.fmt_e($c[1]).'</span>' : '<a href="'.fmt_e($c[0]).'">'.fmt_e($c[1]).'</a>';
        }
        $crumbHtml = '<nav aria-label="Breadcrumb">'.implode(' › ', $parts).'</nav>';
    }
    $body = '<div class="fmt-pre" data-fmt-prerender><header><a href="/">'.fmt_e($site['name']).'</a> <nav aria-label="Services">'.$nav.'</nav></header><main>'
        .$crumbHtml.$body.'</main><footer>'.fmt_brand($FMT_CFG['footer'], $site, true).'</footer></div>';
} elseif ($status === 404) {
    $body = '<div class="fmt-pre" data-fmt-prerender><h1>Page not found</h1><p><a href="/">Go to the home page</a></p></div>';
}

$html = str_replace(['<!--FMT_SEO_HEAD-->', '<!--FMT_SEO_BODY-->'], [fmt_head($m), $body], $shell);
fmt_send($html, $status, $robots);
