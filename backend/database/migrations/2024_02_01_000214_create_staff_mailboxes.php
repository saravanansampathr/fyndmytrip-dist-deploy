<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff mailbox inside the CRM login (Dec 31 2026): one webmail account per login,
 * read and sent from the portal through IMAP and SMTP. The password is stored
 * encrypted (APP_KEY) and never sent back to any screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('email', 191);
            $table->string('display_name', 120)->nullable();
            $table->string('username', 191);
            $table->text('password_encrypted');
            $table->string('imap_host', 191);
            $table->unsignedSmallInteger('imap_port')->default(993);
            $table->string('imap_encryption', 10)->default('ssl');
            $table->string('smtp_host', 191);
            $table->unsignedSmallInteger('smtp_port')->default(465);
            $table->string('smtp_encryption', 10)->default('ssl');
            $table->text('signature')->nullable();
            $table->foreignId('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_mailboxes');
    }
};
