<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner gateways: each white-label / API partner chooses, separately for
 * payments, SMS, WhatsApp and email, whether to use the platform's
 * gateway or its own account (choice kept in tenants.config.gateways).
 *  - *_gateway_configs.verified_at / last_test_*: own keys must pass a
 *    live test call before they can be switched on;
 *  - payment_transactions.gateway_config_id / collected_by: which keys
 *    actually took the money, so webhooks, refunds and settlement use the
 *    same account even if the partner changes keys later;
 *  - gateway_settlements: one row per gateway payment on a partner site:
 *    who collected it and what the partner owes the platform (the
 *    booking price when the partner collected it on its own gateway, or
 *    the platform's collection fee when we collected it).
 * Numbered 075 to stay clear of other open branches.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['payment_gateway_configs', 'notification_gateway_configs'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('last_tested_at')->nullable();
                $table->string('last_test_status', 20)->nullable();
                $table->string('last_test_message', 300)->nullable();
            });
        }

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('gateway_config_id')->nullable()->index();
            $table->string('collected_by', 20)->nullable();
        });

        Schema::create('gateway_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('booking_id')->index();
            $table->unsignedBigInteger('payment_transaction_id')->unique();
            $table->string('collected_by', 20); // platform | partner
            $table->boolean('simulated')->default(false);
            $table->string('gateway', 30)->nullable();
            $table->string('currency', 3)->default('INR');
            $table->decimal('gross_amount', 14, 2);
            $table->decimal('fee_percent', 6, 3)->default(0);
            $table->decimal('fee_amount', 14, 2)->default(0);
            $table->decimal('partner_owes', 14, 2)->default(0);
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->string('settlement_method', 20); // wallet | invoice
            $table->string('status', 20); // none | settled | due | reversed
            $table->unsignedBigInteger('wallet_ledger_entry_id')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });

        // Partners that already had their own active payment keys kept
        // using them before this change: keep that working (mode "own",
        // keys treated as checked) instead of silently moving them to ours.
        $now = now();
        $tenants = DB::table('tenants')->where('type', '!=', 'master')->get(['id', 'config']);
        foreach ($tenants as $tenant) {
            $config = json_decode((string) $tenant->config, true) ?: [];
            $changed = false;
            foreach (['payment' => 'payment_gateway_configs', 'sms' => 'notification_gateway_configs', 'whatsapp' => 'notification_gateway_configs', 'email' => 'notification_gateway_configs'] as $kind => $table) {
                $q = DB::table($table)->where('tenant_id', $tenant->id)->where('is_active', true);
                if ($table === 'notification_gateway_configs') {
                    $q->where('channel', $kind);
                } else {
                    $q->whereIn('gateway', ['razorpay', 'stripe']);
                }
                if ($q->exists()) {
                    (clone $q)->update(['verified_at' => $now, 'last_test_status' => 'ok', 'last_test_message' => 'In use before partner gateway choice was added.']);
                    $config['gateways'][$kind]['mode'] = 'own';
                    $changed = true;
                }
            }
            if ($changed) {
                DB::table('tenants')->where('id', $tenant->id)->update(['config' => json_encode($config)]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_settlements');
        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropIndex(['gateway_config_id']);
            $table->dropColumn(['gateway_config_id', 'collected_by']);
        });
        foreach (['payment_gateway_configs', 'notification_gateway_configs'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropColumn(['verified_at', 'last_tested_at', 'last_test_status', 'last_test_message']);
            });
        }
    }
};
