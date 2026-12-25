<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Browsers send here what the website's Content-Security-Policy (report-only
 * for now, see tools/security-hardening) would have blocked. Written to the
 * security log only (storage/logs/security-*.log), never the database, so a
 * flood of reports cannot fill it. Used to finish the allow-list before the
 * policy is switched from report-only to enforced.
 */
class CspReportController extends Controller
{
    public function store(Request $request)
    {
        $raw = (string) $request->getContent();
        if (strlen($raw) <= 8192) {
            $j = json_decode($raw, true);
            $r = is_array($j) ? ($j['csp-report'] ?? ($j[0]['body'] ?? $j)) : [];
            if (is_array($r)) {
                $pick = fn ($k, $alt = null) => mb_substr((string) ($r[$k] ?? ($alt ? ($r[$alt] ?? '') : '')), 0, 300);
                try {
                    Log::channel(config('logging.channels.security') ? 'security' : config('logging.default'))->info('security.csp_report', [
                        'page' => $pick('document-uri', 'documentURL'),
                        'blocked' => $pick('blocked-uri', 'blockedURL'),
                        'directive' => $pick('effective-directive', 'effectiveDirective'),
                        'source' => $pick('source-file', 'sourceFile'),
                    ]);
                } catch (\Throwable) {
                }
            }
        }

        return response()->noContent();
    }
}
