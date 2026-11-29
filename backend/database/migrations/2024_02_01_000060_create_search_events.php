<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Searches by signed-in customers (flights, hotels, buses), used only for
 * the "Still planning your trip?" email, and only for people who agreed to
 * offers (users.marketing_consent). Rows older than 30 days are pruned by
 * notifications:abandoned-searches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('module', 20);
            $table->json('query');
            $table->string('summary', 191);
            $table->date('travel_date')->nullable();
            $table->timestamp('searched_at')->index();
            $table->timestamp('emailed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_events');
    }
};
