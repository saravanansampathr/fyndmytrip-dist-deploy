<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp CRM, second part (docs/whatsapp/README.md):
 *  - numbers connected with Meta's Embedded Signup, including a number that
 *    stays on the WhatsApp Business app ("coexistence"), and their chat-history import;
 *  - who each chat is with: a traveller (pax) account or an agent;
 *  - agent teams and assignment;
 *  - broadcasts of approved templates to people who agreed to get offers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->string('contact_type', 12)->nullable()->after('user_id'); // customer, agent
            $table->foreignId('agent_tenant_id')->nullable()->after('contact_type')->index(); // the agent's company, when the chat is with an agent
            $table->foreignId('team_id')->nullable()->after('assigned_to_user_id')->index();
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            // cloud: sent or received through the CRM; phone: typed on the WhatsApp Business app;
            // history: copied from the app's last 6 months when the number was connected.
            $table->string('origin', 10)->default('cloud')->after('direction');
            $table->timestamp('sent_at')->nullable()->after('status_at'); // when it really happened (history keeps the original time)
        });

        Schema::create('whatsapp_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gateway_config_id')->unique();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('waba_id', 32);
            $table->string('phone_number_id', 32);
            $table->string('display_phone_number', 32)->nullable();
            $table->boolean('coexistence')->default(false); // the number also stays on the WhatsApp Business app
            $table->string('status', 20)->default('connected'); // connected, offboarded
            $table->foreignId('connected_by_user_id')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->string('contacts_sync_request_id', 64)->nullable();
            $table->string('history_sync_request_id', 64)->nullable();
            $table->unsignedTinyInteger('history_progress')->default(0); // 0-100, from Meta's history webhooks
            $table->timestamp('history_done_at')->nullable();
            $table->string('history_error', 255)->nullable(); // e.g. the business declined sharing history in the app
            $table->unsignedInteger('contacts_imported')->default(0);
            $table->unsignedInteger('messages_imported')->default(0);
            $table->timestamps();
        });

        // Names from the business phone's address book (coexistence contact sync).
        Schema::create('whatsapp_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable();
            $table->string('wa_id', 20);
            $table->string('name', 120)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'wa_id'], 'whatsapp_contacts_tenant_number');
        });

        Schema::create('whatsapp_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->string('name', 80);
            $table->boolean('auto_assign')->default(true); // hand new chats to members in turn
            $table->foreignId('last_assigned_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->foreignId('user_id')->index();
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
        });

        Schema::create('whatsapp_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->index();
            $table->foreignId('gateway_config_id');
            $table->string('name', 120);
            $table->string('template_key', 60);       // key in config/whatsapp_templates.php
            $table->json('audience')->nullable();     // filters: contact_type, active_days, booked
            $table->json('values')->nullable();       // fixed values for the template's placeholders
            $table->string('status', 20)->default('draft'); // draft, scheduled, sending, done, cancelled
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->foreignId('created_by_user_id')->nullable();
            $table->foreignId('started_by_user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_broadcast_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_id')->index();
            $table->foreignId('conversation_id');
            $table->string('wa_id', 20);
            $table->string('status', 12)->default('pending'); // pending, sent, failed, skipped
            $table->string('wa_message_id', 128)->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['broadcast_id', 'wa_id']);
            $table->index(['broadcast_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_broadcast_recipients');
        Schema::dropIfExists('whatsapp_broadcasts');
        Schema::dropIfExists('whatsapp_team_members');
        Schema::dropIfExists('whatsapp_teams');
        Schema::dropIfExists('whatsapp_contacts');
        Schema::dropIfExists('whatsapp_connections');
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn(['origin', 'sent_at']);
        });
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropColumn(['contact_type', 'agent_tenant_id', 'team_id']);
        });
    }
};
