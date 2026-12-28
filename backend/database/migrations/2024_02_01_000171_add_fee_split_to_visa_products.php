<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Visa price split: the visa (government) fee and our service fee, shown separately. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visa_products', function (Blueprint $table) {
            $table->decimal('government_fee', 12, 2)->nullable()->after('net_price');
            $table->decimal('service_fee', 12, 2)->nullable()->after('government_fee');
        });
    }

    public function down(): void
    {
        Schema::table('visa_products', function (Blueprint $table) {
            $table->dropColumn(['government_fee', 'service_fee']);
        });
    }
};
