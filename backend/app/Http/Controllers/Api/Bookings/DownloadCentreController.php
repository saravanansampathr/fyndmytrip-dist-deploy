<?php

namespace App\Http\Controllers\Api\Bookings;

use App\Domains\Reporting\Models\ReportDownload;
use App\Domains\Reporting\Services\DownloadCentreService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Download centre, page /download-centre (gaps-3). Every login sees only what it asked for.
 *   GET  /downloads                  history, newest first, with status, rows and reference
 *   GET  /downloads/kinds            what this login may ask for
 *   POST /downloads {kind, params}   make one now
 *   GET  /downloads/{id}/file        the CSV
 */
class DownloadCentreController extends Controller
{
    public function __construct(protected DownloadCentreService $centre) {}

    public function index(Request $request)
    {
        $rows = ReportDownload::query()->where('user_id', $request->user()->id)->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (ReportDownload $d) => $this->view($d))]);
    }

    public function kinds(Request $request)
    {
        $staff = $request->user()->isPlatformStaff();

        return response()->json(['data' => collect(DownloadCentreService::KINDS)->filter(fn ($k) => $staff || ! $k[3])
            ->map(fn ($k, $key) => ['kind' => $key, 'label' => $k[0]])->values()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['kind' => ['required', 'string', 'max:40'], 'params' => ['nullable', 'array', 'max:20']]);
        $d = $this->centre->create($request->user(), $data['kind'], (array) ($data['params'] ?? []));

        return response()->json(['message' => $d->status === 'ready' ? "Ready: {$d->reference} ({$d->rows} rows)." : "{$d->reference} could not be made: {$d->error}",
            'data' => $this->view($d)], $d->status === 'ready' ? 201 : 422);
    }

    public function file(Request $request, int $download)
    {
        $d = ReportDownload::query()->where('user_id', $request->user()->id)->findOrFail($download);
        abort_unless($d->status === 'ready' && $d->file_path && Storage::disk('local')->exists($d->file_path), 404, 'This file is no longer kept.');
        $d->forceFill(['downloaded_at' => $d->downloaded_at ?? now()])->save();

        return Storage::disk('local')->download($d->file_path, $d->filename ?: $d->reference.'.csv', ['Content-Type' => 'text/csv']);
    }

    protected function view(ReportDownload $d): array
    {
        return ['id' => $d->id, 'reference' => $d->reference, 'kind' => $d->kind, 'label' => DownloadCentreService::KINDS[$d->kind][0] ?? $d->kind,
            'params' => $d->params, 'status' => $d->status, 'rows' => $d->rows, 'error' => $d->error, 'filename' => $d->filename,
            'requested_at' => $d->created_at?->toIso8601String(), 'downloaded_at' => $d->downloaded_at?->toIso8601String()];
    }
}
