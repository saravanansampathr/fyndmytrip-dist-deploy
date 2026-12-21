<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holiday enquiries in the CRM: "email me this package" requests and
 * customisation requests (places added or removed, more or fewer days),
 * so the holiday desk can send a revised quote and confirm the booking.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holiday_enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('holiday_package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 20)->unique();
            $table->string('kind', 20)->default('details'); // details | customise
            $table->string('status', 20)->default('new');   // new | quoted | confirmed | closed
            $table->string('package_name')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 20)->nullable();
            $table->date('travel_date')->nullable();
            $table->unsignedSmallInteger('adults')->nullable();
            $table->unsignedSmallInteger('children')->nullable();
            $table->unsignedSmallInteger('original_nights')->nullable();
            $table->unsignedSmallInteger('requested_nights')->nullable();
            $table->json('requested_changes')->nullable();
            $table->text('message')->nullable();
            $table->text('staff_note')->nullable();
            $table->decimal('quoted_amount', 12, 2)->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_enquiries');
    }
};
