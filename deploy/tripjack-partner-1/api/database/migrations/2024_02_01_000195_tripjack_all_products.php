<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * TripJack now covers flights, hotels, insurance, buses and cabs through
 * one adapter (TripJackSupplierAdapter). Marks the catalog row so Supplier
 * routing offers all five. Changes nothing for any account until a TripJack
 * connection with keys is saved and switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('suppliers')->where('code', 'TRIPJACK')->update([
            'supported_modules' => json_encode(['flight', 'hotel', 'insurance', 'bus', 'cab']),
            'adapter_class' => \App\Domains\Suppliers\Adapters\TripJackSupplierAdapter::class,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('suppliers')->where('code', 'TRIPJACK')->update([
            'supported_modules' => json_encode(['flight', 'hotel']),
            'adapter_class' => \App\Domains\Suppliers\Adapters\TripJackFlightSupplierAdapter::class,
            'updated_at' => now(),
        ]);
    }
};
