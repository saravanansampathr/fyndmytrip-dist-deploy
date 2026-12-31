<?php

namespace App\Http\Controllers\Api\Bookings;

use App\Domains\Reporting\Models\SavedFilter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A login's own saved filters on a list page (gaps-3). Only its own, at most 30 per page.
 *   GET /saved-filters?screen=booking-finder     POST /saved-filters {screen, name, filters}
 *   ("screen", not "page": every list request's ?page= is read as a page number.)     DELETE /saved-filters/{id}
 */
class SavedFilterController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['screen' => ['required', Rule::in(SavedFilter::PAGES)]]);

        return response()->json(['data' => SavedFilter::query()->where('user_id', $request->user()->id)->where('page', $data['screen'])
            ->orderBy('name')->get(['id', 'name', 'filters'])]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'screen' => ['required', Rule::in(SavedFilter::PAGES)],
            'name' => ['required', 'string', 'max:60'],
            'filters' => ['required', 'array', 'max:20'],
            'filters.*' => ['nullable', 'string', 'max:200'],
        ]);
        abort_if(SavedFilter::query()->where('user_id', $user->id)->where('page', $data['screen'])->where('name', '!=', $data['name'])->count() >= 30, 422, 'You can keep up to 30 saved filters here. Delete one first.');
        $f = SavedFilter::query()->updateOrCreate(['user_id' => $user->id, 'page' => $data['screen'], 'name' => trim($data['name'])],
            ['filters' => array_filter($data['filters'], fn ($v) => $v !== null && $v !== '')]);

        return response()->json(['message' => 'Filter saved.', 'data' => ['id' => $f->id, 'name' => $f->name, 'filters' => $f->filters]], 201);
    }

    public function destroy(Request $request, int $filter)
    {
        SavedFilter::query()->where('user_id', $request->user()->id)->whereKey($filter)->delete();

        return response()->json(['message' => 'Deleted.']);
    }
}
