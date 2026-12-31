<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner API, before the first partner (docs/partner-api/ROADMAP.md, items 1-3):
 *  - environment: a key is a test key (demo server) or a live key (live server).
 *  - allowed_ips: optional list of the partner's server addresses (IPs or CIDR ranges).
 *  - partner_idempotency_keys: the first answer to a hold, confirm or cancel,
 *    kept for a day so a resent request with the same Idempotency-Key gets it
 *    back instead of booking or paying twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_partner_credentials', function (Blueprint $table) {
            $table->string('environment', 10)->default('live')->after('allowed_domain');
            $table->json('allowed_ips')->nullable()->after('environment');
        });

        Schema::create('partner_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_partner_credential_id')->constrained('api_partner_credentials')->cascadeOnDelete();
            $table->string('idempotency_key', 255);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->mediumText('response_body')->nullable();
            $table->timestamps();

            $table->unique(['api_partner_credential_id', 'idempotency_key'], 'partner_idem_unique');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_idempotency_keys');
        Schema::table('api_partner_credentials', function (Blueprint $table) {
            $table->dropColumn(['environment', 'allowed_ips']);
        });
    }
};
