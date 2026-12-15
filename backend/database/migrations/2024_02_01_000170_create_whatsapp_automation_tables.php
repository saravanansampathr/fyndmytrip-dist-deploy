<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp automations:
 *  - whatsapp_template_statuses: Meta's review status of each template per
 *    connected WhatsApp account (platform or a partner's own).
 *  - whatsapp_opt_outs: numbers that replied STOP. Only a hash of the number
 *    is kept, so the list can be checked without storing phone numbers.
 *  - notification_logs.delivered_at / read_at: Meta's delivery receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_template_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_config_id')->constrained('notification_gateway_configs')->cascadeOnDelete();
            $table->string('event', 60);
            $table->string('name', 120);
            $table->string('meta_template_id', 40)->nullable();
            $table->string('status', 30)->default('PENDING');
            $table->string('category', 30)->nullable();
            $table->string('rejected_reason', 255)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway_config_id', 'event']);
        });

        Schema::create('whatsapp_opt_outs', function (Blueprint $table) {
            $table->id();
            $table->char('phone_hash', 64)->unique();
            $table->string('scope', 20)->default('marketing'); // marketing | all
            $table->string('source', 30)->default('reply_stop');
            $table->timestamps();
        });

        Schema::table('notification_logs', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable()->after('sent_at');
            $table->timestamp('read_at')->nullable()->after('delivered_at');
            $table->index('provider_message_id');
        });
    }

    public function down(): void
    {
        Schema::table('notification_logs', function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn(['delivered_at', 'read_at']);
        });
        Schema::dropIfExists('whatsapp_opt_outs');
        Schema::dropIfExists('whatsapp_template_statuses');
    }
};
