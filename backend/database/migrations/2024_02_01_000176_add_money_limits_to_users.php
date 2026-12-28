<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-login money limits for accountants and managers (Saravanan, Dec 23):
 * {"amount": 50000, "points": 5000}. Within the limit the login may approve
 * money actions itself; above it a super admin approves. Null = no limit set,
 * so everything goes to a super admin. See MoneyApprovalService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('money_limits')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('money_limits');
        });
    }
};
