<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amendment desk (Dec 31 2026, owner's ask): every change to a booking
 * (cancel all or some travellers or legs, date change, name correction,
 * baggage / meal / seat, void, no-show refund, changes on hold bookings,
 * anything else) is one amendment row. It is assigned to a staff member,
 * sent to the supplier (API, email or by hand), chased until the supplier
 * answers, quoted back to the traveller or agent, and settled with the
 * money recorded against it. See App\Domains\Amendments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('booking_id')->index();
            $table->string('reference', 30)->unique();
            $table->string('type', 30)->index();
            $table->string('status', 24)->default('requested')->index();
            $table->string('source', 24)->default('traveller');
            $table->json('passenger_ids')->nullable();
            $table->json('segment_ids')->nullable();
            $table->json('details')->nullable();
            $table->string('reason', 1000)->nullable();
            $table->foreignId('requested_by_user_id')->nullable();
            $table->foreignId('assigned_to_user_id')->nullable()->index();
            $table->timestamp('assigned_at')->nullable();

            $table->string('supplier_code', 40)->nullable();
            $table->string('supplier_channel', 10)->nullable(); // api | email | manual
            $table->string('supplier_ref', 100)->nullable();
            $table->timestamp('supplier_sent_at')->nullable();
            $table->timestamp('supplier_chased_at')->nullable();
            $table->unsignedSmallInteger('supplier_chase_count')->default(0);
            $table->timestamp('supplier_replied_at')->nullable();
            $table->timestamp('escalated_at')->nullable();

            $table->string('currency', 3)->default('INR');
            $table->decimal('supplier_charges', 12, 2)->nullable();
            $table->decimal('supplier_refund', 12, 2)->nullable();
            $table->decimal('our_fee', 12, 2)->nullable();
            $table->decimal('our_fee_gst', 12, 2)->nullable();
            $table->decimal('customer_pays', 12, 2)->nullable();
            $table->decimal('customer_refund', 12, 2)->nullable();
            $table->string('quote_note', 1000)->nullable();
            $table->timestamp('quote_sent_at')->nullable();
            $table->timestamp('quote_expires_at')->nullable();
            $table->string('customer_decision', 10)->nullable(); // accepted | declined
            $table->timestamp('customer_decided_at')->nullable();
            $table->foreignId('customer_decided_by_user_id')->nullable();

            $table->string('charge_method', 12)->nullable(); // wallet | collected | waived
            $table->string('charge_reference', 100)->nullable();
            $table->foreignId('refund_transaction_id')->nullable();
            $table->foreignId('wallet_ledger_entry_id')->nullable();
            $table->foreignId('debit_note_id')->nullable();
            $table->foreignId('credit_note_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by_user_id')->nullable();
            $table->string('closed_reason', 1000)->nullable();

            $table->foreignId('passenger_cancellation_id')->nullable()->index();
            $table->foreignId('support_ticket_id')->nullable()->index();
            $table->timestamps();

            $table->index(['status', 'supplier_sent_at']);
        });

        Schema::create('amendment_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('amendment_id')->index();
            $table->foreignId('user_id')->nullable();
            $table->string('kind', 12)->default('note');          // note | system | supplier | customer
            $table->string('visibility', 10)->default('internal'); // internal | customer
            $table->text('body');
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            // Cancelled, voided, reissued or no-show for this traveller, by
            // the amendment that did it (cancelled_at stays the date it happened).
            $table->string('amendment_status', 12)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_passengers', fn (Blueprint $t) => $t->dropColumn('amendment_status'));
        Schema::dropIfExists('amendment_notes');
        Schema::dropIfExists('amendments');
    }
};
