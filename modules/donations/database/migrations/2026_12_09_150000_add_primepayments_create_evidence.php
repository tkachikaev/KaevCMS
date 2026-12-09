<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['module_donation_primepayments_attempts', 'module_donation_primepayments_admin_tests'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'signed_create_confirmed')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->boolean('signed_create_confirmed')->default(false);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'signed_create_confirmed')
                && DB::table($name)->where('signed_create_confirmed', true)->exists()) {
                throw new RuntimeException('Cannot discard PrimePayments signed Create evidence.');
            }
        }
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'signed_create_confirmed')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('signed_create_confirmed');
                });
            }
        }
    }
};
