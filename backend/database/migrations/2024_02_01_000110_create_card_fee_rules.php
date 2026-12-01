<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * International card markup: card payments made with a card issued outside
 * India (Stripe) cost us far more in gateway and FX fees than domestic
 * cards/UPI, so a separate margin is added when the customer picks
 * "International card". Admin sets it per service and per charge currency
 * (CardFeeService picks the most specific active rule).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('card_fee_rules')) {
            Schema::create('card_fee_rules', function (Blueprint $table) {
                $table->id();
                $table->string('payment_method', 30)->default('international_card');
                // NULL = every service / every currency.
                $table->string('module', 20)->nullable();
                $table->char('currency', 3)->nullable();
                // all | b2c | b2b
                $table->string('audience', 10)->default('all');
                $table->decimal('percent', 6, 3)->default(0);
                $table->decimal('fixed_amount', 12, 2)->default(0);
                $table->decimal('min_fee', 12, 2)->default(0);
                $table->decimal('max_fee', 12, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 190)->nullable();
                $table->timestamps();
                $table->index(['payment_method', 'is_active']);
            });

            // A starting point the admin can change: Stripe charges roughly
            // 3% + FX on cards issued abroad.
            DB::table('card_fee_rules')->insert([
                'payment_method' => 'international_card', 'module' => null, 'currency' => null, 'audience' => 'all',
                'percent' => 3.5, 'fixed_amount' => 0, 'min_fee' => 0, 'max_fee' => null, 'is_active' => true,
                'notes' => 'Default for every service and currency. Change it in Payments → International card markup.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if (! Schema::hasColumn('payment_transactions', 'card_fee')) {
            Schema::table('payment_transactions', function (Blueprint $table) {
                $table->decimal('card_fee', 12, 2)->default(0)->after('amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_transactions', 'card_fee')) {
            Schema::table('payment_transactions', fn (Blueprint $t) => $t->dropColumn('card_fee'));
        }
        Schema::dropIfExists('card_fee_rules');
    }
};
