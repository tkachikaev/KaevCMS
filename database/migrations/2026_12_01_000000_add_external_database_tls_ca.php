<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['login_servers', 'game_servers'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('database_tls_ca')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['login_servers', 'game_servers'] as $name) {
            if (DB::table($name)->whereNotNull('database_tls_ca')->exists()) {
                throw new RuntimeException('Disable external database TLS explicitly before rolling back its settings.');
            }
        }

        foreach (['login_servers', 'game_servers'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('database_tls_ca');
            });
        }
    }
};
