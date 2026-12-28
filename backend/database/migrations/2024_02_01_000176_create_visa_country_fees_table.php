<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The embassy's own visa fee per destination country, for Indian passport holders
 * (Saravanan, 23 Dec 2026: show visa fee + FyndMyTrip charge + GST on every visa).
 * Filled from database/data/visa_country_fees.json (php artisan visa:import-country-fees),
 * then kept by the visa team in CRM → Visa fees by country. fee_inr is what the site shows;
 * fee_amount / fee_currency, source_url and checked_on record where it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visa_country_fees', function (Blueprint $table) {
            $table->id();
            $table->char('country_code', 2)->unique();
            $table->string('status', 16)->default('unconfirmed'); // fee | free | unconfirmed
            $table->string('visa_label', 191)->nullable();       // which visa the fee is for
            $table->decimal('fee_amount', 14, 2)->nullable();     // in the embassy's currency
            $table->char('fee_currency', 3)->nullable();
            $table->decimal('fee_inr', 12, 2)->nullable();        // shown on the site
            $table->decimal('fx_rate', 14, 6)->nullable();        // INR per 1 fee_currency when converted
            $table->string('source_url', 500)->nullable();
            $table->date('checked_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable();          // set when staff edit it in the CRM
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visa_country_fees');
    }
};
