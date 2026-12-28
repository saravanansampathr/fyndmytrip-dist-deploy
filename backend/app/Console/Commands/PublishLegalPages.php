<?php

namespace App\Console\Commands;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Cms\Services\LegalDetails;
use Illuminate\Console\Command;

/**
 * `php artisan cms:publish-legal` — publishes the platform's legal pages
 * (config/cms_pages.php) on the main site, the way an admin would by
 * pressing Publish in Admin settings → Pages.
 *
 * Without options it only lists what it would do. --apply publishes pages
 * that have never been saved; a page someone already saved in the admin is
 * left alone unless it is named in --replace, so admin edits are never lost
 * by accident. --details lists the company details still to be entered.
 */
class PublishLegalPages extends Command
{
    protected $signature = 'cms:publish-legal
        {--apply : Publish (without it, only show what would change)}
        {--replace= : Comma-separated slugs whose saved text should be replaced by the new text}
        {--only= : Comma-separated slugs to publish (default: all legal pages)}';

    protected $description = 'Publish the platform legal pages (terms, privacy, refund, cancellation, cookie, disclaimer, grievance)';

    public const LEGAL = ['terms-and-conditions', 'privacy-policy', 'cancellation-policy', 'refund-policy', 'cookie-policy', 'disclaimer', 'grievance-redressal'];

    public function handle(): int
    {
        $list = fn ($o) => array_values(array_filter(array_map('trim', explode(',', (string) $this->option($o)))));
        $only = $list('only') ?: self::LEGAL;
        $replace = $list('replace');
        foreach (array_merge($only, $replace) as $slug) {
            if (! in_array($slug, self::LEGAL, true)) {
                $this->error("Unknown legal page: {$slug}");

                return self::FAILURE;
            }
        }

        $apply = (bool) $this->option('apply');
        foreach ($only as $slug) {
            $starter = config("cms_pages.{$slug}");
            $page = CmsPage::query()->whereNull('tenant_id')->where('slug', $slug)->first();
            $action = ! $page ? 'publish (new)' : (in_array($slug, $replace, true) ? 'replace saved text and publish' : 'keep (already saved'.($page->is_published ? ', published' : ', draft').' '.$page->updated_at?->toDateTimeString().')');
            $this->line(str_pad($slug, 22).$action);
            if ($apply && (! $page || in_array($slug, $replace, true))) {
                CmsPage::query()->updateOrCreate(['tenant_id' => null, 'slug' => $slug], [
                    'title' => $starter['title'],
                    'body' => \App\Http\Controllers\Api\CmsPageController::clean($starter['body']),
                    'meta_description' => $starter['meta_description'] ?? null,
                    'is_published' => true,
                ]);
            }
        }

        $missing = LegalDetails::missing(LegalDetails::master());
        $this->newLine();
        $this->line($missing
            ? 'Company details still to enter (Admin settings → Pages → Company details): '.implode(', ', array_map(fn ($k) => LegalDetails::TOKENS[$k], $missing))
            : 'Company details: all entered.');
        $this->line($apply ? 'PUBLISH-OK' : 'Dry run: add --apply to publish.');

        return self::SUCCESS;
    }
}
