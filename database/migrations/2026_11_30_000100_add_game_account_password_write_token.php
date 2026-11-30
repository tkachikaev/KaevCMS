<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->uuid('password_write_token')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('user_game_accounts')->whereNotNull('password_write_token')->exists()) {
            throw new \RuntimeException('Resolve uncertain password writes before rollback.');
        }

        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->dropColumn('password_write_token');
        });
    }
};
