<?php

namespace App\Domains\Reporting\Services;

use App\Domains\Reporting\Models\ReportDownload;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The download centre (gaps-3, TripJack's "Download centre"): a login asks for a
 * report, gets a reference (DL + date + number), and finds it again later with its
 * status and file. Each kind is made by the same API answer the page already uses
 * (its CSV form), as the login that asked, so nobody downloads more than they may see.
 * Files are kept 30 days.
 */
class DownloadCentreService
{
    /** kind => [label, controller, method, staff only] */
    public const KINDS = [
        'bookings' => ['Bookings (Manage bookings filters)', \App\Http\Controllers\Api\Bookings\BookingFinderController::class, 'exportRows', false],
        'credit_bills' => ['Credit bills with ageing', \App\Http\Controllers\Api\PartnerFinance\CreditBillController::class, 'index', false],
        'gst_claims' => ['GST on commission', \App\Http\Controllers\Api\PartnerFinance\CommissionGstClaimController::class, 'index', false],
        'tds_quarter' => ['TDS on commission (one quarter)', \App\Http\Controllers\Api\PartnerFinance\TdsCentreController::class, 'index', false],
        'credit_ageing' => ['Credit ageing, every partner', \App\Http\Controllers\Api\PartnerFinance\CreditBillController::class, 'overview', true],
        'profit' => ['Profit', \App\Http\Controllers\Api\BusinessReportsController::class, 'profit', false],
        'sales' => ['Sales', \App\Http\Controllers\Api\BusinessReportsController::class, 'sales', false],
        'cancellations' => ['Cancellations and refunds', \App\Http\Controllers\Api\BusinessReportsController::class, 'cancellations', false],
        'gstr1' => ['GSTR-1', \App\Http\Controllers\Api\BusinessReportsController::class, 'gstr1', true],
        'tcs' => ['TCS', \App\Http\Controllers\Api\BusinessReportsController::class, 'tcs', true],
        'tds' => ['TDS on commission, every partner', \App\Http\Controllers\Api\BusinessReportsController::class, 'tds', true],
    ];

    public function create(User $user, string $kind, array $params): ReportDownload
    {
        abort_unless(isset(self::KINDS[$kind]), 422, 'Unknown report.');
        [$label, $class, $method, $staffOnly] = self::KINDS[$kind];
        abort_if($staffOnly && ! $user->isPlatformStaff(), 403, 'This report is for FyndMyTrip staff.');
        $params = array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $params), fn ($v) => $v !== null && $v !== '');
        unset($params['format'], $params['page'], $params['per_page']);

        $d = ReportDownload::query()->create(['reference' => $this->reference(), 'user_id' => $user->id, 'tenant_id' => $user->tenant_id,
            'kind' => $kind, 'params' => $params, 'status' => 'ready']);
        try {
            $sub = Request::create('/', 'GET', $params + ['format' => 'csv']);
            $sub->setUserResolver(fn () => $user);
            $result = app($class)->{$method}($sub);
            if ($result instanceof \Illuminate\Support\Collection) {
                $csv = $this->csv($result);
                $rows = $result->count();
            } else {
                abort_unless($result instanceof \Symfony\Component\HttpFoundation\Response && $result->getStatusCode() === 200, 422, 'The report could not be made.');
                $csv = (string) $result->getContent();
                if (! str_contains((string) $result->headers->get('Content-Type'), 'csv')) {
                    $csv = $this->csv(collect(json_decode($csv, true)['data'] ?? []));
                }
                $rows = max(0, substr_count(rtrim($csv, "\n"), "\n"));
            }
            $name = Str::slug($label).'-'.now()->format('Ymd-His').'.csv';
            $path = "downloads/{$user->id}/{$d->reference}.csv";
            Storage::disk('local')->put($path, $csv);
            $d->update(['rows' => $rows, 'file_path' => $path, 'filename' => $name]);
        } catch (HttpExceptionInterface $e) {
            $d->update(['status' => 'failed', 'error' => mb_substr($e->getMessage() ?: 'Not allowed.', 0, 255)]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $d->update(['status' => 'failed', 'error' => mb_substr(collect($e->errors())->flatten()->first() ?? 'Check the filters.', 0, 255)]);
        } catch (Throwable $e) {
            report($e);
            $d->update(['status' => 'failed', 'error' => 'The report could not be made. Try again or narrow the dates.']);
        }

        return $d->fresh();
    }

    public function prune(): int
    {
        $n = 0;
        ReportDownload::query()->where('created_at', '<', now()->subDays(30))->orderBy('id')->each(function (ReportDownload $d) use (&$n) {
            if ($d->file_path) {
                Storage::disk('local')->delete($d->file_path);
            }
            $d->delete();
            $n++;
        });

        return $n;
    }

    protected function reference(): string
    {
        $day = now()->format('ymd');
        $n = ReportDownload::query()->where('reference', 'like', "DL{$day}%")->count() + 1;
        do {
            $ref = sprintf('DL%s%04d', $day, $n++);
        } while (ReportDownload::query()->where('reference', $ref)->exists());

        return $ref;
    }

    protected function csv(\Illuminate\Support\Collection $rows): string
    {
        $out = fopen('php://temp', 'r+');
        $first = $rows->first();
        if ($first) {
            \App\Support\Security\CsvSafe::put($out, array_map(fn ($k) => ucfirst(str_replace('_', ' ', (string) $k)), array_keys((array) $first)));
            foreach ($rows as $r) {
                \App\Support\Security\CsvSafe::put($out, array_map(fn ($v) => is_bool($v) ? ($v ? 'yes' : 'no') : (is_array($v) ? json_encode($v) : $v), array_values((array) $r)));
            }
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
