<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reward_deliveries', function (Blueprint $table): void {
            $table->timestamp('ownership_settled_at')->nullable();
            $table->index(['status', 'user_game_account_id', 'ownership_settled_at'], 'reward_delivery_ownership_settlement_idx');
        });
    }

    public function down(): void
    {
        Schema::table('reward_deliveries', function (Blueprint $table): void {
            $table->dropIndex('reward_delivery_ownership_settlement_idx');
            $table->dropColumn('ownership_settled_at');
        });
    }
};
