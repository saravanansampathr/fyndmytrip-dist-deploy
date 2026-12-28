<?php

namespace App\Support\Security;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * One gate for every file people upload (KYC documents, payment receipts,
 * banners, staff photos, app icons...).
 *
 *  - The type is taken from the file's bytes, never its name or the browser.
 *  - Pictures are redrawn into a fresh JPEG/PNG/WEBP: anything hidden in the
 *    original (script, a PHP "polyglot", EXIF/GPS location) is dropped, and
 *    pixel bombs (huge dimensions in a small file) are refused.
 *  - PDFs that carry scripts, launch actions or attached files are refused.
 *  - If the host has ClamAV, every file is virus-scanned too.
 *
 * Use rule() in validation and clean() before storing:
 *   'file' => ['required', 'file', 'max:5120', UploadGuard::rule(UploadGuard::DOCUMENTS)],
 *   $file = UploadGuard::clean($request->file('file'));
 */
class UploadGuard
{
    public const IMAGES = ['image/jpeg', 'image/png', 'image/webp'];

    public const IMAGES_GIF = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public const DOCUMENTS = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** Types that are safe for a browser to show inline (never HTML, SVG or XML). */
    public const INLINE_SAFE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

    public const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf',
    ];

    /** The file's real type from its first bytes. */
    public static function sniff(string $path): ?string
    {
        return self::sniffBytes((string) @file_get_contents($path, false, null, 0, 16));
    }

    /** The type from the first bytes of a file already in memory. */
    public static function sniffBytes(string $head): ?string
    {
        $head = substr($head, 0, 16);
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with(ltrim($head), '%PDF-')) {
            return 'application/pdf';
        }

        return null;
    }

    /** Validation rule: the file must really be one of $allowed and pass every check. */
    public static function rule(array $allowed = self::DOCUMENTS): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($allowed) {
            if (! $value instanceof UploadedFile || ! $value->isValid()) {
                return; // the 'file' rule reports this
            }
            if ($problem = self::problem($value->getRealPath(), $allowed)) {
                $fail($problem);
            }
        };
    }

    /** Why this file is refused, or null when it is fine. */
    public static function problem(string $path, array $allowed = self::DOCUMENTS): ?string
    {
        $type = self::sniff($path);
        if ($type === null || ! in_array($type, $allowed, true)) {
            $names = implode(', ', array_unique(array_map(fn ($t) => strtoupper(self::EXTENSIONS[$t] ?? $t), $allowed)));

            return "This file type is not accepted. Upload {$names} only.";
        }

        if (str_starts_with($type, 'image/')) {
            $info = @getimagesize($path);
            if (! $info || $info[0] < 1 || $info[1] < 1) {
                return 'This picture could not be read. Save it again as JPG or PNG and upload it.';
            }
            if ($info[0] * $info[1] > (int) config('security.uploads.max_pixels', 40_000_000)) {
                return 'This picture is too large. Make it smaller than 40 megapixels.';
            }
        }

        if ($type === 'application/pdf' && self::pdfHasActiveContent($path)) {
            return 'This PDF contains scripts or attached files, which we do not accept. Print it to a new PDF (or scan it) and upload that.';
        }

        if (! self::virusScanOk($path)) {
            return 'This file did not pass our virus check.';
        }

        return null;
    }

    /** PDFs that run code when opened: JavaScript, launch actions, embedded files, rich media. */
    public static function pdfHasActiveContent(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (! $fh) {
            return true;
        }
        $tail = '';
        $found = false;
        while (! feof($fh)) {
            $chunk = $tail.fread($fh, 1 << 20);
            if (preg_match('~/(JavaScript|Launch|EmbeddedFiles?|RichMedia)\b|/JS\s*(\(|<|\d+\s+\d+\s+R)~', $chunk)) {
                $found = true;
                break;
            }
            $tail = substr($chunk, -64);
        }
        fclose($fh);

        return $found;
    }

    /** ClamAV when configured. True = clean (or no scanner set up). */
    public static function virusScanOk(string $path): bool
    {
        $bin = trim((string) config('security.uploads.virus_scanner', ''));
        if ($bin === '') {
            return true;
        }
        try {
            $p = new Process([$bin, '--no-summary', '--stdout', $path]);
            $p->setTimeout(60);
            $p->run();
            if ($p->getExitCode() === 0) {
                return true;
            }
            if ($p->getExitCode() === 1) {
                SecurityEvents::record('upload_virus_found', ['scanner' => basename($bin), 'output' => mb_substr(trim($p->getOutput()), 0, 300)]);

                return false;
            }
            Log::warning('Upload virus scanner could not run', ['exit' => $p->getExitCode(), 'error' => mb_substr($p->getErrorOutput(), 0, 300)]);
        } catch (\Throwable $e) {
            Log::warning('Upload virus scanner could not run', ['error' => $e->getMessage()]);
        }

        return ! config('security.uploads.scan_fail_closed', true);
    }

    /**
     * The file to store: pictures redrawn (no hidden data, no EXIF/GPS),
     * anything else unchanged. Call after validation with rule().
     */
    public static function clean(UploadedFile $file): UploadedFile
    {
        $type = self::sniff($file->getRealPath());
        if (! in_array($type, self::IMAGES, true) || ! function_exists('imagecreatefromstring')) {
            return $file;
        }
        $img = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $img) {
            abort(422, 'This picture could not be read. Save it again as JPG or PNG and upload it.');
        }
        $img = self::applyExifOrientation($img, $file->getRealPath(), $type);
        $out = tempnam(sys_get_temp_dir(), 'fmt-up-');
        $ok = match ($type) {
            'image/png' => (function () use ($img, $out, $file) {
                // Keep transparency only when the original had it (app icons must not gain an alpha channel).
                $colourType = ord((string) substr((string) file_get_contents($file->getRealPath(), false, null, 25, 1), 0, 1));
                $hasAlpha = in_array($colourType, [4, 6], true) || str_contains((string) file_get_contents($file->getRealPath(), false, null, 0, 4096), 'tRNS');
                imagealphablending($img, ! $hasAlpha);
                imagesavealpha($img, $hasAlpha);

                return imagepng($img, $out, 6);
            })(),
            'image/webp' => function_exists('imagewebp') ? imagewebp($img, $out, 85) : imagejpeg($img, $out, 88),
            default => imagejpeg($img, $out, 88),
        };
        imagedestroy($img);
        if (! $ok) {
            abort(422, 'This picture could not be processed. Try another JPG or PNG.');
        }
        $ext = self::EXTENSIONS[self::sniff($out) ?? 'image/jpeg'] ?? 'jpg';
        $name = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) ?: 'upload';
        register_shutdown_function(fn () => @unlink($out));

        return new UploadedFile($out, $name.'.'.$ext, self::sniff($out), null, true);
    }

    /** Phone photos are often stored sideways with a rotate flag; redrawing drops the flag, so turn the pixels. */
    protected static function applyExifOrientation(\GdImage $img, string $path, string $type): \GdImage
    {
        if ($type !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $img;
        }
        $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $angle = match ($o) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };

        return $angle ? (imagerotate($img, $angle, 0) ?: $img) : $img;
    }

    /** Extension for storing, from the bytes. */
    public static function extensionFor(string $path): string
    {
        return self::EXTENSIONS[self::sniff($path) ?? ''] ?? 'bin';
    }
}
