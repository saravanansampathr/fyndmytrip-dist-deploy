<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leads from the website: who asked for a holiday itinerary, a visa checklist
 * or started a visa application, with the holiday or country it was for.
 * marketing_consent is the separate, unticked "Send me deals and offers" box
 * (DPDP Act: promotions only with that consent). CRM → Leads lists them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('source', 40)->index();         // holiday_itinerary, visa_checklist, visa_apply
            $table->string('subject', 191)->nullable();    // package name or country name
            $table->string('subject_ref', 100)->nullable(); // package slug or country code
            $table->string('name', 191);
            $table->string('email', 191)->index();
            $table->string('phone', 30)->nullable();
            $table->boolean('marketing_consent')->default(false);
            $table->timestamp('consent_at')->nullable();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_leads');
    }
};
