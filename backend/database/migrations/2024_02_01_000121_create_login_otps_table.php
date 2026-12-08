<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time sign-in codes ("Login with OTP"): a 6-digit code sent by email
 * and/or SMS that signs the account in without its password. Customers and
 * agents moved over from the old portal can use it on day one, before they
 * set a password here. Only a keyed hash of the code is stored; a code works
 * once, for a few minutes, and is thrown away after a few wrong tries.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('login_otps')) {
            return;
        }
        Schema::create('login_otps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('channels', 20); // email | sms | email,sms
            $table->char('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_otps');
    }
};
