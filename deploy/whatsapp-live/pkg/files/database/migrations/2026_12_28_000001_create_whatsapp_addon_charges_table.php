<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per tenant per month for the paid WhatsApp add-on: taken from the
 * tenant's wallet, still due (wallet too low), or left for us to invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_addon_charges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->char('period', 7); // YYYY-MM
            $table->decimal('amount', 12, 2);
            $table->string('billing', 10); // wallet | invoice
            $table->string('status', 12); // charged | due | to_invoice | invoiced
            $table->unsignedBigInteger('wallet_ledger_entry_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('charged_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_addon_charges');
    }
};
