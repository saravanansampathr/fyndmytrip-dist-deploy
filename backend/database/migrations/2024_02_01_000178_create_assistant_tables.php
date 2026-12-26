<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The travel assistant's conversations (website, phone app, WhatsApp, voice
 * calls) and their messages. Messages are stored after the sensitive-data
 * guard has masked card numbers, OTPs, passwords and ID numbers, so the raw
 * values never reach the database or an AI provider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('channel', 20)->index();              // web, app, whatsapp, voice
            $table->string('external_ref', 100)->nullable()->index(); // hashed phone number or call id
            $table->foreignId('user_id')->nullable()->index();
            $table->string('language', 8)->default('en');
            $table->string('status', 20)->default('open')->index(); // open, handoff, closed
            $table->string('handoff_reason', 60)->nullable();
            $table->foreignId('lead_id')->nullable();
            $table->foreignId('support_ticket_id')->nullable();
            $table->foreignId('verified_booking_id')->nullable(); // booking the visitor proved is theirs
            $table->unsignedSmallInteger('failed_lookups')->default(0);
            $table->unsignedInteger('message_count')->default(0);
            $table->json('state')->nullable();                    // what the bot is waiting for (e.g. contact for handoff)
            $table->string('ip', 45)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->index();
            $table->string('role', 12);                           // user, assistant, staff
            $table->text('text');
            $table->string('intent', 40)->nullable();
            $table->json('meta')->nullable();                     // actions, masked kinds, injection flag, ai used
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
