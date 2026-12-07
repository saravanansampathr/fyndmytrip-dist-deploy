<?php
// PHP built-in server router that mirrors the website's .htaccess (tests only):
//   php -S 127.0.0.1:8040 -t <site> e2e/seo_router.php
$root = $_SERVER['DOCUMENT_ROOT'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$seo = function ($mode = null) use ($root) {
    if ($mode) {
        $_GET['fmt_seo'] = $mode;
    }
    chdir($root);
    require $root.'/seo.php';

    return true;
};
if ($path === '/robots.txt') {
    return $seo('robots');
}
if ($path === '/sitemap.xml') {
    return $seo('sitemap');
}
if ($path === '/store' || $path === '/store/' || $path === '/store/index.html') {
    return $seo('store');
}
if (strpos($path, '/seo/') === 0) {
    http_response_code(403);

    return true;
}
if ($path !== '/' && is_file($root.$path)) {
    return false;
}

return $seo();
