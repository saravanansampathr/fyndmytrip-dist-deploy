<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ID cards and business cards for staff, agents, sub-agents and partner
 * users. One row per user with the details printed on the card (the name,
 * email, phone and company come from the user and tenant). verify_token is
 * what the QR code on an ID card points to: /verify-card/{token} shows
 * whether the card is still valid without signing in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('staff_cards')) {
            return;
        }
        Schema::create('staff_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('employee_code', 40)->nullable();
            $table->string('designation', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->string('emergency_phone', 30)->nullable();
            $table->string('card_phone', 30)->nullable();
            $table->string('card_email', 191)->nullable();
            $table->string('website', 191)->nullable();
            $table->string('office_address', 300)->nullable();
            $table->string('linkedin', 191)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->date('joined_on')->nullable();
            $table->date('valid_until')->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('verify_token', 64)->unique();
            $table->boolean('is_revoked')->default(false);
            $table->json('design')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_cards');
    }
};
