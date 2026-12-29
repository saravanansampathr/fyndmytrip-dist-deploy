<?php
// Read-only look at how online payment is set up on a FyndMyTrip API (Dec 29 2026).
// Prints no keys: only which gateway rows exist, test or live, and recent payment errors.
//   cd <api> && php ~/deploy-uploads/paytest/diag.php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Services\GatewayClient;
use Illuminate\Support\Facades\DB;

echo 'APP_ENV='.app()->environment().' host='.parse_url((string) config('app.url'), PHP_URL_HOST).' is_live_api='.json_encode(config('security.is_live_api')).' allow_simulated='.json_encode(config('security.allow_simulated_payments'))."\n";
$client = app(GatewayClient::class);
echo "-- gateway rows\n";
foreach (PaymentGatewayConfig::query()->withoutGlobalScopes()->orderBy('gateway')->get() as $c) {
    $k = $c->credentials_encrypted ?? [];
    $kid = (string) ($k['key_id'] ?? $k['secret_key'] ?? $k['app_id'] ?? '');
    $kind = str_starts_with($kid, 'rzp_test_') ? 'rzp_test' : (str_starts_with($kid, 'rzp_live_') ? 'rzp_live' : (str_starts_with($kid, 'sk_test') ? 'sk_test' : (str_starts_with($kid, 'sk_live') ? 'sk_live' : ($kid === '' ? 'empty' : 'other'))));
    echo sprintf("id=%d tenant=%s gateway=%s active=%s keys=%s live=%s kind=%s mode=%s fields=%s verified=%s\n",
        $c->id, $c->tenant_id ?? 'platform', $c->gateway, $c->is_active ? 'y' : 'n', $client->hasKeys($c) ? 'y' : 'n',
        $client->isLive($c) ? 'y' : 'n', $kind, (string) ($k['mode'] ?? '-'), implode(',', array_keys($k)), (string) ($c->verified_at ?? '-'));
}
echo "-- method routes\n";
foreach (PaymentMethodRoute::query()->withoutGlobalScopes()->orderBy('payment_method')->get() as $r) {
    echo "tenant=".($r->tenant_id ?? 'platform')." {$r->payment_method} -> {$r->gateway} active=".($r->is_active ? 'y' : 'n')."\n";
}
echo "-- last 12 gateway payments\n";
foreach (DB::table('payment_transactions')->orderByDesc('id')->limit(12)->get(['id', 'booking_id', 'gateway', 'method', 'status', 'amount', 'created_at']) as $t) {
    echo "txn {$t->id} bk {$t->booking_id} {$t->gateway} {$t->method} {$t->status} {$t->amount} {$t->created_at}\n";
}
echo "-- recent payment refusals in the logs\n";
foreach (glob(storage_path('logs/*.log')) as $f) {
    if (filemtime($f) < time() - 7 * 86400) continue;
    $n = 0; $last = [];
    foreach (new SplFileObject($f) as $line) {
        if (preg_match('/simulated_pay_block|test_keys_blocked|Online payment is not|Razorpay|Cashfree|PaymentNotVerified/', (string) $line)) { $n++; $last[] = substr(preg_replace('/"(key|secret|token|signature)[^"]*":"[^"]*"/i', '"$1":"…"', trim((string) $line)), 0, 220); $last = array_slice($last, -4); }
    }
    if ($n) { echo basename($f).": $n lines\n  ".implode("\n  ", $last)."\n"; }
}
