<?php
// Release p smoke test: make a test coupon, render its banner, publish it, read it back from the
// public API, then take it off and delete it. Leaves nothing behind.
//   php coupon_smoke.php   (from the API folder)
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\User; use Illuminate\Http\Request; use Illuminate\Support\Facades\Storage;
$u = User::query()->where('role', User::ROLE_SUPER_ADMIN)->firstOrFail();
$ctl = app(App\Http\Controllers\Api\CouponAdminController::class);
$req = function (array $in = []) use ($u) { $r = Request::create('/x', 'POST', $in); app()->instance('request', $r); $r->setUserResolver(fn () => $u); return $r; };
$j = fn ($resp) => json_decode($resp->getContent(), true);
$c = $j($ctl->store($req(['code' => 'ZZSMOKE', 'discount_type' => 'flat', 'value' => 250, 'min_booking_amount' => 2000, 'applicable_modules' => ['bus'],
    'valid_from' => now()->toDateString(), 'valid_to' => now()->addDays(5)->toDateString(), 'status' => 'active'])))['data'];
echo "created {$c['code']} {$c['headline']} / {$c['subline']}\n";
$coupon = App\Domains\Coupons\Models\Coupon::find($c['id']);
$url = $j($ctl->banner($req(['style' => 'navy']), $coupon, app(App\Domains\Coupons\Services\OfferBannerRenderer::class)))['data']['image_url'];
$path = 'offer-banners/'.basename(parse_url($url, PHP_URL_PATH));
[$w, $h] = getimagesize(Storage::disk('public')->path($path));
echo "banner $url {$w}x{$h} ".filesize(Storage::disk('public')->path($path))." bytes\n";
$code = @get_headers($url)[0] ?? 'no answer'; echo "banner over the web: $code\n";
$p = $j($ctl->publish($req(['image_url' => $url]), $coupon))['data'];
echo 'published: '.json_encode($p['offer'])."\n";
$pub = collect(App\Domains\Cms\Models\ContentItem::query()->where('type', 'offer')->where('is_active', true)->get())->first(fn ($i) => data_get($i->data, 'coupon_code') === 'ZZSMOKE');
echo 'public offer row: '.($pub ? "yes, link {$pub->link_url}" : 'NO')."\n";
$ctl->unpublish($req(), $coupon);
echo 'after unpublish live: '.(App\Domains\Cms\Models\ContentItem::query()->find($p['offer']['id'])->is_active ? 'still on' : 'off')."\n";
$ctl->destroy($req(), $coupon->fresh());
Storage::disk('public')->delete($path);
echo 'cleaned: coupon '.(App\Domains\Coupons\Models\Coupon::find($c['id']) ? 'LEFT' : 'gone').', offer '.(App\Domains\Cms\Models\ContentItem::query()->find($p['offer']['id']) ? 'LEFT' : 'gone')."\nSMOKE-OK\n";
