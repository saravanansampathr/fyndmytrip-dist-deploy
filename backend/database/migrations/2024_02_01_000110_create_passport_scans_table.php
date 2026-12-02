<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passport uploads with auto-check. The file itself is stored encrypted on
 * the private disk; extracted and confirmed details are encrypted columns.
 * Each row carries delete_after so passports:purge can remove it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passport_scans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('token_hash', 64)->nullable();
            $table->unsignedBigInteger('booking_id')->nullable()->index();
            $table->string('module', 20)->nullable();
            $table->string('file_path', 191)->nullable();
            $table->string('mime', 60)->nullable();
            $table->unsignedInteger('size')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->string('status', 20)->default('unreadable');
            $table->string('source', 20)->default('device');
            $table->text('extracted')->nullable();
            $table->text('confirmed')->nullable();
            $table->json('checks')->nullable();
            $table->json('edited_fields')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('delete_after')->nullable()->index();
            $table->timestamps();
        });

        Schema::table('booking_passengers', function (Blueprint $table) {
            if (! Schema::hasColumn('booking_passengers', 'nationality')) {
                $table->string('nationality', 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passport_scans');
        Schema::table('booking_passengers', function (Blueprint $table) {
            if (Schema::hasColumn('booking_passengers', 'nationality')) {
                $table->dropColumn('nationality');
            }
        });
    }
};
