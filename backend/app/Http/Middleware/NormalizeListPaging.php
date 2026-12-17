<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Every list's page and per_page are cleaned before any controller sees them:
 * per_page is 1..500 ("all" = 500, junk or 0/negative = 25) and page is a
 * whole number from 1. Without this a negative per_page was a server error
 * and per_page=100000 loaded a whole table into one response.
 */
class NormalizeListPaging
{
    public const MAX_PER_PAGE = 500;

    public function handle(Request $request, Closure $next)
    {
        foreach ([$request->query, $request->request] as $bag) {
            if ($bag->has('per_page')) {
                $raw = $bag->get('per_page');
                $n = $raw === 'all' ? self::MAX_PER_PAGE : filter_var($raw, FILTER_VALIDATE_INT);
                $bag->set('per_page', $n === false || $n < 1 ? 25 : min($n, self::MAX_PER_PAGE));
            }
            if ($bag->has('page')) {
                $p = filter_var($bag->get('page'), FILTER_VALIDATE_INT);
                $bag->set('page', $p === false || $p < 1 ? 1 : min($p, 1000000));
            }
        }

        return $next($request);
    }
}
