<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelling some of a booking's travellers (30 Dec 2026, owner's choice:
 * travellers and agents do it online, staff confirm the refund with the
 * supplier). One row per request; the travellers it covers point back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passenger_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('booking_id')->index();
            $table->json('passenger_ids');
            $table->foreignId('requested_by_user_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->decimal('estimate_amount', 12, 2)->default(0);
            $table->string('refund_to', 10)->default('wallet');
            $table->string('status', 12)->default('requested')->index(); // requested, confirmed, rejected
            $table->decimal('confirmed_amount', 12, 2)->nullable();
            $table->foreignId('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('refund_transaction_id')->nullable();
            $table->timestamps();
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            $table->foreignId('cancellation_id')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::table('refund_transactions', function (Blueprint $table) {
            $table->foreignId('passenger_cancellation_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('refund_transactions', fn (Blueprint $t) => $t->dropColumn('passenger_cancellation_id'));
        Schema::table('booking_passengers', fn (Blueprint $t) => $t->dropColumn(['cancellation_id', 'cancelled_at']));
        Schema::dropIfExists('passenger_cancellations');
    }
};
