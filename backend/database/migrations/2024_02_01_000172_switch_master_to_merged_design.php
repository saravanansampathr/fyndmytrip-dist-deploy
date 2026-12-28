<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FyndMyTrip's own site moves from template 101 (D01 Signature) to 103, the D11 + D04
 * merged design Saravanan approved on 19 Dec 2026. Only the master tenant, and only when
 * it still shows 101 or no template; a template an admin picked since is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenants')->where('type', 'master')
            ->where(fn ($q) => $q->whereNull('template_id')->orWhere('template_id', 101))
            ->update(['template_id' => 103]);
    }

    public function down(): void
    {
        DB::table('tenants')->where('type', 'master')->where('template_id', 103)->update(['template_id' => 101]);
    }
};
