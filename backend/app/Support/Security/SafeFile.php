<?php

namespace App\Support\Security;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Serving a stored upload back to a browser.
 *
 * The Content-Type comes from the file's bytes (not from what the uploader's
 * browser claimed when it was saved). Only pictures and PDFs are shown in the
 * browser; anything else is downloaded. Every answer carries a sandbox CSP and
 * nosniff, so even a file that slipped past the upload checks cannot run
 * script on our address.
 */
class SafeFile
{
    public static function response(string $absolutePath, ?string $downloadName = null, bool $public = false): BinaryFileResponse
    {
        $type = UploadGuard::sniff($absolutePath);
        $inline = $type !== null && in_array($type, UploadGuard::INLINE_SAFE, true);
        $res = response()->file($absolutePath, [
            'Content-Type' => $inline ? $type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            // Browsers' PDF viewers refuse to open under a sandbox policy, so
            // PDFs get "nothing may load"; pictures and downloads are sandboxed.
            'Content-Security-Policy' => $type === 'application/pdf' ? "default-src 'none'; object-src 'self'; frame-ancestors 'self'" : "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => $public ? 'public, max-age=86400' : 'private, no-store',
            'Cross-Origin-Resource-Policy' => $public ? 'cross-origin' : 'same-site',
        ]);
        $name = $downloadName ?: basename($absolutePath);
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';
        $res->headers->set('Content-Disposition', HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $ascii));

        return $res;
    }
}
