<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing for partners:
 *  - margin and commission rules can target an airline, bus operator or
 *    hotel ("product_codes", comma separated);
 *  - commission rules can target one account or one supplier;
 *  - own_markup_rules: what an agent / white-label / API partner adds on
 *    top for THEIR customer (shown on the customer invoice, kept by them,
 *    never charged by the platform).
 * Numbered 070 so it never collides with the open branches' 060s.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('markup_rules', function (Blueprint $table) {
            $table->string('product_codes', 500)->nullable();
        });
        Schema::table('commission_rules', function (Blueprint $table) {
            $table->unsignedBigInteger('target_tenant_id')->nullable()->index();
            $table->string('supplier_code', 50)->nullable();
            $table->string('product_codes', 500)->nullable();
        });
        Schema::create('own_markup_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->string('module', 30)->nullable();
            $table->string('product_codes', 500)->nullable();
            $table->string('rule_type', 30);
            $table->decimal('value', 12, 2);
            $table->dateTime('valid_from')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('own_markup_rules');
        Schema::table('commission_rules', fn (Blueprint $t) => $t->dropColumn(['target_tenant_id', 'supplier_code', 'product_codes']));
        Schema::table('markup_rules', fn (Blueprint $t) => $t->dropColumn('product_codes'));
    }
};
