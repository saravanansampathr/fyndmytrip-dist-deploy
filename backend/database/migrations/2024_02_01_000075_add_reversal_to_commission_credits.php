<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commission taken back when a booking is cancelled or refunded, by any
 * route (traveller self-service, partner API, staff status change, staff
 * refund, failed-booking refund). Recorded on the credit itself so it is
 * reversed exactly once and stops counting towards the partner's TDS
 * threshold for the year.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_credits', function (Blueprint $table) {
            $table->timestamp('reversed_at')->nullable();
            $table->decimal('reversed_amount', 12, 2)->nullable();
            $table->unsignedBigInteger('reversal_ledger_entry_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commission_credits', fn (Blueprint $t) => $t->dropColumn(['reversed_at', 'reversed_amount', 'reversal_ledger_entry_id']));
    }
};
