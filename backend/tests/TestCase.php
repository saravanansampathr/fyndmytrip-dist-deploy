<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * A small but real PDF. Uploads are checked by their bytes (UploadGuard),
     * so UploadedFile::fake()->create('x.pdf') (empty bytes) is refused.
     */
    protected function fakePdf(string $name = 'document.pdf', string $extra = ''): UploadedFile
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            ."3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >> endobj\n{$extra}trailer << /Root 1 0 R >>\n%%EOF\n";

        return UploadedFile::fake()->createWithContent($name, $pdf);
    }

    /** A small but real JPEG photo (drawn with GD). */
    protected function fakeJpeg(string $name = 'photo.jpg', int $w = 120, int $h = 90): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 160));
        ob_start();
        imagejpeg($img, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }
}
