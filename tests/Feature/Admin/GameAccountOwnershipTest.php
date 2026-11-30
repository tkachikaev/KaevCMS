<?php

namespace Tests\Feature\Admin;

use App\Contracts\GameAccountGateway;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\CharacterRescueOperation;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\GameAccounts\GameAccountOwnershipManager;
use App\Services\GameAccounts\GameAccountPasswordChanger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithServerFixtures;
use Tests\Fakes\FakeGameAccountGateway;
use Tests\TestCase;

final class GameAccountOwnershipTest extends TestCase
{
    use InteractsWithServerFixtures, RefreshDatabase;

    private FakeGameAccountGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakeGameAccountGateway;
        $this->app->instance(GameAccountGateway::class, $this->gateway);
    }

    public function test_link_transfer_detach_and_relink_preserve_account_identity_and_permanent_history(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $manager = app(GameAccountOwnershipManager::class);
        $this->gateway->summaries[$server->id.':legacy01'] = [
            'login' => 'Legacy01', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
        ];

        $account = $manager->change($admin, $server->id, 'Legacy01', null, 0, $first->id, $world->id, 'Migration');
        $this->assertFalse($account->created_via_cms);
        $this->assertSame(1, $first->availableGameAccounts()->count());

        $id = $account->id;
        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 1, $second->id, $world->id, 'Verified transfer');
        $this->assertSame($id, $account->id);
        $this->assertSame(0, $first->availableGameAccounts()->count());
        $this->assertSame(1, $second->availableGameAccounts()->count());

        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 2, null, null, 'Detach');
        $this->assertNull($account->user_id);
        $this->assertSame(0, $second->availableGameAccounts()->count());

        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 3, $first->id, $world->id, 'Restore');
        $this->assertSame($id, $account->id);
        $this->assertSame(4, $account->ownership_revision);
        $this->assertDatabaseCount('user_game_accounts', 1);
        $this->assertSame([], $this->gateway->created);
        $this->assertSame([], $this->gateway->passwordChanges);

        AuditLog::query()->delete();
        $this->assertSame(['linked', 'transferred', 'unlinked', 'linked'], $account->ownershipEvents()->orderBy('revision')->pluck('action')->all());
        $this->assertDatabaseHas('game_account_ownership_events', [
            'user_game_account_id' => $id,
            'revision' => 2,
            'previous_user_id' => $first->id,
            'new_user_id' => $second->id,
            'actor_id' => $admin->id,
            'reason' => 'Verified transfer',
        ]);
        $auditor = Admin::factory()->auditor()->create();
        $this->actingAs($auditor, 'admin')->get('/admin/game-accounts/details?login_server_id='.$server->id.'&login=Legacy01')
            ->assertOk()->assertSee('Verified transfer');
    }

    public function test_stale_player_account_cannot_change_password_after_transfer(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $manager = app(GameAccountOwnershipManager::class);
        $old = $manager->change($admin, $server->id, 'Legacy06', null, 0, $first->id, $world->id, 'Migration');
        $manager->change($admin, $server->id, 'Legacy06', $old->id, 1, $second->id, $world->id, 'Verified transfer');
        try {
            app(GameAccountPasswordChanger::class)->change($first, $old, 'Password123', 'NewStrong1');
            $this->fail('Stale owner reached the game password writer.');
        } catch (ValidationException) {
            $this->assertSame([], $this->gateway->passwordChanges);
        }
    }

    public function test_stale_revision_cannot_reassign_an_account(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $manager = app(GameAccountOwnershipManager::class);
        $account = $manager->change($admin, $server->id, 'Legacy02', null, 0, $first->id, $world->id, 'Migration');

        try {
            $manager->change($admin, $server->id, 'Legacy02', $account->id, 0, $second->id, $world->id, 'Stale form');
            $this->fail('A stale ownership revision was accepted.');
        } catch (ValidationException) {
            $this->assertSame($first->id, $account->fresh()->user_id);
            $this->assertSame(1, $account->ownershipEvents()->count());
        }
    }

    public function test_pending_rescue_blocks_detachment_without_changing_history(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $user = User::factory()->create();
        $manager = app(GameAccountOwnershipManager::class);
        $account = $manager->change($admin, $server->id, 'Legacy03', null, 0, $user->id, $world->id, 'Migration');
        CharacterRescueOperation::query()->create([
            'operation_uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'game_server_id' => $world->id,
            'user_game_account_id' => $account->id,
            'character_id' => 123,
            'character_name' => 'PendingCharacter',
            'account_login' => $account->game_login,
            'location_name' => 'Town',
            'target_x' => 1,
            'target_y' => 2,
            'target_z' => 3,
            'status' => CharacterRescueOperation::STATUS_PENDING,
            'requested_at' => now(),
        ]);

        try {
            $manager->change($admin, $server->id, 'Legacy03', $account->id, 1, null, null, 'Detach');
            $this->fail('A pending character operation did not block detachment.');
        } catch (ValidationException) {
            $this->assertSame($user->id, $account->fresh()->user_id);
            $this->assertSame(1, $account->ownershipEvents()->count());
        }
    }

    public function test_cross_server_world_and_unverified_identity_cannot_be_linked(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $user = User::factory()->create();
        $other = LoginServer::factory()->create();
        $otherWorld = GameServer::factory()->for($other)->create();
        $manager = app(GameAccountOwnershipManager::class);
        $this->gateway->summaries[$server->id.':legacy04'] = [
            'login' => 'legacy04', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
        ];

        foreach ([[$world->id, 'Legacy04'], [$otherWorld->id, 'legacy04']] as [$worldId, $login]) {
            try {
                $manager->change($admin, $server->id, $login, null, 0, $user->id, $worldId, 'Migration');
                $this->fail('An ambiguous account or another LoginServer world was accepted.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('user_game_accounts', 0);
                $this->assertDatabaseCount('game_account_ownership_events', 0);
            }
        }
    }

    public function test_read_only_administrator_cannot_invoke_ownership_manager(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->auditor()->create();
        $user = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        app(GameAccountOwnershipManager::class)->change($admin, $server->id, 'Legacy05', null, 0, $user->id, $world->id, 'Unauthorized');
    }
}
