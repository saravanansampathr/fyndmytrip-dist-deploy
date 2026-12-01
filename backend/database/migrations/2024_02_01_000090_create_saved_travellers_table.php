<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved travellers ("co-travellers"): a signed-in customer or agent keeps the
 * people they book for, with documents, so checkout fills in one tap.
 * Passport and ID numbers are stored encrypted (see SavedTraveller casts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_travellers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('title', 10)->nullable();
            $table->string('first_name', 80);
            $table->string('last_name', 80)->nullable();
            $table->string('gender', 15)->nullable();
            $table->date('dob')->nullable();
            $table->string('nationality', 2)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('passport_number')->nullable();
            $table->date('passport_issue_date')->nullable();
            $table->date('passport_expiry_date')->nullable();
            $table->string('passport_country', 2)->nullable();
            $table->string('document_type', 20)->nullable();
            $table->text('document_number')->nullable();
            $table->json('frequent_flyer')->nullable(); // [{airline:'6E', number:'123'}]
            $table->string('meal_preference', 30)->nullable();
            $table->string('seat_preference', 20)->nullable();
            $table->boolean('is_self')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_travellers');
    }
};
