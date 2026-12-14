<?php
// Gives the Goa sample package curated photos (one supplier photo + two credited destination photos).
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayImageMirror;
use Illuminate\Support\Facades\Storage;
$p = HolidayPackage::withoutGlobalScopes()->where('slug','goa-beach-escape-north-south-goa')->firstOrFail();
$mk = function ($name, $w, $h, $c) { $im = imagecreatetruecolor($w, $h); for ($i = 0; $i < $w; $i += 9) imageline($im, $i, 0, $w-$i, $h-1, imagecolorallocate($im, ($i+$c)%255, 120, 200)); imagestring($im, 5, 40, 40, "$name {$w}x{$h}", imagecolorallocate($im,255,255,255)); ob_start(); imagejpeg($im, null, 88); $path = 'holiday-media/s0e2e0001/'.$name.'.jpg'; Storage::disk('public')->put($path, ob_get_clean()); app(HolidayImageMirror::class)->ensureCardCopy($path); return Storage::disk('public')->url($path); };
$a = $mk('beach', 2048, 1152, 10); $b = $mk('fort', 2048, 1280, 90); $c = $mk('church', 1800, 1100, 160);
$p->forceFill(['cover_image_url' => $a])->save(); $p->media()->delete();
foreach ([[$a,null],[$b,'Photo: Asha Rao, CC BY-SA 4.0, via Wikimedia Commons'],[$c,'Photo: Ravi K, CC BY 4.0, via Wikimedia Commons']] as $i => [$u,$cap]) $p->media()->create(['media_type'=>'image','url'=>$u,'caption'=>$cap,'sort_order'=>$i]);
echo "seeded $a\n";
