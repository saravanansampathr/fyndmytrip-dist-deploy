<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp CRM (wa.fyndmytrip.com): one conversation per customer number
 * per WhatsApp business number, every message in and out, and the Meta
 * template approvals per account. See docs/whatsapp/README.md.
 *
 * The business number itself (phone number id, access token, app secret)
 * is a Notification gateway row: channel whatsapp, provider meta_cloud,
 * sender_id = Meta phone number id. A white-label partner can connect its
 * own number the same way, so every tenant can have its own number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('gateway_config_id')->nullable()->index(); // the business number it came in on
            $table->string('wa_id', 20);                     // customer number, digits with country code
            $table->string('profile_name', 120)->nullable(); // the name the customer set in WhatsApp
            $table->foreignId('user_id')->nullable()->index(); // matched account, if any
            $table->foreignId('lead_id')->nullable();
            $table->foreignId('booking_id')->nullable()->index(); // booking the chat is about (set by bot or agent)
            $table->string('status', 20)->default('open')->index(); // open, waiting_agent, closed
            $table->boolean('bot_active')->default(true);   // false once an agent takes over
            $table->foreignId('assigned_to_user_id')->nullable()->index();
            $table->string('bot_state', 40)->nullable();     // what the bot asked last (awaiting_booking_code...)
            $table->timestamp('last_inbound_at')->nullable(); // starts Meta's 24-hour reply window
            $table->timestamp('last_message_at')->nullable()->index();
            $table->string('last_message_preview', 160)->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('opted_out_at')->nullable();   // customer sent STOP: no marketing, no bot pushes
            $table->timestamp('marketing_opt_in_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'wa_id'], 'whatsapp_conversations_tenant_number');
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->index();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('direction', 3);                  // in, out
            $table->string('wa_message_id', 128)->nullable()->unique(); // Meta's id; makes webhook retries harmless
            $table->string('type', 20);                      // text, template, interactive, button, image, document, location, audio, video, sticker, unsupported
            $table->text('body')->nullable();                // shown in the inbox as plain text, never as HTML
            $table->string('template_name', 120)->nullable();
            $table->string('event', 60)->nullable();         // booking_confirmed, bot_menu, agent_reply...
            $table->string('media_id', 128)->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->string('status', 20)->default('queued'); // queued, sent, delivered, read, failed, received
            $table->string('error', 500)->nullable();
            $table->foreignId('sent_by_user_id')->nullable(); // agent who wrote it
            $table->foreignId('booking_id')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'id']);
        });

        Schema::create('whatsapp_template_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_config_id')->index();  // which business account it was sent to
            $table->foreignId('tenant_id')->nullable();
            $table->string('name', 120);
            $table->string('language', 10)->default('en');
            $table->string('category', 20);
            $table->string('status', 20)->default('not_submitted'); // not_submitted, pending, approved, rejected, paused, disabled
            $table->string('meta_template_id', 64)->nullable();
            $table->string('rejected_reason', 255)->nullable();
            $table->string('body_hash', 64)->nullable();       // text that was submitted, to see when it changed since
            $table->foreignId('submitted_by_user_id')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('status_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['gateway_config_id', 'name', 'language'], 'whatsapp_template_approvals_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_template_approvals');
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_conversations');
    }
};
