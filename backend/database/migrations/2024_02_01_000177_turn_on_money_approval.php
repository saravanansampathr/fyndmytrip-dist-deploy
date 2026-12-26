<?php

use App\Domains\Settings\Services\SettingsService;
use Illuminate\Database\Migrations\Migration;

/**
 * Money approval starts switched ON (Saravanan, Dec 23: "Lets not take
 * risk. Approval starts switched on"). Staff money actions then wait for an
 * accountant / manager within their limit, or a super admin. A super admin
 * can switch it off again on the Money approvals page.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(SettingsService::class)->put('security', ['two_step_money_approval' => true]);
    }

    public function down(): void
    {
        app(SettingsService::class)->put('security', ['two_step_money_approval' => false]);
    }
};
