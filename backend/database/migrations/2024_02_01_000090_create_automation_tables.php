<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI & automation: workflow rules ("when this happens to a booking, do
 * that") and a log of every time a rule or the auto-ticketing robot acted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('trigger', 40)->index();
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->boolean('is_enabled')->default(false);
            $table->string('recipe', 60)->nullable();
            $table->unsignedInteger('run_count')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rule_id')->nullable()->index();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->string('kind', 30)->default('rule'); // rule | auto_ticketing | briefing
            $table->string('trigger', 40)->nullable();
            $table->string('outcome', 20); // done | failed | skipped
            $table->string('summary', 500)->nullable();
            $table->string('dedupe_key', 191)->nullable()->unique();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
    }
};
