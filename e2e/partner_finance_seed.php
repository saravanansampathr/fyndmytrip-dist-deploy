// Demo data for e2e/ui_partner_finance_e2e.js (run with php artisan tinker --execute).
use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
$ws = app(App\Domains\Wallet\Services\WalletService::class);
$agentUser = App\Models\User::where('email', 'agent@fyndmytrip.com')->first();
$agency = $agentUser->tenant;
$agency->update(['pan' => 'ABCDE1234F', 'legal_name' => 'Demo Agency Pvt Ltd']);
foreach (App\Domains\Tenancy\Models\Tenant::where('type', '!=', 'master')->get() as $i => $t) {
    $w = Wallet::firstOrCreate(['tenant_id' => $t->id, 'owner_type' => 'tenant', 'owner_id' => $t->id]);
    $w->update(['credit_limit' => $i === 0 ? 100000 : 0]);
    $ws->credit($w, $i === 2 ? '3000.00' : '75000.00', WalletLedgerEntry::REF_TOPUP, null, 'Opening top-up', null);
}
CommissionRule::withoutTenantScope()->create(['tenant_id' => 1, 'name' => 'Agents flights', 'applies_to_type' => 'agent', 'module' => 'flight', 'rule_type' => 'percentage', 'config' => ['percentage' => '1.00'], 'is_active' => true]);
CommissionRule::withoutTenantScope()->create(['tenant_id' => 1, 'name' => 'IndiGo bonus for this agency', 'applies_to_type' => 'agent', 'module' => 'flight', 'target_tenant_id' => $agency->id, 'product_codes' => '6E, IndiGo', 'rule_type' => 'percentage', 'config' => ['percentage' => '2.00'], 'is_active' => true]);
app(App\Domains\Settings\Services\SettingsService::class)->put('tax', ['tds' => ['enabled' => true, 'rate' => 2, 'threshold' => 0]]);
$make = function (string $status, string $carrier) use ($agency, $agentUser) {
    $b = Booking::withoutTenantScope()->create(['tenant_id' => $agency->id, 'channel' => 'agent', 'created_by_user_id' => $agentUser->id, 'module' => 'flight',
        'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-'.strtoupper(Str::random(6)), 'status' => $status,
        'supplier_net_amount' => '5400.00', 'markup_amount' => '354.00', 'gross_amount' => '5754.00', 'total_amount' => '5754.00', 'passenger_count' => 1, 'currency' => 'INR',
        'travel_date_start' => now()->addDays(14)->toDateString(), 'contact_email' => 'ravi@example.com', 'contact_phone' => '9876543210',
        'metadata' => ['airline_taxes' => ['K3' => '270.00', 'YQ' => '450.00', 'OT' => '380.00']]]);
    $b->segments()->create(['sequence' => 1, 'origin' => 'MAA', 'destination' => 'DEL', 'carrier_or_provider' => $carrier, 'raw_supplier_payload' => ['flight_number' => '6E-2134']]);
    $b->passengers()->create(['name' => 'Ravi Kumar', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'passenger_type' => 'adult']);
    if ($status === 'ticketed') { $b->statusHistory()->create(['from_status' => 'confirmed', 'to_status' => 'ticketed']); }
    return $b;
};
$t = $make('ticketed', 'IndiGo');
$w = Wallet::where('owner_type', 'tenant')->where('owner_id', $agency->id)->first();
$ws->debit($w, '5754.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, $t->id, 'Booking '.$t->booking_code, null);
app(App\Domains\Commission\Services\CommissionService::class)->applyCommission($t->fresh());
$make('held', 'IndiGo'); $make('refund_processing', 'Air India');
echo "seeded booking {$t->id}\n";
