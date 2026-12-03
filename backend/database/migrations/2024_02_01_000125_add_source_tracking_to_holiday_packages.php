<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Packages imported from a supplier's holiday catalogue (Akbar Travels,
 * Journeymeister, ...) keep the supplier's own price and reference, so our
 * selling price (supplier price + our margin) can be recalculated any time
 * the supplier's price or our margin changes.
 *
 *  - supplier_code becomes a plain string: new suppliers no longer need a
 *    schema change (it was an enum of akbar/tripjack/manual).
 *  - source_price / source_currency: the supplier's price per adult
 *    (twin sharing) as last read, before our margin.
 *  - source_url: the supplier's page or feed record the package came from.
 *  - source_checked_at: when that price was last read.
 *
 * Booking window (how DMCs sell fixed departures): book_from / book_until
 * is when the package can be booked (sale period), valid_from / valid_to
 * stay the travel period, and booking_cutoff_days closes each travel date /
 * departure that many days before it ("book at least 21 days ahead").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holiday_packages', function (Blueprint $table) {
            $table->string('supplier_code', 30)->default('manual')->change();
        });

        Schema::table('holiday_packages', function (Blueprint $table) {
            if (! Schema::hasColumn('holiday_packages', 'source_price')) {
                $table->decimal('source_price', 12, 2)->nullable()->after('supplier_package_ref');
                $table->char('source_currency', 3)->nullable()->after('source_price');
                $table->string('source_url', 500)->nullable()->after('source_currency');
                $table->timestamp('source_checked_at')->nullable()->after('source_url');
            }
            if (! Schema::hasColumn('holiday_packages', 'book_from')) {
                $table->date('book_from')->nullable()->after('valid_to');
                $table->date('book_until')->nullable()->after('book_from');
                $table->unsignedSmallInteger('booking_cutoff_days')->nullable()->after('book_until');
            }
        });
    }

    public function down(): void
    {
        Schema::table('holiday_packages', function (Blueprint $table) {
            $table->dropColumn(['source_price', 'source_currency', 'source_url', 'source_checked_at', 'book_from', 'book_until', 'booking_cutoff_days']);
        });
    }
};
