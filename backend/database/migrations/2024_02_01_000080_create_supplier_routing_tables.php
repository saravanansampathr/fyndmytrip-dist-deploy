<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-supplier routing (Admin → Supplier routing):
 *
 * - supplier_routing_policies: per account and service, how offers from
 *   several suppliers are combined (lowest price, priority, or failover),
 *   whether the same flight/hotel from two suppliers is listed once, and
 *   whether a booking may move to the next supplier when the first fails.
 * - supplier_routes: per account, service and supplier, whether that
 *   supplier is used for the service, its priority, and (flights) which
 *   airlines it may sell or must not sell.
 * - supplier_price_stats: daily counters of how often each supplier had
 *   the lowest price for the same product, by airline for flights, so the
 *   admin page can recommend which supplier to use for what.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_routing_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('module', 30);
            // lowest_price | priority | failover
            $table->string('mode', 20)->default('lowest_price');
            $table->boolean('merge_duplicates')->default(true);
            $table->boolean('fallback_enabled')->default(true);
            // How much more (percent of the sell price) the next supplier
            // may cost when a booking falls back to it. 0 = never more.
            $table->decimal('max_fallback_increase_pct', 5, 2)->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'module']);
        });

        Schema::create('supplier_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('module', 30);
            $table->string('supplier_code', 50);
            $table->boolean('is_enabled')->default(true);
            $table->unsignedSmallInteger('priority')->default(1);
            // Flights: airline codes or names this supplier may sell (null =
            // all) and must not sell (null = none).
            $table->json('include_carriers')->nullable();
            $table->json('exclude_carriers')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'module', 'supplier_code']);
        });

        Schema::create('supplier_price_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->date('stat_date');
            $table->string('module', 30);
            $table->string('supplier_code', 50);
            // Airline code for flights, '' for everything else.
            $table->string('carrier', 60)->default('');
            $table->unsignedInteger('offers')->default(0);
            // Products this supplier offered that another supplier also had.
            $table->unsignedInteger('compared')->default(0);
            // ...and of those, how often it was the cheapest.
            $table->unsignedInteger('wins')->default(0);
            // Sum of (next cheapest - this supplier's price) when it won.
            $table->decimal('savings_total', 14, 2)->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('searches')->default(0);
            $table->unsignedBigInteger('response_ms_total')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'stat_date', 'module', 'supplier_code', 'carrier'], 'supplier_price_stats_unique');
            $table->index(['tenant_id', 'module', 'stat_date']);
        });

        // Supplier catalog: the contracted suppliers still waiting for API
        // docs, and what each sells (Supplier routing shows a service as
        // "waiting for API docs" until its adapter is built; see
        // config('suppliers.integrated_modules')).
        $catalog = [
            'AKBAR' => ['Akbar Travels', ['flight', 'hotel'], \App\Domains\Suppliers\Adapters\AkbarTravelsFlightSupplierAdapter::class],
            'TBO' => ['TBO (Tek Travels)', ['flight', 'hotel', 'bus'], \App\Domains\Suppliers\Adapters\TBOFlightSupplierAdapter::class],
            'TRIPJACK' => ['TripJack', ['flight', 'hotel'], \App\Domains\Suppliers\Adapters\TripJackFlightSupplierAdapter::class],
            'RIYA' => ['Riya Travel', ['flight', 'hotel'], \App\Domains\Suppliers\Adapters\RiyaSupplierAdapter::class],
            'OYO' => ['OYO', ['hotel'], \App\Domains\Suppliers\Adapters\OyoHotelSupplierAdapter::class],
            'FAB' => ['FabHotels', ['hotel'], \App\Domains\Suppliers\Adapters\FabHotelsSupplierAdapter::class],
        ];
        foreach ($catalog as $code => [$name, $modules, $class]) {
            $exists = DB::table('suppliers')->where('code', $code)->exists();
            if ($exists) {
                DB::table('suppliers')->where('code', $code)->update(['supported_modules' => json_encode($modules), 'updated_at' => now()]);
            } else {
                DB::table('suppliers')->insert([
                    'code' => $code,
                    'name' => $name,
                    'supported_modules' => json_encode($modules),
                    'adapter_class' => $class,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_price_stats');
        Schema::dropIfExists('supplier_routes');
        Schema::dropIfExists('supplier_routing_policies');
    }
};
