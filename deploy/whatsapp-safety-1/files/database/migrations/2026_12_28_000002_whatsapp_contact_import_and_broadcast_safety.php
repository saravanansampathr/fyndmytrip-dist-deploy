<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contact import and safer broadcasts:
 *  - how a contact agreed to get offers (from an import, the website, a chat);
 *  - a broadcast can send a small test batch first and wait for "Continue";
 *  - a broadcast pauses itself (with the reason shown) when the number's
 *    quality with Meta drops or too many messages fail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->string('marketing_opt_in_source', 120)->nullable()->after('marketing_opt_in_at');
        });
        Schema::table('whatsapp_broadcasts', function (Blueprint $table) {
            $table->unsignedInteger('test_size')->nullable()->after('failed');
            $table->timestamp('test_passed_at')->nullable()->after('test_size');
            $table->string('paused_reason', 250)->nullable()->after('test_passed_at');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_broadcasts', function (Blueprint $table) {
            $table->dropColumn(['test_size', 'test_passed_at', 'paused_reason']);
        });
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropColumn('marketing_opt_in_source');
        });
    }
};
