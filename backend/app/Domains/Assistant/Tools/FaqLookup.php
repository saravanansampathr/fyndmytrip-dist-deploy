<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Cms\Models\ContentItem;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;

/**
 * Answers from the site's own FAQ (Admin settings → Banners, offers & FAQ),
 * the partner's own FAQ first, then the main site's. Policy questions point
 * to the published policy pages instead of the assistant restating policy.
 */
class FaqLookup
{
    private const STOP = ['the', 'a', 'an', 'is', 'are', 'what', 'how', 'do', 'does', 'can', 'i', 'my', 'you', 'your', 'to', 'for', 'of', 'in', 'on', 'it', 'and', 'or', 'me', 'we', 'be', 'with', 'there', 'any', 'will', 'should'];

    public const POLICY_PAGES = [
        'cancellation' => ['/cancellation-policy', 'Cancellation policy'],
        'refund' => ['/refund-policy', 'Refund policy'],
        'privacy' => ['/privacy-policy', 'Privacy policy'],
        'terms' => ['/terms-and-conditions', 'Terms and conditions'],
        'contact' => ['/contact-us', 'Contact us'],
    ];

    /** @return array{answer: ?string, link: ?array{label: string, url: string}}|null */
    public function find(string $question, ?Tenant $site, ?string $topic = null): ?array
    {
        $words = $this->words($question);
        $best = null;
        $bestScore = 0.0;
        $chain = $site ? app(TenantService::class)->getAncestorIds($site) : [];
        foreach (array_merge($chain, [null]) as $tid) {
            $items = ContentItem::query()->live()->where('type', 'faq')->where('tenant_id', $tid)->limit(200)->get(['title', 'body']);
            foreach ($items as $i) {
                $q = $this->words((string) $i->title);
                if (! $q) {
                    continue;
                }
                $hit = count(array_intersect($q, $words));
                $score = $hit / max(count($q), 1);
                if ($hit >= 2 && $score > $bestScore && $score >= 0.4) {
                    $best = $i;
                    $bestScore = $score;
                }
            }
            if ($best) {
                break;
            }
        }
        if ($best) {
            return ['answer' => trim(strip_tags((string) $best->body)), 'link' => null];
        }

        $t = mb_strtolower($question);
        $topic ??= match (true) {
            (bool) preg_match('/cancel/u', $t) => 'cancellation',
            (bool) preg_match('/refund|money back/u', $t) => 'refund',
            (bool) preg_match('/privacy|data|personal information/u', $t) => 'privacy',
            (bool) preg_match('/terms|conditions/u', $t) => 'terms',
            (bool) preg_match('/contact|phone number|email address|office|address/u', $t) => 'contact',
            default => null,
        };
        if ($topic && isset(self::POLICY_PAGES[$topic])) {
            [$url, $label] = self::POLICY_PAGES[$topic];

            return ['answer' => null, 'link' => ['label' => $label, 'url' => $url]];
        }

        return null;
    }

    protected function words(string $s): array
    {
        $w = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($w, fn ($x) => mb_strlen($x) > 2 && ! in_array($x, self::STOP, true))));
    }
}
