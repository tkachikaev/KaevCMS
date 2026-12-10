<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_donation_pally_admin_tests', function (Blueprint $table): void {
            // Historical test invoices were always denominated in RUB.
            $table->char('currency_code', 3)->default('RUB');
        });
    }

    public function down(): void
    {
        if (DB::table('module_donation_pally_admin_tests')->where('currency_code', '!=', 'RUB')->exists()) {
            throw new RuntimeException('Cannot discard Pally test currency evidence.');
        }
        Schema::table('module_donation_pally_admin_tests', function (Blueprint $table): void {
            $table->dropColumn('currency_code');
        });
    }
};
