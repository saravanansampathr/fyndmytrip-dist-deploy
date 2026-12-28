<?php
// Usage: php compare_pages.php <api_dir> <old cms_pages.php> <slug,slug,...>
// For each legal page, says whether the text saved on the site is still the old default
// (safe to replace) or was edited in Admin settings > Website pages (stop and ask).
[$_, $api, $oldFile, $slugs] = $argv;
require $api.'/vendor/autoload.php';
$app = require $api.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$old = require $oldFile;
$edited = 0;
foreach (explode(',', $slugs) as $slug) {
    $page = App\Domains\Cms\Models\CmsPage::query()->whereNull('tenant_id')->where('slug', $slug)->first();
    if (! $page) { echo str_pad($slug, 22)."not saved yet (will be published new)\n"; continue; }
    $same = trim((string) $page->body) === trim(App\Http\Controllers\Api\CmsPageController::clean($old[$slug]['body']))
        && $page->title === $old[$slug]['title'];
    if (! $same) $edited++;
    echo str_pad($slug, 22).($same ? 'old default text: will be replaced' : 'EDITED on the site '.$page->updated_at.': stop and ask')."\n";
}
echo $edited ? "PAGES-EDITED\n" : "PAGES-OK\n";
