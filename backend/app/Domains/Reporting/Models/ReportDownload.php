<?php

namespace App\Domains\Reporting\Models;

use Illuminate\Database\Eloquent\Model;

/** One file asked for in the download centre (gaps-3). See DownloadCentreService. */
class ReportDownload extends Model
{
    protected $fillable = ['reference', 'user_id', 'tenant_id', 'kind', 'params', 'status', 'rows', 'file_path', 'filename', 'error', 'downloaded_at'];

    protected $casts = ['params' => 'array', 'downloaded_at' => 'datetime'];
}
