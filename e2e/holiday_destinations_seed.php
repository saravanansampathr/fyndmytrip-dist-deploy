<?php
// Explore by destination: saves destination photos for the e2e run. Photos
// come from DEST_PHOTO_DIR (key.jpg + key-w800.jpg, with credit in key.txt)
// when given, else generated test images; one destination (dubai) is left
// without a photo to check the artwork fallback.
use App\Domains\Holiday\Services\HolidayDestinations;
use Illuminate\Support\Facades\Storage;
$dir = getenv('DEST_PHOTO_DIR') ?: '';
$out = [];
foreach (['kashmir', 'kerala', 'goa', 'bali', 'thailand', 'vietnam', 'singapore'] as $i => $key) {
    $path = "holiday-media/s0e2e0dst/{$key}.jpg";
    if ($dir && is_file("$dir/$key.jpg")) {
        Storage::disk('public')->put($path, file_get_contents("$dir/$key.jpg"));
        Storage::disk('public')->put(str_replace('.jpg', '-w800.jpg', $path), file_get_contents("$dir/$key-w800.jpg"));
        $credit = trim((string) @file_get_contents("$dir/$key.txt")) ?: 'Photo: Test, CC0, via Wikimedia Commons';
    } else {
        foreach ([[2048, 1229, $path], [800, 480, str_replace('.jpg', '-w800.jpg', $path)]] as [$w, $h, $p]) {
            $im = imagecreatetruecolor($w, $h);
            imagefill($im, 0, 0, imagecolorallocate($im, 20 + $i * 30, 110, 190 - $i * 20));
            imagestring($im, 5, 30, 30, "$key {$w}x{$h}", imagecolorallocate($im, 255, 255, 255));
            ob_start(); imagejpeg($im, null, 88); Storage::disk('public')->put($p, ob_get_clean());
        }
        $credit = 'Photo: Asha Rao, CC BY-SA 4.0, via Wikimedia Commons';
    }
    $url = Storage::disk('public')->url($path);
    $out[$key] = ['url' => $url, 'card_url' => HolidayDestinations::cardUrl($url), 'caption' => $credit, 'place' => $key];
}
HolidayDestinations::savePhotos($out);
echo 'seeded '.count($out)." destination photos\n";
