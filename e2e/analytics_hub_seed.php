// Demo bookings for e2e/analytics_hub_e2e.js (run with php artisan tinker --execute):
// ~240 bookings over the last 200 days across services, statuses, channels,
// suppliers and accounts, flight routes to several countries, plus group
// requests for several services, so every chart, list and filter has something to show.
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Booking\Models\GroupBookingRequest;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
mt_srand(7);
$tenants = Tenant::query()->get();
$users = User::query()->whereIn('role', ['super_admin', 'staff', 'partner_admin', 'agent', 'sub_agent', 'customer'])->get();
$mods = ['flight' => 40, 'hotel' => 18, 'holiday' => 8, 'bus' => 10, 'visa' => 7, 'cab' => 6, 'activity' => 5, 'insurance' => 4, 'cruise' => 2];
$sup = ['flight' => ['MOCKAIR', 'MOCKAIR2'], 'hotel' => ['MOCKHOTEL'], 'holiday' => ['INHOUSE'], 'bus' => ['MOCKBUS'], 'visa' => ['INHOUSE'], 'cab' => ['MOCKCAB'], 'activity' => ['MOCKACT'], 'insurance' => ['MOCKINS'], 'cruise' => ['MOCKCRUISE']];
$st = ['ticketed' => 55, 'confirmed' => 15, 'held' => 6, 'cancelled' => 8, 'failed' => 7, 'refunded' => 4, 'cart' => 5];
$routes = [['MAA', 'DEL'], ['BOM', 'DXB'], ['DEL', 'LHR'], ['BLR', 'SIN'], ['MAA', 'SIN'], ['DEL', 'BOM'], ['COK', 'DXB'], ['BOM', 'JFK'], ['MAA', 'KUL'], ['DEL', 'SYD'], ['HYD', 'BKK'], ['BLR', 'CDG']];
$pick = function ($w) { $r = mt_rand(1, array_sum($w)); foreach ($w as $k => $v) { if (($r -= $v) <= 0) return $k; } return array_key_first($w); };
for ($i = 0; $i < 240; $i++) {
    $m = $pick($mods); $s = $pick($st); $t = $tenants[mt_rand(0, count($tenants) - 1)]; $u = $users->where('tenant_id', $t->id)->first() ?? $users->first();
    $base = ['flight' => 6500, 'hotel' => 9000, 'holiday' => 42000, 'bus' => 1400, 'visa' => 5200, 'cab' => 2200, 'activity' => 3100, 'insurance' => 900, 'cruise' => 56000][$m];
    $pax = mt_rand(1, 10) > 8 ? mt_rand(3, 9) : mt_rand(1, 2);
    $tot = round($base * $pax * (0.7 + mt_rand(0, 70) / 100), 2); $mk = round($tot * (mt_rand(4, 11) / 100), 2);
    $at = now()->subDays((int) floor(pow(mt_rand(0, 1000) / 1000, 1.6) * 200))->setTime(mt_rand(6, 23), mt_rand(0, 59));
    $b = Booking::withoutTenantScope()->create([
        'tenant_id' => $t->id, 'created_by_user_id' => $u->id, 'module' => $m, 'status' => $s, 'channel' => Booking::channelForTenant($t),
        'supplier_code' => $sup[$m][mt_rand(0, count($sup[$m]) - 1)], 'gross_amount' => $tot, 'supplier_net_amount' => $tot - $mk, 'markup_amount' => $mk,
        'commission_amount' => $t->type === 'agent' ? round($mk * 0.3, 2) : 0, 'discount_amount' => 0, 'currency' => 'INR', 'total_amount' => $tot, 'passenger_count' => $pax,
        'contact_email' => 'guest' . $i . '@example.com', 'contact_phone' => '98' . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT),
        'travel_date_start' => (clone $at)->addDays(mt_rand(1, 60))->toDateString(),
    ]);
    $b->forceFill(['created_at' => $at, 'updated_at' => $at, 'booking_code' => 'FMT' . strtoupper(substr($m, 0, 2)) . $at->format('ymd') . str_pad((string) $b->id, 4, '0', STR_PAD_LEFT)])->saveQuietly();
    if (in_array($m, ['holiday', 'visa', 'cruise'], true)) { $b->forceFill(['is_international' => mt_rand(0, 1) === 1])->saveQuietly(); }
    if ($m === 'flight') { [$o, $d] = $routes[mt_rand(0, count($routes) - 1)]; $b->forceFill(['is_international' => ! in_array($d, ['DEL', 'BOM', 'MAA', 'BLR', 'HYD', 'COK'], true)])->saveQuietly(); BookingSegment::create(['booking_id' => $b->id, 'sequence' => 1, 'origin' => $o, 'destination' => $d, 'departure_at' => $b->travel_date_start, 'carrier_or_provider' => ['6E', 'AI', 'EK', 'SQ'][mt_rand(0, 3)]]); }
}
$admin = User::where('email', 'admin@fyndmytrip.com')->first();
foreach ([['bus', 'Chennai', 'Madurai', 32, 'pending_quote'], ['holiday', 'Chennai', 'Bali', 18, 'quoted'], ['visa', null, 'Dubai', 12, 'deposit_paid'], ['cab', 'Delhi', 'Agra', 14, 'pending_quote'], ['cruise', 'Mumbai', 'Goa', 22, 'finalized'], ['flight', 'MAA', 'DEL', 16, 'pending_quote']] as $k => [$mod, $o, $d, $n, $st]) {
    GroupBookingRequest::withoutTenantScope()->create(['tenant_id' => $admin->tenant_id, 'requested_by_user_id' => $admin->id, 'module' => $mod, 'trip_type' => 'one_way', 'origin' => $o, 'destination' => $d,
        'product_name' => $mod === 'visa' ? 'UAE 30-day tourist visa' : null, 'depart_date' => now()->addDays(20 + $k * 7)->toDateString(), 'passenger_count' => $n,
        'contact_name' => 'Group lead ' . ($k + 1), 'contact_email' => "group{$k}@example.com", 'contact_phone' => '98000000' . str_pad((string) $k, 2, '0', STR_PAD_LEFT)])
        ->forceFill(['status' => $st, 'quoted_total_fare' => $st === 'pending_quote' ? null : 1500 * $n])->save();
}
echo 'analytics seed: ' . Booking::withoutTenantScope()->count() . " bookings\n";
