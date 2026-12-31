<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner staff controls from the TripJack comparison (Dec 31 2026, gaps-4):
 *  - users.sub_role: a ready-made staff role (Accounts, Counter staff: quotes only,
 *    Counter staff: own bookings, Counter staff: all bookings) that sets the login's rights.
 *  - users.bookings_scope: 'own' shows a login only the bookings it made.
 *  - users.daily_booking_limit: the most a login may book in a day (null = no limit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('sub_role', 30)->nullable()->after('role');
            $table->string('bookings_scope', 8)->default('all')->after('sub_role');
            $table->decimal('daily_booking_limit', 12, 2)->nullable()->after('bookings_scope');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['sub_role', 'bookings_scope', 'daily_booking_limit']));
    }
};
