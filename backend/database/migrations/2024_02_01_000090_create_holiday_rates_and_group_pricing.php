<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holiday multi-pricing and group pricing:
 *  - holiday_packages.pricing_mode: fixed, monthly, seasonal or departures.
 *  - holiday_package_rates: month-wise, date-range (season) and fixed
 *    departure prices per occupancy, with seats and stop-sale.
 *  - holiday_package_price_changes: every price change, who and when.
 *  - group_price_slabs: group size slabs (10-19, 20+ ...) for every service.
 *  - group_booking_requests: any service, not only flights, with quote lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded so a re-run after a partial MySQL failure (DDL is not
        // transactional there) picks up where it stopped.
        if (! Schema::hasColumn('holiday_packages', 'pricing_mode')) {
            Schema::table('holiday_packages', function (Blueprint $table) {
                $table->string('pricing_mode', 20)->default('fixed')->after('sell_price');
            });
        }

        if (! Schema::hasTable('holiday_package_rates')) Schema::create('holiday_package_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_package_id')->constrained('holiday_packages')->cascadeOnDelete();
            $table->string('rate_type', 20); // month, season, departure
            $table->string('label', 120)->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('adult_sharing_net', 12, 2);
            $table->decimal('adult_single_net', 12, 2)->nullable();
            $table->decimal('child_with_bed_net', 12, 2)->nullable();
            $table->decimal('child_without_bed_net', 12, 2)->nullable();
            $table->decimal('infant_net', 12, 2)->nullable();
            $table->decimal('markup_percent', 6, 2)->nullable();
            $table->unsignedInteger('seats')->nullable();
            $table->boolean('stop_sale')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['holiday_package_id', 'rate_type']);
        });

        Schema::dropIfExists('holiday_package_price_changes'); // never filled before this migration finished
        Schema::create('holiday_package_price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_package_id')->constrained('holiday_packages')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('change_type', 30);
            $table->string('label', 191);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamp('created_at')->nullable();
            // MySQL index names stop at 64 characters; the default name is 65.
            $table->index(['holiday_package_id', 'created_at'], 'hp_price_changes_package_created_index');
        });

        if (! Schema::hasTable('group_price_slabs')) Schema::create('group_price_slabs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('module', 20);
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedInteger('min_pax');
            $table->unsignedInteger('max_pax')->nullable();
            $table->string('price_type', 20);
            $table->decimal('value', 12, 2);
            $table->string('applies_to_role', 20)->default('all');
            $table->string('booking_scope', 20)->default('both');
            $table->date('travel_from')->nullable();
            $table->date('travel_until')->nullable();
            $table->dateTime('valid_from')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id', 'module', 'is_active']);
        });

        if (! Schema::hasColumn('group_booking_requests', 'module')) Schema::table('group_booking_requests', function (Blueprint $table) {
            $table->string('module', 20)->default('flight')->after('tenant_id');
            $table->string('product_ref', 191)->nullable()->after('trip_type');
            $table->string('product_name', 191)->nullable()->after('product_ref');
            $table->string('pricing_basis', 20)->nullable();
            $table->json('quote_lines')->nullable();
            $table->json('suggested_quote')->nullable();
        });
        Schema::table('group_booking_requests', function (Blueprint $table) {
            $table->string('origin', 100)->nullable()->change();
            $table->string('destination', 100)->change();
        });
    }

    public function down(): void
    {
        Schema::table('group_booking_requests', function (Blueprint $table) {
            $table->dropColumn(['module', 'product_ref', 'product_name', 'pricing_basis', 'quote_lines', 'suggested_quote']);
        });
        Schema::dropIfExists('group_price_slabs');
        Schema::dropIfExists('holiday_package_price_changes');
        Schema::dropIfExists('holiday_package_rates');
        Schema::table('holiday_packages', fn (Blueprint $table) => $table->dropColumn('pricing_mode'));
    }
};
