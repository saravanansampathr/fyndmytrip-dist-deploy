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
                $type = strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0]));
                $size = (int) @filesize($tmp);
                $ok = $res->successful() && isset(self::TYPES[$type]) && $size >= 2048 && $size <= self::MAX_BYTES;
                $body = $ok ? (string) file_get_contents($tmp) : '';
            } catch (\Throwable) {
                return null;
            } finally {
                @unlink($tmp);
            }
            if (! $ok || @getimagesizefromstring($body) === false) {
                return null;
            }
            $path = $this->base($supplier, $url).'.'.self::TYPES[$type];
            Storage::disk('public')->put($path, $body);
        }

        return Storage::disk('public')->url($path);
    }

    private function base(string $supplier, string $url): string
    {
        $supplier = preg_replace('/[^a-z0-9_-]/', '', strtolower($supplier)) ?: 'other';

        return self::DIR."/{$supplier}/".substr(hash('sha256', $url), 0, 32);
    }
}
