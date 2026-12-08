<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_donation_orders', function (Blueprint $table): void {
            $table->unsignedTinyInteger('bonus_percent')->default(0);
            $table->unsignedInteger('bonus_coins')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('module_donation_orders')->where(function ($query): void {
            $query->where('bonus_percent', '!=', 0)->orWhere('bonus_coins', '!=', 0);
        })->exists()) {
            throw new RuntimeException('Cannot discard promised donation bonuses.');
        }
        Schema::table('module_donation_orders', function (Blueprint $table): void {
            $table->dropColumn(['bonus_percent', 'bonus_coins']);
        });
    }
};
