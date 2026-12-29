<?php
// Demo only (Dec 29 2026): which gateway takes each payment method on the platform.
// Card, UPI and net banking through Razorpay, wallet through Cashfree, international cards
// through Stripe (unchanged). Refuses to run on the live API.
//   cd <api> && php ~/deploy-uploads/pt1/routes.php show|apply
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domains\Payments\Models\PaymentMethodRoute;

$want = ['credit_card' => 'razorpay', 'debit_card' => 'razorpay', 'upi' => 'razorpay', 'netbanking' => 'razorpay', 'wallet' => 'cashfree'];
$mode = $argv[1] ?? 'show';
if ($mode === 'apply' && config('security.is_live_api')) {
    fwrite(STDERR, "This is the live API: routes are not changed here.\n");
    exit(1);
}
foreach ($want as $method => $gateway) {
    $r = PaymentMethodRoute::query()->withoutGlobalScopes()->whereNull('tenant_id')->where('payment_method', $method)->first();
    $now = $r ? $r->gateway : '(none)';
    if ($mode === 'apply' && $now !== $gateway) {
        PaymentMethodRoute::query()->withoutGlobalScopes()->updateOrCreate(['tenant_id' => null, 'payment_method' => $method], ['gateway' => $gateway, 'is_active' => true, 'priority' => $r->priority ?? 1]);
        echo "$method: $now -> $gateway\n";
    } else {
        echo "$method: $now".($now === $gateway ? ' (ok)' : " (would be $gateway)")."\n";
    }
}
