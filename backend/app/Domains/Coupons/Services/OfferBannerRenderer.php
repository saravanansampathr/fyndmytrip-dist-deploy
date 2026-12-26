<?php

namespace App\Domains\Coupons\Services;

use App\Domains\Coupons\Models\Coupon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Offer banner image for a coupon (Dec 22 2026): the CRM makes it from the coupon itself, so the
 * team can publish an offer to the website without a designer. 1200 x 500 JPG with the FyndMyTrip
 * logo, the discount, what it applies to, the code and the last day. Three looks: pink, navy, or
 * a photo the team uploads with a dark band for the text.
 */
class OfferBannerRenderer
{
    public const W = 1200;

    public const H = 500;

    public const STYLES = ['pink', 'navy', 'photo'];

    private const NOUN = ['flight' => 'flights', 'hotel' => 'hotels', 'bus' => 'bus tickets', 'cab' => 'cabs', 'holiday' => 'holidays',
        'insurance' => 'travel insurance', 'visa' => 'visas', 'cruise' => 'cruises', 'activity' => 'activities'];

    public static function headline(Coupon $c): string
    {
        return $c->discount_type === Coupon::DISCOUNT_PERCENTAGE ? rtrim(rtrim(number_format((float) $c->value, 2), '0'), '.').'% OFF'
            : 'Flat ₹'.self::money($c->value).' OFF';
    }

    public static function subline(Coupon $c): string
    {
        $mods = array_values(array_filter(array_map(fn ($m) => self::NOUN[$m] ?? null, (array) $c->applicable_modules)));
        $on = $mods ? 'on '.implode(', ', array_slice($mods, 0, 3)).(count($mods) > 3 ? ' and more' : '') : 'on any booking';

        return $on.((float) $c->min_booking_amount > 0 ? ' over ₹'.self::money($c->min_booking_amount) : '');
    }

    /** Renders the banner and returns its public URL. */
    public function render(Coupon $c, string $style = 'pink', ?string $headline = null, ?string $photoPath = null): string
    {
        $img = imagecreatetruecolor(self::W, self::H);
        imagealphablending($img, true);
        if ($style === 'photo' && $photoPath && ($bg = @imagecreatefromstring((string) file_get_contents($photoPath)))) {
            $this->cover($img, $bg);
            // dark band behind the text that fades out towards the photo's right side
            for ($x = 0; $x < self::W; $x++) {
                $alpha = $x < 560 ? 30 : min(127, 30 + (int) (($x - 560) * 97 / 340));
                imageline($img, $x, 0, $x, self::H, imagecolorallocatealpha($img, 15, 18, 60, $alpha));
            }
        } else {
            [$a, $b] = $style === 'navy' ? [[27, 31, 94], [43, 58, 143]] : [[255, 35, 79], [176, 18, 82]];
            for ($x = 0; $x < self::W; $x++) {
                $t = $x / self::W;
                $col = imagecolorallocate($img, (int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t));
                imageline($img, $x, 0, $x, self::H, $col);
            }
            // soft circles for depth
            foreach ([[1040, 90, 300], [1130, 430, 380], [880, 520, 260]] as [$cx, $cy, $r]) {
                imagefilledellipse($img, $cx, $cy, $r, $r, imagecolorallocatealpha($img, 255, 255, 255, 112));
            }
        }
        $white = imagecolorallocate($img, 255, 255, 255);
        $soft = imagecolorallocatealpha($img, 255, 255, 255, 30);
        $bold = self::font('DejaVuSans-Bold.ttf');
        $reg = self::font('DejaVuSans.ttf');
        $logo = resource_path('images/logo-white.png');
        if (is_file($logo) && ($l = @imagecreatefrompng($logo))) {
            $lw = 230; $lh = (int) round(imagesy($l) * $lw / imagesx($l));
            imagecopyresampled($img, $l, 60, 48, 0, 0, $lw, $lh, imagesx($l), imagesy($l));
        }
        $head = Str::limit($headline ?: self::headline($c), 28, '');
        $size = $this->fit($bold, $head, 78, 680);
        imagettftext($img, $size, 0, 60, 230, $white, $bold, $head);
        imagettftext($img, 28, 0, 62, 290, $soft, $reg, Str::limit(ucfirst(self::subline($c)), 46));
        // code box
        $code = 'Use code '.$c->code;
        $box = imagettfbbox(30, 0, $bold, $code);
        $bw = $box[2] - $box[0] + 56;
        imagefilledrectangle($img, 60, 330, 60 + $bw, 396, $white);
        $ink = $style === 'navy' ? imagecolorallocate($img, 27, 31, 94) : imagecolorallocate($img, 225, 29, 72);
        imagettftext($img, 30, 0, 88, 376, $ink, $bold, $code);
        imagettftext($img, 22, 0, 62, 450, $soft, $reg, 'Valid till '.$c->valid_to?->format('j M Y').'   ·   T&C apply   ·   fyndmytrip.com');

        ob_start(); imageinterlace($img, true); imagejpeg($img, null, 88); $jpg = (string) ob_get_clean();
        $path = 'offer-banners/'.Str::slug($c->code).'-'.now()->format('YmdHis').'-'.Str::lower(Str::random(4)).'.jpg';
        Storage::disk('public')->put($path, $jpg);

        return Storage::disk('public')->url($path);
    }

    private function cover($dst, $src): void
    {
        $sw = imagesx($src); $sh = imagesy($src); $r = self::W / self::H;
        [$cw, $ch] = $sw / $sh > $r ? [(int) round($sh * $r), $sh] : [$sw, (int) round($sw / $r)];
        imagecopyresampled($dst, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), self::W, self::H, $cw, $ch);
    }

    private function fit(string $font, string $text, int $size, int $max): int
    {
        while ($size > 36) {
            $b = imagettfbbox($size, 0, $font, $text);
            if ($b[2] - $b[0] <= $max) {
                break;
            }
            $size -= 4;
        }

        return $size;
    }

    private static function font(string $name): string
    {
        foreach ([resource_path('fonts/'.$name), base_path('vendor/dompdf/dompdf/lib/fonts/'.$name)] as $f) {
            if (is_file($f)) {
                return $f;
            }
        }
        throw new \RuntimeException("Font $name not found");
    }

    private static function money($v): string
    {
        $n = (string) (int) round((float) $v);
        $last3 = substr($n, -3); $rest = substr($n, 0, -3);

        return $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last3 : $last3;
    }
}
