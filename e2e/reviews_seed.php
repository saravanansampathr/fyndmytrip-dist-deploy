// Demo data for e2e/ui_reviews_e2e.js (run with php artisan tinker --execute): two finished trips for the demo customer.
use App\Domains\Booking\Models\Booking;
$u = App\Models\User::where('email', 'customer@fyndmytrip.com')->first();
$pkg = App\Domains\Holiday\Models\HolidayPackage::query()->where('status', 'active')->orderBy('id')->first();
Booking::withoutTenantScope()->create(['tenant_id' => $u->tenant_id, 'created_by_user_id' => $u->id, 'module' => 'holiday', 'supplier_code' => 'LOCAL', 'status' => 'confirmed',
    'gross_amount' => '42000.00', 'supplier_net_amount' => '38000.00', 'travel_date_start' => now()->subDays(9)->toDateString(), 'travel_date_end' => now()->subDays(4)->toDateString(),
    'contact_email' => $u->email, 'metadata' => ['package_id' => $pkg->id, 'package_slug' => $pkg->slug, 'package_name' => $pkg->name, 'duration_nights' => $pkg->duration_nights]]);
Booking::withoutTenantScope()->create(['tenant_id' => $u->tenant_id, 'created_by_user_id' => $u->id, 'module' => 'hotel', 'supplier_code' => 'MOCKHOTEL', 'status' => 'confirmed',
    'gross_amount' => '9000.00', 'supplier_net_amount' => '8000.00', 'travel_date_start' => now()->subDays(20)->toDateString(), 'travel_date_end' => now()->subDays(18)->toDateString(),
    'contact_email' => $u->email, 'metadata' => ['hotel_name' => 'Taj Holiday Village', 'city' => 'Goa', 'nights' => 2]]);
echo $pkg->slug;
