<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quotations: an agent/partner (or staff) picks flights, hotels, buses,
 * packages or any custom service, adds their own markup and shares a
 * branded quote link / PDF with the client, who accepts or declines online.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('code', 20)->unique();
            $table->string('token', 40)->unique();
            $table->string('title', 191);
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_email', 191)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->string('currency', 3)->default('INR');
            $table->text('notes')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('status', 20)->default('draft'); // draft, sent, viewed, accepted, declined, expired
            $table->decimal('net_total', 12, 2)->default(0);
            $table->decimal('markup_total', 12, 2)->default(0);
            $table->decimal('sell_total', 12, 2)->default(0);
            $table->unsignedInteger('view_count')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('viewed_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->text('customer_message')->nullable();
            $table->json('accepted_item_ids')->nullable();
            $table->timestamps();
        });
        Schema::create('quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('quotes')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('module', 20);
            $table->string('option_label', 40)->nullable(); // "Option A", "Day 1"...
            $table->string('title', 191);
            $table->string('subtitle', 255)->nullable();
            $table->json('details')->nullable(); // snapshot of the offer: segments, times, baggage, room…
            $table->date('travel_date')->nullable();
            $table->unsignedSmallInteger('pax')->default(1);
            $table->decimal('net_amount', 12, 2);
            $table->string('markup_type', 10)->default('fixed'); // fixed | percent
            $table->decimal('markup_value', 12, 2)->default(0);
            $table->decimal('markup_amount', 12, 2)->default(0);
            $table->decimal('sell_amount', 12, 2);
            $table->json('source')->nullable(); // supplier_code, external_id, search params, to book it later
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_items');
        Schema::dropIfExists('quotes');
    }
};
