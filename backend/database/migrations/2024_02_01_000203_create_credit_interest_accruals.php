<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interest on overdue partner credit (the Partner terms: credit not paid by its
 * due date carries interest at 18% a year, 1.5% a month, from the due date until
 * it is paid). One row per wallet per overdue day, written by the nightly
 * credit:accrue-interest job. Nothing is taken from anyone here: staff charge
 * what has built up to the partner's wallet (money approvals apply) or waive it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_interest_accruals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained('wallets')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->date('accrued_on');
            $table->date('due_date');
            $table->decimal('overdue_amount', 12, 2);
            $table->decimal('rate_percent', 5, 2);
            $table->decimal('amount', 12, 2);
            $table->timestamp('charged_at')->nullable();
            $table->foreignId('wallet_ledger_entry_id')->nullable();
            $table->timestamp('waived_at')->nullable();
            $table->foreignId('settled_by_user_id')->nullable();
            $table->string('waive_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['wallet_id', 'accrued_on']);
            $table->index(['wallet_id', 'charged_at', 'waived_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_interest_accruals');
    }
};
