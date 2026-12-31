<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bookings and reports from the TripJack comparison (Dec 31 2026, gaps-3):
 *  - saved_filters: a login's own named filters on a list page (Manage bookings first).
 *  - report_downloads: the download centre. Each request gets a reference (DL…), a status
 *    and its file, so a login can see and download what it asked for earlier.
 *  - booking_passengers: ticket number, PAN (encrypted) and EMD numbers per traveller.
 *  - bookings.supplier_pcc: the supplier office / PCC the booking was made in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_filters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index();
            $table->string('page', 40);
            $table->string('name', 60);
            $table->json('filters');
            $table->timestamps();
            $table->unique(['user_id', 'page', 'name']);
        });

        Schema::create('report_downloads', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->foreignId('user_id')->index();
            $table->foreignId('tenant_id')->nullable();
            $table->string('kind', 40);
            $table->json('params')->nullable();
            $table->string('status', 12)->default('ready'); // ready | failed
            $table->unsignedInteger('rows')->default(0);
            $table->string('file_path')->nullable();
            $table->string('filename')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            $table->string('ticket_number', 40)->nullable()->after('seat_number');
            $table->text('pan')->nullable()->after('ticket_number');
            $table->json('emd_numbers')->nullable()->after('pan');
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->string('supplier_pcc', 20)->nullable()->after('supplier_booking_ref');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $t) => $t->dropColumn('supplier_pcc'));
        Schema::table('booking_passengers', fn (Blueprint $t) => $t->dropColumn(['ticket_number', 'pan', 'emd_numbers']));
        Schema::dropIfExists('report_downloads');
        Schema::dropIfExists('saved_filters');
    }
};
