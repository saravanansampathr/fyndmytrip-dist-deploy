<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment charges and payment offers (Saravanan, 2026-12-28).
 *
 * payment_charge_rules: what the payment gateway keeps (MDR) per gateway and
 *   payment method, separately for direct customers (B2C) and partners (B2B).
 *   When "customer pays" is on for that audience (Admin → Payment charges),
 *   the final payment page adds a "Payment charge" line worked out so that we
 *   still receive the exact fare. UPI and RuPay debit cards are never charged
 *   (Government of India notification of 14 Sep 2026 under s.10A of the
 *   Payment and Settlement Systems Act, and NPCI's UPI MDR rules), whatever a
 *   rule says.
 *
 * payment_offers: the offers listed on the payment page, the way other travel
 *   sites list bank, wallet and UPI offers: a code we fund, an offer the
 *   gateway (Razorpay Offers / Cashfree Offers) checks and applies, cashback
 *   to the FyndMyTrip wallet after a verified payment, or an offer the wallet
 *   or bank runs itself (shown for information only).
 *
 * coupons get the extra conditions those offers need (first booking only, a
 * cap on percentage discounts, a payment method lock, a title and terms).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_charge_rules')) {
            Schema::create('payment_charge_rules', function (Blueprint $table) {
                $table->id();
                // NULL = every gateway that can be checked (Razorpay, Cashfree).
                $table->string('gateway', 20)->nullable();
                // credit_card | debit_card | netbanking | wallet (upi / rupay never charged)
                $table->string('payment_method', 30);
                // NULL = every service.
                $table->string('module', 20)->nullable();
                // b2c | b2b
                $table->string('audience', 10)->default('b2c');
                // What the gateway keeps, in % of the amount it takes (before GST).
                $table->decimal('percent', 6, 3)->default(0);
                $table->decimal('fixed_amount', 12, 2)->default(0);
                $table->decimal('min_fee', 12, 2)->default(0);
                $table->decimal('max_fee', 12, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 190)->nullable();
                $table->timestamps();
                $table->index(['payment_method', 'audience', 'is_active']);
            });
        }

        if (! Schema::hasTable('payment_offers')) {
            Schema::create('payment_offers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
                $table->string('title', 120);
                $table->string('description', 255)->nullable();
                $table->text('terms')->nullable();
                // Shown on the offer card (copy / apply). For "code" offers it is the coupon code.
                $table->string('code', 45)->nullable();
                // code | gateway | cashback | provider
                $table->string('kind', 20)->default('code');
                // any | credit_card | debit_card | card | netbanking | wallet | upi | emi | paylater
                $table->string('payment_method', 20)->default('any');
                // Wallet app (paytm, phonepe, amazonpay, mobikwik, ...) or bank (HDFC, ICICI, ...).
                $table->string('provider', 60)->nullable();
                $table->json('card_networks')->nullable();
                $table->json('bin_prefixes')->nullable();
                // flat | percentage
                $table->string('value_type', 12)->default('flat');
                $table->decimal('value', 12, 2)->default(0);
                $table->decimal('max_reward', 12, 2)->nullable();
                $table->decimal('min_amount', 12, 2)->default(0);
                $table->json('modules')->nullable();
                // all | b2c | b2b
                $table->string('audience', 10)->default('b2c');
                $table->boolean('first_booking_only')->default(false);
                // Razorpay offer id and / or Cashfree offer code, for "gateway" offers.
                $table->string('razorpay_offer_id', 60)->nullable();
                $table->string('cashfree_offer_code', 60)->nullable();
                $table->unsignedInteger('max_uses_total')->nullable();
                $table->unsignedSmallInteger('max_uses_per_user')->nullable();
                $table->dateTime('valid_from')->nullable();
                $table->dateTime('valid_to')->nullable();
                $table->unsignedSmallInteger('priority')->default(10);
                // draft | active | paused
                $table->string('status', 12)->default('draft');
                $table->timestamps();
                $table->index(['status', 'payment_method']);
            });
        }

        if (! Schema::hasTable('payment_offer_claims')) {
            Schema::create('payment_offer_claims', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_offer_id')->constrained('payment_offers')->cascadeOnDelete();
                $table->unsignedBigInteger('booking_id')->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('payment_transaction_id')->nullable();
                $table->decimal('amount', 12, 2)->default(0);
                // credited | discounted | not_eligible | info
                $table->string('status', 20);
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('wallet_entry_id')->nullable();
                $table->json('paid_with')->nullable();
                $table->timestamps();
                $table->unique(['payment_offer_id', 'booking_id']);
            });
        }

        Schema::table('coupons', function (Blueprint $table) {
            if (! Schema::hasColumn('coupons', 'title')) {
                $table->string('title', 120)->nullable();
            }
            if (! Schema::hasColumn('coupons', 'terms')) {
                $table->text('terms')->nullable();
            }
            if (! Schema::hasColumn('coupons', 'first_booking_only')) {
                $table->boolean('first_booking_only')->default(false);
            }
            if (! Schema::hasColumn('coupons', 'max_discount')) {
                $table->decimal('max_discount', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('coupons', 'payment_methods')) {
                $table->json('payment_methods')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            foreach (['title', 'terms', 'first_booking_only', 'max_discount', 'payment_methods'] as $c) {
                if (Schema::hasColumn('coupons', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::dropIfExists('payment_offer_claims');
        Schema::dropIfExists('payment_offers');
        Schema::dropIfExists('payment_charge_rules');
    }
};
