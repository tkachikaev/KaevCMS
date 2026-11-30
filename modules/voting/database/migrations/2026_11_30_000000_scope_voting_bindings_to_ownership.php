<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_voting_bindings', function (Blueprint $table): void {
            // Existing references predate ownership management and belong to revision zero.
            $table->unsignedBigInteger('ownership_revision')->default(0);
            $table->unique(['project_id', 'user_id', 'user_game_account_id', 'game_server_id', 'ownership_revision'], 'voting_recipient_revision_uq');
        });
        Schema::table('module_voting_bindings', function (Blueprint $table): void {
            $table->dropUnique('voting_recipient_uq');
        });
    }

    public function down(): void
    {
        if (DB::table('module_voting_bindings')->where('ownership_revision', '>', 0)->exists()) {
            throw new \RuntimeException('Cannot remove voting ownership revisions after references have been issued.');
        }

        Schema::table('module_voting_bindings', function (Blueprint $table): void {
            $table->unique(['project_id', 'user_id', 'user_game_account_id', 'game_server_id'], 'voting_recipient_uq');
            $table->dropUnique('voting_recipient_revision_uq');
            $table->dropColumn('ownership_revision');
        });
    }
};
