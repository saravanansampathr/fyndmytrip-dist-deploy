// A customer login on the Acme white-label site, for the store reviewers.
$t = App\Domains\Tenancy\Models\Tenant::query()->where('subdomain', 'acmetravel')->firstOrFail();
App\Models\User::query()->firstOrCreate(['email' => 'review@acmetravel.fyndmytrip.com'], ['tenant_id' => $t->id, 'name' => 'Store Reviewer', 'password_hash' => Illuminate\Support\Facades\Hash::make('password'), 'role' => 'customer', 'status' => 'active']);
echo "seeded\n";
