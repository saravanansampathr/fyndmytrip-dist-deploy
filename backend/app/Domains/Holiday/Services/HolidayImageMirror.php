<?php

namespace App\Domains\Holiday\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps our own copy of a supplier's package photos, so pages load them from
 * our server rather than the supplier's (no supplier address in our pages,
 * and nothing breaks if the supplier renames a file). Files live on the
 * public disk under holiday-media/{supplier}/, named by a hash of the source
 * address, so a photo is only downloaded once.
 */
class HolidayImageMirror
{
    public const DIR = 'holiday-media';

    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Widest photo we keep; bigger ones are scaled down (pages never show more). */
    public const MAX_WIDTH = 1600;

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Path on the public disk for a source address (any extension we know). */
    public function existing(string $supplier, string $url): ?string
    {
        $base = $this->base($supplier, $url);
        foreach (array_unique(self::TYPES) as $ext) {
            if (Storage::disk('public')->exists("{$base}.{$ext}")) {
                return "{$base}.{$ext}";
            }
        }

        return null;
    }

    /**
     * Our public address for the photo, downloading it first if needed.
     * Null when the source can't be fetched or isn't a usable image.
     */
    public function mirror(string $supplier, string $url): ?string
    {
        $path = $this->existing($supplier, $url);
        if (! $path) {
            // Download to a temp file and stop early when a file is too big,
            // so one huge source photo can't exhaust memory.
            $tmp = tempnam(sys_get_temp_dir(), 'hm');
            try {
                $res = Http::timeout(40)->withHeaders(['User-Agent' => 'FyndMyTrip catalog sync'])->withOptions([
                    'sink' => $tmp,
                    'on_headers' => function ($r) {
                        if ((int) $r->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                            throw new \RuntimeException('too big');
                        }
                    },
                    'progress' => function ($total, $done) {
                        if ($done > self::MAX_BYTES) {
                            throw new \RuntimeException('too big');
                        }
                    },
                ])->get($url);
                $size = (int) @filesize($tmp);
                $body = $res->successful() && $size >= 2048 && $size <= self::MAX_BYTES ? (string) file_get_contents($tmp) : '';
            } catch (\Throwable) {
                return null;
            } finally {
                @unlink($tmp);
            }
            // Go by the file itself: some supplier storage sends photos as
            // application/octet-stream.
            $info = $body !== '' ? @getimagesizefromstring($body) : false;
            $type = $info['mime'] ?? '';
            if (! isset(self::TYPES[$type])) {
                return null;
            }
            $path = $this->base($supplier, $url).'.'.self::TYPES[$type];
            Storage::disk('public')->put($path, self::shrink($body, $type));
        }

        return Storage::disk('public')->url($path);
    }

    private function base(string $supplier, string $url): string
    {
        return self::DIR.'/'.self::folder($supplier).'/'.substr(hash('sha256', $url), 0, 32);
    }

    /** Folder for a supplier's photos: a short code, so addresses don't name the supplier. */
    public static function folder(string $supplier): string
    {
        return 's'.substr(hash('sha256', 'holiday-media:'.strtolower(trim($supplier))), 0, 8);
    }

    /**
     * Scale a photo down to MAX_WIDTH and re-save it at good web quality, so
     * pages load fast. Returns the original bytes when it is already small,
     * when GD is missing, or when the result would not be smaller.
     */
    public static function shrink(string $body, string $type): string
    {
        if (! function_exists('imagecreatefromstring') || strlen($body) < 300 * 1024) {
            return $body;
        }
        $img = @imagecreatefromstring($body);
        if (! $img) {
            return $body;
        }
        $w = imagesx($img);
        if ($w > self::MAX_WIDTH) {
            $scaled = imagescale($img, self::MAX_WIDTH);
            imagedestroy($img);
            if (! $scaled) {
                return $body;
            }
            $img = $scaled;
        }
        ob_start();
        $ok = match ($type) {
            'image/png' => imagepng($img, null, 8),
            'image/webp' => function_exists('imagewebp') && imagewebp($img, null, 80),
            default => imagejpeg($img, null, 82),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);

        return $ok && $out !== '' && strlen($out) < strlen($body) ? $out : $body;
    }
}
