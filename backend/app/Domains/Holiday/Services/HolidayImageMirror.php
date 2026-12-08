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

    /** Widest photo we keep; bigger ones are scaled down (sharp on large and retina screens). */
    public const MAX_WIDTH = 2048;

    /** Width of the smaller copy that cards and thumbnails load (sharp at 2x on a 400px card). */
    public const CARD_WIDTH = 800;

    /** JPEG quality for photos we re-save. */
    public const QUALITY = 86;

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

    /** Our public address for a source photo already copied, or null (never downloads). */
    public function existingUrl(string $supplier, string $url): ?string
    {
        $path = $this->existing($supplier, $url);

        return $path ? Storage::disk('public')->url($path) : null;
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
                // A descriptive agent with a contact address, as Wikimedia asks
                // (it rate-limits generic ones); a "slow down" answer is retried.
                $res = Http::timeout(40)->withHeaders(['User-Agent' => 'FyndMyTrip catalog sync (https://fyndmytrip.com)'])
                    ->retry(3, fn ($attempt) => 4000 * $attempt, fn ($e) => $e instanceof \Illuminate\Http\Client\RequestException && $e->response->status() === 429, throw: false)
                    ->withOptions([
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
        $this->ensureCardCopy($path);

        return Storage::disk('public')->url($path);
    }

    /** Public-disk path of one of our photo addresses, or null when it isn't ours. */
    public static function pathFor(string $url): ?string
    {
        $at = strpos($url, '/storage/'.self::DIR.'/');
        if ($at === false) {
            return null;
        }
        $path = rawurldecode(substr($url, $at + strlen('/storage/')));

        return str_contains($path, '..') ? null : strtok($path, '?');
    }

    /** Width and height of one of our stored photos, or null. */
    public function size(string $url): ?array
    {
        $path = self::pathFor($url);
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }
        $info = @getimagesize(Storage::disk('public')->path($path));

        return $info ? [(int) $info[0], (int) $info[1]] : null;
    }

    /** "x.jpg" -> "x-w800.jpg": the card-size copy next to a photo. */
    public static function cardPath(string $path): string
    {
        return (string) preg_replace('/\.(jpg|png|webp)$/', '-w'.self::CARD_WIDTH.'.$1', $path);
    }

    /**
     * Make the card-size copy of a stored photo if it is missing. Pages ask
     * for it on cards and thumbnails (and fall back to the full photo).
     */
    public function ensureCardCopy(string $pathOrUrl): bool
    {
        $path = str_contains($pathOrUrl, '://') || str_starts_with($pathOrUrl, '/') ? self::pathFor($pathOrUrl) : $pathOrUrl;
        if (! $path || str_contains($path, '-w'.self::CARD_WIDTH.'.')) {
            return false;
        }
        $disk = Storage::disk('public');
        $card = self::cardPath($path);
        if ($card === $path || $disk->exists($card)) {
            return $disk->exists($card);
        }
        if (! $disk->exists($path) || ! function_exists('imagecreatefromstring')) {
            return false;
        }
        $body = (string) $disk->get($path);
        $info = @getimagesizefromstring($body);
        $img = $info ? @imagecreatefromstring($body) : false;
        if (! $img) {
            return false;
        }
        if (imagesx($img) > self::CARD_WIDTH) {
            $scaled = imagescale($img, self::CARD_WIDTH, -1, IMG_BICUBIC);
            imagedestroy($img);
            if (! $scaled) {
                return false;
            }
            $img = $scaled;
        }
        ob_start();
        $ok = match ($info['mime']) {
            'image/png' => imagepng($img, null, 8),
            'image/webp' => function_exists('imagewebp') && imagewebp($img, null, 82),
            default => imageinterlace($img, true) !== null && imagejpeg($img, null, 82),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);
        if (! $ok || $out === '') {
            return false;
        }
        $disk->put($card, $out);

        return true;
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
        if (! function_exists('imagecreatefromstring')) {
            return $body;
        }
        $img = @imagecreatefromstring($body);
        if (! $img) {
            return $body;
        }
        $w = imagesx($img);
        if ($w > self::MAX_WIDTH) {
            $scaled = imagescale($img, self::MAX_WIDTH, -1, IMG_BICUBIC);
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
            default => imageinterlace($img, true) !== null && imagejpeg($img, null, self::QUALITY),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);

        // A photo we had to scale down always uses the scaled copy.
        if (! $ok || $out === '') {
            return $body;
        }

        return $w > self::MAX_WIDTH || strlen($out) < strlen($body) ? $out : $body;
    }
}
