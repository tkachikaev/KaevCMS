<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::connection()->getDriverName() === 'mysql'
            ? DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->where('TRIGGER_NAME', 'donation_bonus_settlement_amount')->exists()
            : DB::table('sqlite_master')->where('type', 'trigger')
                ->where('name', 'donation_bonus_settlement_amount')->exists();

        // No trigger DDL or TRIGGER privilege is needed on fresh installations.
        if ($exists) {
            DB::unprepared('DROP TRIGGER IF EXISTS donation_bonus_settlement_amount');
        }
    }

    public function down(): void
    {
        // Never reintroduce the obsolete trigger during automatic recovery.
    }
};
