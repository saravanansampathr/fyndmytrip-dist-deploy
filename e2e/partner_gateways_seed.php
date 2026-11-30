// Demo data for e2e/ui_partner_gateways_e2e.js (run with php artisan tinker --execute).
// Our Razorpay + SMS account, the Acme white-label's own Razorpay keys
// (already tested, so it can switch), a wallet, and a few collections.
use App\Domains\Payments\Models\GatewaySettlement;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1, 'credentials_encrypted' => ['key_id' => 'rzp_test_OURS00001111', 'key_secret' => 'x', 'webhook_secret' => 'y']]);
NotificationGatewayConfig::create(['tenant_id' => null, 'channel' => 'sms', 'provider' => 'msg91', 'is_active' => true, 'credentials_encrypted' => ['auth_key' => 'k'], 'sender_id' => 'FYNDMT']);
$acme = Tenant::where('subdomain', 'acmetravel')->firstOrFail();
$cfg = PaymentGatewayConfig::create(['tenant_id' => $acme->id, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1, 'credentials_encrypted' => ['key_id' => 'rzp_test_ACME00004321', 'key_secret' => 's', 'webhook_secret' => 'w']]);
$cfg->forceFill(['verified_at' => now(), 'last_tested_at' => now(), 'last_test_status' => 'ok', 'last_test_message' => 'Razorpay connected (test mode: no real money moves).'])->save();
$w = Wallet::firstOrCreate(['tenant_id' => $acme->id, 'owner_type' => 'tenant', 'owner_id' => $acme->id]);
app(App\Domains\Wallet\Services\WalletService::class)->credit($w, '250000.00', WalletLedgerEntry::REF_TOPUP, null, 'Opening top-up');
$b = App\Domains\Booking\Models\Booking::withoutTenantScope()->where('tenant_id', $acme->id)->take(3)->get();
$bid = fn ($i) => $b[$i]->id ?? (900 + $i);
$rows = [
    ['collected_by' => 'partner', 'gross_amount' => 18450, 'partner_owes' => 18450, 'status' => 'settled', 'settlement_method' => 'wallet', 'notes' => null],
    ['collected_by' => 'platform', 'gross_amount' => 6240, 'fee_percent' => 1.5, 'fee_amount' => 93.6, 'partner_owes' => 93.6, 'status' => 'settled', 'settlement_method' => 'wallet', 'notes' => null],
    ['collected_by' => 'partner', 'gross_amount' => 42100, 'partner_owes' => 42100, 'status' => 'due', 'settlement_method' => 'wallet', 'notes' => 'Wallet balance was too low. Recorded as due.'],
];
foreach ($rows as $i => $r) {
    GatewaySettlement::create($r + ['tenant_id' => $acme->id, 'booking_id' => $bid($i), 'payment_transaction_id' => 70000 + $i, 'gateway' => 'razorpay', 'currency' => 'INR']);
}
echo "partner gateways seed ready\n";
