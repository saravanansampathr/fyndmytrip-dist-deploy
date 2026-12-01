// Demo history for the AI & automation screens (e2e only): 8 weeks of
// bookings with busier weekends, a spike of failures yesterday, searches
// on a few routes, repeat customers, one paid booking the supplier refused
// (the robot tickets it on "Run now") and one the robot is retrying.
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;

mt_srand(7);
$master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
$cust = User::query()->where('role', 'customer')->first();
$routes = [['DEL', 'BOM', '6E'], ['BLR', 'DEL', 'AI'], ['MAA', 'DXB', 'EK'], ['BOM', 'GOI', '6E'], ['DEL', 'BKK', 'TG'], ['HYD', 'BLR', 'QP']];
$mods = ['flight', 'flight', 'flight', 'hotel', 'hotel', 'bus', 'holiday', 'cab', 'insurance'];
$emails = array_map(fn ($i) => "traveller{$i}@example.com", range(1, 40));
$n = 0;
$make = function (array $a, $at) use ($master, $cust, &$n) {
    $n++;
    $b = new Booking(array_merge(['tenant_id' => $master->id, 'created_by_user_id' => $cust->id, 'channel' => 'direct', 'currency' => 'INR',
        'commission_amount' => '0.00', 'passenger_count' => 1, 'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-SEED'.$n], $a));
    $b->booking_code = 'FMTSD'.$at->format('ymd').str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    $b->created_at = $at; $b->updated_at = $at;
    $b->save();
    return $b;
};
for ($d = 56; $d >= 1; $d--) {
    $day = now()->startOfDay()->subDays($d);
    $count = (in_array($day->dayOfWeek, [5, 6, 0], true) ? 9 : 5) + mt_rand(0, 3) + intdiv(56 - $d, 14);
    for ($i = 0; $i < $count; $i++) {
        $mod = $mods[array_rand($mods)];
        $r = $routes[array_rand($routes)];
        $amt = $mod === 'flight' ? mt_rand(3500, 28000) : ($mod === 'holiday' ? mt_rand(30000, 140000) : mt_rand(800, 12000));
        $st = mt_rand(1, 100) <= 8 ? 'cancelled' : 'ticketed';
        if ($mod === 'holiday') { $st = 'confirmed'; }
        $b = $make(['module' => $mod, 'status' => $st, 'gross_amount' => $amt, 'total_amount' => $amt, 'supplier_net_amount' => round($amt * .92, 2),
            'markup_amount' => round($amt * .08, 2), 'contact_email' => $emails[array_rand($emails)], 'is_international' => in_array($r[1], ['DXB', 'BKK'], true),
            'travel_date_start' => $day->copy()->addDays(mt_rand(3, 40))->toDateString()], $day->copy()->addMinutes(mt_rand(400, 1300)));
        BookingSegment::query()->create(['booking_id' => $b->id, 'sequence' => 1, 'origin' => $mod === 'hotel' ? null : $r[0], 'destination' => $mod === 'hotel' ? ['Goa', 'Dubai', 'Jaipur'][mt_rand(0, 2)] : $r[1], 'carrier_or_provider' => $r[2], 'departure_at' => $b->travel_date_start]);
    }
}
// Yesterday: supplier trouble.
for ($i = 0; $i < 7; $i++) {
    $make(['module' => 'flight', 'status' => 'failed', 'gross_amount' => 6200, 'total_amount' => 6200, 'supplier_net_amount' => 5700, 'markup_amount' => 500, 'contact_email' => $emails[$i], 'travel_date_start' => now()->addDays(9)->toDateString()], now()->startOfDay()->subDay()->addHours(10 + $i));
}
// Searches: DEL → BKK is searched a lot but rarely booked; MAA → DXB is rising.
$u = User::query()->where('role', 'customer')->first();
foreach ([['DEL → BKK', 26, 4], ['MAA → DXB', 14, 3], ['DEL → BOM', 18, 15], ['BOM → GOI', 9, 8]] as [$sum, $now, $prev]) {
    for ($i = 0; $i < $now + $prev; $i++) {
        SearchEvent::query()->create(['tenant_id' => $master->id, 'user_id' => $u->id, 'module' => 'flight', 'query' => [], 'summary' => $sum,
            'travel_date' => now()->addDays(20)->toDateString(), 'searched_at' => $i < $now ? now()->subDays(mt_rand(0, 6)) : now()->subDays(mt_rand(8, 13))]);
    }
}
// Robot: one refused after payment (MOCKAIR will ticket it), one already retrying.
$pay = fn ($b) => PaymentTransaction::withoutTenantScope()->create(['booking_id' => $b->id, 'tenant_id' => $b->tenant_id, 'gateway' => 'razorpay', 'amount' => $b->total_amount, 'currency' => 'INR', 'status' => 'success', 'gateway_payment_id' => 'pay_demo'.$b->id, 'method' => 'upi']);
$f1 = $make(['module' => 'flight', 'status' => 'failed', 'gross_amount' => 8450, 'total_amount' => 8450, 'supplier_net_amount' => 7900, 'markup_amount' => 550, 'contact_email' => 'riya@example.com', 'travel_date_start' => now()->addDays(6)->toDateString()], now()->subMinutes(20));
$pay($f1);
$f2 = $make(['module' => 'flight', 'status' => 'failed', 'gross_amount' => 15200, 'total_amount' => 15200, 'supplier_net_amount' => 14300, 'markup_amount' => 900, 'contact_email' => 'arjun@example.com', 'travel_date_start' => now()->addDays(3)->toDateString(),
    'metadata' => ['auto_ticketing' => ['attempts' => 2, 'state' => 'retrying', 'next_at' => now()->addMinutes(14)->toIso8601String(), 'last_error' => 'Airline host timeout (ticketing queue busy)']]], now()->subMinutes(12));
$pay($f2);
App\Domains\Automation\Models\AutomationRun::record('auto_ticketing', 'done', 'Ticketed automatically on attempt 2.', $make(['module' => 'flight', 'status' => 'ticketed', 'gross_amount' => 5400, 'total_amount' => 5400, 'supplier_net_amount' => 5000, 'markup_amount' => 400, 'contact_email' => 'meera@example.com', 'travel_date_start' => now()->addDays(12)->toDateString()], now()->subHours(3))->id);
echo "seeded {$n} bookings\n";
