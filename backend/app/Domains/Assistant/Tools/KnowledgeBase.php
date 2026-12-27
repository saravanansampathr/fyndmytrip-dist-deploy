<?php

namespace App\Domains\Assistant\Tools;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Cms\Models\ContentItem;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The facts the assistant may answer from, in this order:
 *  1. the site's own FAQ (Admin settings → Banners, offers & FAQ; a partner's own first),
 *  2. the site's published policy pages (refund, cancellation, terms, privacy...),
 *  3. the built-in answers in resources/assistant/faq.json (how the product works).
 *
 * search() returns the passages that best match a question. Without an AI the
 * best built-in or site FAQ answer is shown as it is; with an AI the passages
 * are handed to it as the only facts it may state about the company.
 */
class KnowledgeBase
{
    private const STOP = ['the', 'a', 'an', 'is', 'are', 'was', 'what', 'how', 'do', 'does', 'did', 'can', 'could', 'i', 'my', 'me', 'you', 'your',
        'to', 'for', 'of', 'in', 'on', 'at', 'it', 'and', 'or', 'we', 'be', 'with', 'there', 'any', 'will', 'should', 'please', 'pls', 'hi', 'hello',
        'want', 'need', 'tell', 'about', 'from', 'this', 'that', 'get', 'have', 'has', 'when', 'where', 'which', 'why', 'who', 'much', 'many', 'if',
        'not', 'no', 'yes', 'ok', 'kya', 'hai', 'ka', 'ki', 'ke', 'mein', 'se', 'ko'];

    /** Same idea, different words: both sides are reduced to the first word. */
    private const SAME = [
        'ticket' => ['tickets', 'eticket', 'e-ticket', 'tkt', 'voucher', 'vouchers'],
        'refund' => ['refunds', 'refunded', 'money back', 'paisa wapas'],
        'cancel' => ['cancellation', 'cancelled', 'canceled', 'cancelling', 'cancle'],
        'change' => ['reschedule', 'modify', 'modification', 'postpone', 'prepone', 'amend'],
        'baggage' => ['luggage', 'bags', 'bag', 'kg'],
        'child' => ['children', 'kid', 'kids', 'baby', 'infant', 'infants', 'toddler'],
        'download' => ['print', 'pdf', 'copy'],
        'booking' => ['bookings', 'booked', 'book', 'reservation', 'trip', 'trips'],
        'price' => ['fare', 'fares', 'cost', 'rate', 'rates', 'amount', 'charge', 'charges', 'fee', 'fees'],
        'login' => ['signin', 'sign', 'password', 'otp', 'account', 'register', 'signup'],
        'contact' => ['call', 'phone', 'number', 'email', 'helpline', 'care', 'support'],
        'coupon' => ['promo', 'voucher code', 'offer', 'offers', 'discount', 'code'],
        'hotel' => ['hotels', 'room', 'rooms', 'stay', 'resort'],
        'flight' => ['flights', 'plane', 'airline', 'airlines', 'fly'],
        'passport' => ['passports'],
        'traveller' => ['travellers', 'traveler', 'travelers', 'passenger', 'passengers', 'pax', 'people', 'persons', 'person', 'members'],
        'visa' => ['visas', 'evisa'],
        'documents' => ['document', 'papers', 'paper', 'docs', 'paperwork', 'checklist'],
        'bot' => ['robot', 'machine', 'chatbot', 'ai', 'human', 'person'],
        'return' => ['round', 'back'],
    ];

    /** Built-in answers, read once per request. */
    protected ?array $builtIn = null;

    /**
     * Best passages for a question, best first.
     *
     * @return array<int, array{source: string, title: string, text: string, link: ?array{label: string, url: string}, score: float}>
     */
    public function search(string $question, ?Tenant $site, int $limit = 4): array
    {
        $q = $this->terms($question);
        if (! $q) {
            return [];
        }
        $hits = [];
        foreach ($this->passages($site) as $p) {
            $score = $this->score($q, $p);
            if ($score > 0) {
                $hits[] = $p + ['score' => round($score, 3)];
            }
        }
        usort($hits, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($hits, 0, $limit);
    }

    /** A ready answer good enough to show without an AI (site FAQ or built-in), or null. */
    public function answer(string $question, ?Tenant $site): ?array
    {
        foreach ($this->search($question, $site, 2) as $hit) {
            if (in_array($hit['source'], ['faq', 'builtin'], true) && $hit['score'] >= 0.5) {
                return $hit;
            }
        }

        return null;
    }

    /** Every passage for a site: its FAQ, its published pages (cut by heading), then built-in answers. */
    public function passages(?Tenant $site): array
    {
        $key = 'assistant:kb:'.Cache::get('assistant:kb:ver', 1).':'.($site?->id ?? 0);
        $site_ = $site;

        $own = Cache::remember($key, 300, function () use ($site_) {
            $out = [];
            $chain = $site_ ? app(TenantService::class)->getAncestorIds($site_) : [];
            try {
                foreach (array_merge($chain, [null]) as $tid) {
                    foreach (ContentItem::query()->live()->where('type', 'faq')->where('tenant_id', $tid)->limit(300)->get(['title', 'body']) as $i) {
                        $out[] = ['source' => 'faq', 'title' => trim((string) $i->title), 'questions' => [trim((string) $i->title)],
                            'text' => $this->plain((string) $i->body), 'link' => null];
                    }
                }
                $pages = CmsPage::query()->where('is_published', true)
                    ->where(fn ($q) => $q->whereIn('tenant_id', array_filter(array_merge([$site_?->id], $chain)))->orWhereNull('tenant_id'))
                    ->orderByDesc('tenant_id')->get(['slug', 'title', 'body']);
                $seen = [];
                foreach ($pages as $p) {
                    if (isset($seen[$p->slug])) {
                        continue; // a partner's own page replaces the platform's
                    }
                    $seen[$p->slug] = true;
                    foreach ($this->sections((string) $p->body) as [$heading, $text]) {
                        $out[] = ['source' => 'page', 'title' => trim($p->title.($heading ? ': '.$heading : '')), 'questions' => [$p->title.' '.$heading],
                            'text' => $text, 'link' => ['label' => (string) $p->title, 'url' => '/'.$p->slug]];
                    }
                }
            } catch (Throwable) {
                // Tables missing in a fresh install: built-in answers still work.
            }

            return $out;
        });

        return array_merge($own, $this->builtIn());
    }

    /** Call after an FAQ answer is added or changed, so the next question sees it. */
    public static function refresh(): void
    {
        Cache::forever('assistant:kb:ver', (int) Cache::get('assistant:kb:ver', 1) + 1);
    }

    protected function builtIn(): array
    {
        if ($this->builtIn !== null) {
            return $this->builtIn;
        }
        $json = json_decode((string) @file_get_contents(resource_path('assistant/faq.json')), true);
        $this->builtIn = [];
        foreach ((array) ($json['entries'] ?? []) as $e) {
            $this->builtIn[] = ['source' => 'builtin', 'id' => $e['id'], 'title' => $e['q'][0] ?? $e['id'], 'questions' => (array) $e['q'],
                'text' => (string) $e['a'], 'link' => $e['link'] ?? null];
        }

        return $this->builtIn;
    }

    /**
     * How well a passage fits: the share of the question's words found in the
     * best-matching way of asking it, plus a little for words in the answer.
     */
    protected function score(array $q, array $p): float
    {
        $best = 0.0;
        foreach ($p['questions'] as $ask) {
            $a = $this->terms($ask);
            if (! $a) {
                continue;
            }
            $hit = count(array_intersect($q, $a));
            if ($hit === 0) {
                continue;
            }
            // Both directions: most of the question is covered, and most of the way of asking matched.
            $s = 0.6 * ($hit / count($q)) + 0.4 * ($hit / count($a));
            $best = max($best, $s);
        }
        $body = $this->terms(mb_substr($p['text'], 0, 1200));
        $inBody = $body ? count(array_intersect($q, $body)) / count($q) : 0;

        return $best > 0 ? $best + 0.15 * $inBody : 0.35 * $inBody * ($p['source'] === 'page' ? 1 : 0.6);
    }

    /** Lower-case words without stop words, with same-meaning words merged. */
    public function terms(string $s): array
    {
        $s = mb_strtolower($s);
        foreach (self::SAME as $main => $alts) {
            foreach ($alts as $alt) {
                if (str_contains($alt, ' ')) {
                    $s = str_replace($alt, $main, $s);
                }
            }
        }
        $w = preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ($w as $x) {
            if (mb_strlen($x) < 2 || in_array($x, self::STOP, true)) {
                continue;
            }
            foreach (self::SAME as $main => $alts) {
                if (in_array($x, $alts, true)) {
                    $x = $main;
                    break;
                }
            }
            $out[] = $x;
        }

        return array_values(array_unique($out));
    }

    /** A page body cut into [heading, plain text] parts, at h2/h3 headings. */
    protected function sections(string $html): array
    {
        $parts = preg_split('~<h[23][^>]*>(.*?)</h[23]>~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = [];
        $intro = $this->plain($parts[0] ?? '');
        if ($intro !== '') {
            $out[] = ['', $intro];
        }
        for ($i = 1; $i < count($parts); $i += 2) {
            $text = $this->plain($parts[$i + 1] ?? '');
            if ($text !== '') {
                $out[] = [$this->plain($parts[$i]), $text];
            }
        }

        return $out;
    }

    protected function plain(string $html): string
    {
        $t = preg_replace('~<(br|/p|/li|/h\d)[^>]*>~i', "\n", $html) ?? $html;
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace("/[ \t]+/", ' ', $t) ?? $t;
        $t = preg_replace("/\n\s*\n+/", "\n", $t) ?? $t;

        return trim(mb_substr($t, 0, 1500));
    }
}
