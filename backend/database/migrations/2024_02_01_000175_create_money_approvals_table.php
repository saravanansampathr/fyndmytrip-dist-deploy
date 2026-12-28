<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-step money approval (Admin settings → Security & health → "Money needs
 * two approvals"). A staff login's money action (deposit approval, credit
 * limit, points, refund, settlement) is stored here instead of happening:
 * a checker (an accountant or manager login with the "Check money
 * requests" right) checks it, then a super admin gives the final approval,
 * and only then does the money move. Every step keeps who, when and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_approvals', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40)->index();             // wallet_deposit, credit_limit, loyalty_points, refund, failed_booking_refund, settlement_paid
            $table->string('subject_type', 40);              // offline_payment, user, booking, settlement
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('tenant_id')->nullable()->index();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('currency', 3)->default('INR');
            $table->string('summary', 255);
            $table->text('payload')->nullable();             // encrypted JSON: exactly what will be done
            $table->string('status', 20)->index();           // pending_check, pending_final, approved, rejected, failed
            $table->foreignId('requested_by_user_id')->index();
            $table->string('request_note', 500)->nullable();
            $table->foreignId('checked_by_user_id')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('check_note', 500)->nullable();
            $table->foreignId('approved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_note', 500)->nullable();
            $table->foreignId('rejected_by_user_id')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->string('result', 500)->nullable();
            $table->timestamps();
            $table->index(['kind', 'subject_type', 'subject_id', 'status'], 'money_approvals_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_approvals');
    }
};
