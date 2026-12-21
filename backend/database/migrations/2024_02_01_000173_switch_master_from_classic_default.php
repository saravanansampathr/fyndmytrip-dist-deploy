<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Follow-up to 000172: on the demo and live databases FyndMyTrip's own (master) tenant
 * still had template 1, the old "classic" default, so the approved merged design (103)
 * never showed. Moves the master from template 1 to 103. Partner tenants are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenants')->where('type', 'master')->where('template_id', 1)->update(['template_id' => 103]);
    }

    public function down(): void
    {
        DB::table('tenants')->where('type', 'master')->where('template_id', 103)->update(['template_id' => 1]);
    }
};
