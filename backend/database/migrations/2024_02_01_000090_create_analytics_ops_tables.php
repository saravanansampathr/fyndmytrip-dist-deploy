<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analytics & operations hub:
 *
 * - holiday_packages.pricing_mode + holiday_package_rates: a package is
 *   priced either at one fixed price, or by season — a price per month and
 *   price changes for date ranges (festivals, peak weeks), where a date
 *   range wins over its month.
 * - group_enquiries: group bookings for every service that has no
 *   dedicated group flow yet (bus, holidays, visa, cabs, cruises,
 *   activities, insurance and anything else). Flights and hotels keep
 *   their own group flows; the Group desk lists all three together.
 * - automation_rules / automation_runs: booking automations (rules with a
 *   trigger, conditions and an action) and the log of what they did. One
 *   run row per rule and subject, so an automation never acts twice on the
 *   same booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holiday_packages', function (Blueprint $table) {
            // fixed | seasonal
            $table->string('pricing_mode', 20)->default('fixed');
        });

        Schema::create('holiday_package_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('holiday_package_id')->constrained('holiday_packages')->cascadeOnDelete();
            $table->string('label', 120);
            // month | dates
            $table->string('rate_type', 10);
            $table->json('months')->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            // price (net per occupancy) | percent | amount
            $table->string('adjustment', 10)->default('percent');
            $table->decimal('adjustment_value', 12, 2)->default(0);
            $table->json('prices')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['holiday_package_id', 'rate_type']);
        });

        Schema::create('group_enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 20)->unique();
            $table->string('module', 20);
            $table->string('title', 191);
            $table->string('origin', 120)->nullable();
            $table->string('destination', 120)->nullable();
            $table->date('travel_date')->nullable();
            $table->date('return_date')->nullable();
            $table->unsignedInteger('adults')->default(0);
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('infants')->default(0);
            $table->decimal('budget_amount', 14, 2)->nullable();
            $table->string('currency', 3)->default('INR');
            $table->json('details')->nullable();
            $table->string('contact_name', 191);
            $table->string('contact_email', 191)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->text('remarks')->nullable();
            // new | quoted | accepted | confirmed | rejected | cancelled | expired
            $table->string('status', 20)->default('new');
            $table->string('priority', 10)->default('normal');
            $table->decimal('quoted_per_person', 14, 2)->nullable();
            $table->decimal('quoted_total', 14, 2)->nullable();
            $table->date('quote_valid_until')->nullable();
            $table->text('quote_remarks')->nullable();
            $table->foreignId('quoted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('booking_reference', 60)->nullable();
            $table->json('history')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->index(['module', 'created_at']);
        });

        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('trigger', 40);
            $table->json('conditions')->nullable();
            $table->string('action', 40);
            $table->json('action_params')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedInteger('actions_count')->default(0);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_rule_id')->nullable()->constrained('automation_rules')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('trigger', 40);
            $table->string('action', 40);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label', 191)->nullable();
            // done | skipped | failed | alert
            $table->string('outcome', 12);
            $table->string('message', 500)->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->timestamps();
            $table->unique(['automation_rule_id', 'subject_type', 'subject_id'], 'automation_runs_once');
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
        Schema::dropIfExists('group_enquiries');
        Schema::dropIfExists('holiday_package_rates');
        Schema::table('holiday_packages', fn (Blueprint $table) => $table->dropColumn('pricing_mode'));
    }
};
