<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * One list vocabulary for every list screen (admin, partner, agent and
 * customer), so each list answers the same questions the same way:
 *
 *   page, per_page        25 / 50 / 100 or any number up to 500 ("all" = 500)
 *   range | from, to      date window (presets from FiltersByDateRangePreset,
 *                         or YYYY-MM-DD; date_from / date_to also accepted)
 *   status                one value or a comma list; "all" means no filter
 *   user_id               the user who made / owns the record
 *   q | search            free text over the list's own columns
 *
 * Lists that used to return every row still do when no page or per_page is
 * asked for (older screens rely on it), but always say how many rows there
 * are in meta.total. Asking for page/per_page returns one page with
 * meta.total, meta.current_page, meta.last_page and meta.per_page.
 */
trait ListsRecords
{
    use FiltersByDateRangePreset;

    public const LIST_MAX_PER_PAGE = 500;

    protected function listPerPage(Request $request, int $default = 25): int
    {
        $raw = $request->query('per_page', $request->input('per_page'));
        if ($raw === 'all') {
            return self::LIST_MAX_PER_PAGE;
        }
        $n = filter_var($raw, FILTER_VALIDATE_INT);

        return $n === false || $n < 1 ? $default : min($n, self::LIST_MAX_PER_PAGE);
    }

    /** True when the screen asked for one page rather than the whole list. */
    protected function listWantsPage(Request $request): bool
    {
        return $request->filled('per_page') || $request->filled('page');
    }

    /**
     * The date window the screen asked for, or null for "any date".
     *
     * @return array{0: \Illuminate\Support\Carbon, 1: \Illuminate\Support\Carbon}|null
     */
    protected function listDateWindow(Request $request): ?array
    {
        foreach (['from' => 'date_from', 'to' => 'date_to'] as $key => $alias) {
            if (! $request->filled($key) && $request->filled($alias)) {
                $request->query->set($key, $request->query($alias, $request->input($alias)));
            }
        }
        $range = (string) $request->query('range', '');
        if (! $request->filled('from') && ! $request->filled('to') && ($range === '' || $range === 'all')) {
            return null;
        }
        [$from, $to] = $this->resolveDateRangePreset($request, 'custom');

        return [$from, $to];
    }

    /** Free-text search term from q or search ('' when none). */
    protected function listSearchTerm(Request $request): string
    {
        return trim((string) ($request->query('q') ?? $request->query('search') ?? ''));
    }

    /** @return list<string> */
    protected function listStatuses(Request $request): array
    {
        $raw = $request->query('status');
        $values = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map('trim', $values), fn ($v) => $v !== '' && $v !== 'all'));
    }

    /**
     * Apply the shared filters to a query.
     *
     * $options:
     *   date   => column for the date window (default created_at, null = none)
     *   status => column for status (default status, null = none)
     *   user   => column or list of columns for user_id (null = none)
     *   search => list of columns for q / search (null = none)
     *   active => true when status is an is_active flag (active / inactive)
     */
    protected function applyListFilters(BuilderContract $query, Request $request, array $options = []): BuilderContract
    {
        $o = $options + ['date' => 'created_at', 'status' => 'status', 'user' => null, 'search' => null, 'active' => false];

        if ($o['date'] && ($window = $this->listDateWindow($request))) {
            $query->whereBetween($o['date'], $window);
        }

        if ($o['status'] && ($statuses = $this->listStatuses($request))) {
            if ($o['active']) {
                $flags = array_values(array_unique(array_filter(array_map(fn ($s) => match (strtolower($s)) {
                    'active', '1', 'true', 'on' => 1, 'inactive', '0', 'false', 'off', 'paused' => 0, default => null,
                }, $statuses), fn ($v) => $v !== null)));
                $flags ? $query->whereIn($o['status'], $flags) : $query->whereRaw('1 = 0');
            } else {
                $query->whereIn($o['status'], $statuses);
            }
        }

        if ($o['user'] && $request->filled('user_id')) {
            $id = filter_var($request->query('user_id'), FILTER_VALIDATE_INT);
            $cols = (array) $o['user'];
            $id === false
                ? $query->whereRaw('1 = 0')
                : $query->where(function ($w) use ($cols, $id) {
                    foreach ($cols as $i => $c) {
                        $i === 0 ? $w->where($c, $id) : $w->orWhere($c, $id);
                    }
                });
        }

        if ($o['search'] && ($term = $this->listSearchTerm($request)) !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 100)).'%';
            $query->where(function ($w) use ($o, $like) {
                foreach ((array) $o['search'] as $i => $c) {
                    if (str_contains($c, '.')) {
                        [$rel, $col] = explode('.', $c, 2);
                        $i === 0 ? $w->whereHas($rel, fn ($r) => $r->where($col, 'like', $like)) : $w->orWhereHas($rel, fn ($r) => $r->where($col, 'like', $like));
                    } else {
                        $i === 0 ? $w->where($c, 'like', $like) : $w->orWhere($c, 'like', $like);
                    }
                }
            });
        }

        return $query;
    }

    /**
     * Whole list (older screens) or one page, always with meta.total.
     *
     * @param  callable|null  $map  row presenter
     * @param  array  $extra  other top-level keys to keep in the response
     */
    protected function listResponse(BuilderContract $query, Request $request, ?callable $map = null, array $extra = [], int $default = 25)
    {
        if ($this->listWantsPage($request)) {
            $page = $query->paginate($this->listPerPage($request, $default));
            $rows = collect($page->items());

            return $this->listJson($map ? $rows->map($map)->values() : $rows->values(), $extra, [
                'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ]);
        }

        $rows = $query->limit(5000)->get();

        return $this->listJson($map ? $rows->map($map)->values() : $rows->values(), $extra, [
            'total' => $rows->count(), 'current_page' => 1, 'last_page' => 1, 'per_page' => max(1, $rows->count()), 'from' => $rows->isEmpty() ? null : 1, 'to' => $rows->count(),
        ]);
    }

    /**
     * The same filters and paging for rows built in PHP (summaries, merged
     * queues), so those screens page and filter like the rest.
     */
    protected function listCollection(Collection $rows, Request $request, array $options = [], array $extra = [])
    {
        $o = $options + ['date' => 'created_at', 'status' => 'status', 'user' => null, 'search' => null];
        if ($o['date'] && ($window = $this->listDateWindow($request))) {
            [$from, $to] = $window;
            $rows = $rows->filter(function ($r) use ($o, $from, $to) {
                $v = data_get($r, $o['date']);
                if (! $v) {
                    return false;
                }
                $d = \Illuminate\Support\Carbon::parse($v);

                return $d->betweenIncluded($from, $to);
            });
        }
        if ($o['status'] && ($statuses = $this->listStatuses($request))) {
            $rows = $rows->filter(fn ($r) => in_array((string) data_get($r, $o['status']), $statuses, true));
        }
        if ($o['user'] && $request->filled('user_id')) {
            $rows = $rows->filter(fn ($r) => (string) data_get($r, $o['user']) === (string) $request->query('user_id'));
        }
        if ($o['search'] && ($term = mb_strtolower($this->listSearchTerm($request))) !== '') {
            $rows = $rows->filter(function ($r) use ($o, $term) {
                foreach ((array) $o['search'] as $c) {
                    if (str_contains(mb_strtolower((string) data_get($r, $c)), $term)) {
                        return true;
                    }
                }

                return false;
            });
        }
        $rows = $rows->values();
        $total = $rows->count();
        if ($this->listWantsPage($request)) {
            $per = $this->listPerPage($request);
            $last = max(1, (int) ceil($total / $per));
            $page = max(1, min($last, (int) $request->query('page', 1)));
            $slice = $rows->forPage($page, $per)->values();

            return $this->listJson($slice, $extra, [
                'total' => $total, 'current_page' => $page, 'last_page' => $last, 'per_page' => $per,
                'from' => $slice->isEmpty() ? null : ($page - 1) * $per + 1, 'to' => ($page - 1) * $per + $slice->count(),
            ]);
        }

        return $this->listJson($rows, $extra, [
            'total' => $total, 'current_page' => 1, 'last_page' => 1, 'per_page' => max(1, $total), 'from' => $total ? 1 : null, 'to' => $total,
        ]);
    }

    /** data + the screen's extra keys + meta (paging meta merged into any meta the screen already sends). */
    protected function listJson($rows, array $extra, array $meta)
    {
        $extra['meta'] = array_merge($meta, (array) ($extra['meta'] ?? []));

        return response()->json(['data' => $rows] + $extra);
    }
}
