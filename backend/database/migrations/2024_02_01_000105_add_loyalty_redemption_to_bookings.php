<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points used at checkout: how many points a booking used and the
 * money they took off the total (Booking::recalculateTotal() subtracts it,
 * like a coupon). The ledger row for those points carries the booking id,
 * so cancelling an unpaid or refunded booking gives them back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_points_used')->default(0);
            $table->decimal('loyalty_discount', 12, 2)->default(0);
        });
        Schema::table('loyalty_points', function (Blueprint $table) {
            $table->index(['user_id', 'reason']);
            $table->index(['booking_id', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_points', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'reason']);
            $table->dropIndex(['booking_id', 'reason']);
        });
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['loyalty_points_used', 'loyalty_discount']);
        });
    }
};
