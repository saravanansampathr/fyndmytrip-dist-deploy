<?php

namespace Database\Seeders;

use App\Domains\Suppliers\Adapters\MockFlightSupplierBAdapter;
use App\Domains\Suppliers\Adapters\MockHotelSupplierBAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Demo site only: a second flight supplier and a second hotel supplier
 * that sell mostly the same flights and hotels as the first mock ones at
 * different prices, so Supplier routing has something to compare (each
 * flight/hotel is listed once, at the cheaper supplier, and the admin sees
 * both prices). Connected to the master account and switched on.
 *
 *   php artisan db:seed --class=DemoSecondSupplierSeeder --force
 *
 * Do not run this on a live site with real suppliers: switch the two
 * "Demo ... supplier B" connections off (or disconnect them) instead.
 */
class DemoSecondSupplierSeeder extends Seeder
{
    public function run(): void
    {
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        if (! $master) {
            $this->command?->warn('DemoSecondSupplierSeeder: no master account, run TenantHierarchySeeder first.');

            return;
        }

        app(TenantContext::class)->set($master)->bypass();

        foreach ([
            ['MOCKAIR2', 'Demo Flight Supplier B', ['flight'], MockFlightSupplierBAdapter::class],
            ['MOCKHOTEL2', 'Demo Hotel Supplier B', ['hotel'], MockHotelSupplierBAdapter::class],
        ] as [$code, $name, $modules, $class]) {
            $supplier = Supplier::query()->firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'supported_modules' => $modules, 'adapter_class' => $class],
            );
            TenantSupplierConfig::query()->firstOrCreate(
                ['tenant_id' => $master->id, 'supplier_id' => $supplier->id],
                ['credentials_encrypted' => ['api_key' => 'demo'], 'is_active' => true, 'priority_order' => 2],
            );
        }
    }
}
