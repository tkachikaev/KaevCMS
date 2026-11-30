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
            $table->dropForeign(['user_id']);
        });
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->unsignedBigInteger('ownership_revision')->default(0);
        });
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            // An account must not disappear with its CMS owner. Users are not
            // deletable through the CMS; any future deletion must detach first.
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('game_account_ownership_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_game_account_id')->constrained('user_game_accounts')->restrictOnDelete();
            $table->unsignedBigInteger('revision');
            $table->string('action', 24);
            // Historical identities are snapshots, not cascading foreign keys.
            $table->unsignedBigInteger('previous_user_id')->nullable();
            $table->string('previous_user_name', 255)->nullable();
            $table->unsignedBigInteger('new_user_id')->nullable();
            $table->string('new_user_name', 255)->nullable();
            $table->string('actor_type', 16);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 255)->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
            $table->unique(['user_game_account_id', 'revision'], 'game_account_ownership_revision_unique');
        });

        // Record what is known at migration time, not an invented creation
        // or transfer date for accounts created before history existed.
        $observedAt = now();
        DB::table('user_game_accounts')
            ->join('users', 'users.id', '=', 'user_game_accounts.user_id')
            ->where('user_game_accounts.creation_status', 'active')
            ->select(['user_game_accounts.id', 'user_game_accounts.user_id', 'users.name as user_name'])
            ->chunkById(500, static function ($accounts) use ($observedAt): void {
                $rows = [];
                foreach ($accounts as $account) {
                    $rows[] = [
                        'user_game_account_id' => $account->id,
                        'revision' => 0,
                        'action' => 'baseline',
                        'new_user_id' => $account->user_id,
                        'new_user_name' => $account->user_name,
                        'actor_type' => 'system',
                        'created_at' => $observedAt,
                    ];
                }
                DB::table('game_account_ownership_events')->insert($rows);
            }, 'user_game_accounts.id', 'id');
    }

    public function down(): void
    {
        if (DB::table('user_game_accounts')->whereNull('user_id')->exists()
            || DB::table('user_game_accounts')->where('ownership_revision', '>', 0)->exists()) {
            throw new \RuntimeException('Cannot roll back ownership history after account ownership has changed.');
        }

        Schema::dropIfExists('game_account_ownership_events');
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
        });
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->dropColumn('ownership_revision');
        });
        Schema::table('user_game_accounts', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
