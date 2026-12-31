<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notifications behind the bell in the portal header (Dec 31 2026, gaps-2):
 * one row per person per event (booking status, payments, deposits, money approvals,
 * KYC, credit, support tickets, GST and TDS, staff alerts), read or unread, with the
 * page it opens. Written by InAppNotifier; old read rows are pruned after 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('tenant_id')->nullable();
            $table->string('type', 40);
            $table->string('title', 150);
            $table->string('body', 500)->nullable();
            $table->string('link', 255)->nullable();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at', 'id']);
            $table->index(['user_id', 'type', 'subject_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
