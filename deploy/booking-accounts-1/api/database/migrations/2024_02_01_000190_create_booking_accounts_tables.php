<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking activity and accounts (Dec 26).
 *
 * supplier_call_logs: every hold / confirm / cancel / retrieve call to a
 * supplier, with how long the supplier took to answer and whether it
 * worked. Linked to a booking through the supplier's booking reference
 * (the booking row does not exist yet when the hold is made).
 *
 * supplier_settlements: the supplier side of a booking's money. A "cost"
 * row when the booking is confirmed (what we owe or paid the supplier), a
 * "refund" row when it is cancelled with the supplier (what the supplier
 * should give back, then what it actually gave back and when), and a
 * "charge" row for a fee the supplier keeps (date change, cancellation).
 * These are records for the accounts, not money movements: nothing here
 * pays anyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_call_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('booking_id')->nullable()->index();
            $table->string('supplier_code', 40)->index();
            $table->string('action', 20);                       // hold, confirm, cancel, retrieve
            $table->string('supplier_booking_ref', 120)->nullable()->index();
            $table->string('external_id', 191)->nullable();
            $table->boolean('success')->default(true);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('booking_id')->index();
            $table->string('supplier_code', 40)->index();
            $table->string('kind', 20);                         // cost, refund, charge
            $table->string('status', 20)->index();              // expected, settled, disputed, written_off
            $table->string('currency', 3)->default('INR');
            $table->decimal('expected_amount', 14, 2)->default(0);
            $table->decimal('settled_amount', 14, 2)->nullable();
            $table->boolean('is_estimate')->default(false);     // expected_amount was worked out by us, not given by the supplier
            $table->string('reference', 191)->nullable();       // supplier credit note / refund id / UTR
            $table->date('expected_on')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable();
            $table->foreignId('settled_by_user_id')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamp('reminded_at')->nullable();       // last overdue reminder to the supplier
            $table->timestamps();
            $table->index(['kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_settlements');
        Schema::dropIfExists('supplier_call_logs');
    }
};
