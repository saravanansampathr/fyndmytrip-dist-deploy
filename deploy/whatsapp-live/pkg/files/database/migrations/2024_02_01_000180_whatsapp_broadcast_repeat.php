<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regular offers: a broadcast can repeat every week or month. When one round
 * has gone out, the next round is scheduled for the same people filters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_broadcasts', function (Blueprint $table) {
            $table->string('repeat', 10)->default('none')->after('values'); // none | weekly | monthly
            $table->unsignedBigInteger('repeat_of_id')->nullable()->after('repeat')->index(); // first broadcast of the series
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_broadcasts', function (Blueprint $table) {
            $table->dropIndex(['repeat_of_id']);
            $table->dropColumn(['repeat', 'repeat_of_id']);
        });
    }
};
