<?php

namespace Tests\Feature\Admin;

use App\Contracts\GameAccountGateway;
use App\Contracts\GameRewardQueueGateway;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\CharacterRescueOperation;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\RewardDelivery;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\GameAccounts\AccountCharacterDirectory;
use App\Services\GameAccounts\GameAccountOwnershipManager;
use App\Services\GameAccounts\GameAccountPasswordChanger;
use App\Services\Servers\GameServerAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\InteractsWithServerFixtures;
use Tests\Fakes\FakeGameAccountGateway;
use Tests\Fakes\FakeGameRewardQueueGateway;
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

    public function test_link_detach_and_relink_preserve_account_identity_and_permanent_history(): void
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
        try {
            $manager->change($admin, $server->id, 'Legacy01', $id, 1, $second->id, $world->id, 'Direct transfer');
            $this->fail('A direct owner transfer was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('Unlink the game account before linking it to another CMS user.'), $exception->errors()['game_account'][0]);
            $this->assertSame($first->id, $account->fresh()->user_id);
            $this->assertSame(1, $account->ownershipEvents()->count());
        }

        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 1, null, null, 'Detach original owner');
        $this->assertNull($account->user_id);
        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 2, $second->id, $world->id, 'Verified link');
        $this->assertSame($id, $account->id);
        $this->assertSame(0, $first->availableGameAccounts()->count());
        $this->assertSame(1, $second->availableGameAccounts()->count());

        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 3, null, null, 'Detach');
        $this->assertNull($account->user_id);
        $this->assertSame(0, $second->availableGameAccounts()->count());

        $account = $manager->change($admin, $server->id, 'Legacy01', $id, 4, $first->id, $world->id, 'Restore');
        $this->assertSame($id, $account->id);
        $this->assertSame(5, $account->ownership_revision);
        $this->assertDatabaseCount('user_game_accounts', 1);
        $this->assertSame([], $this->gateway->created);
        $this->assertSame([], $this->gateway->passwordChanges);

        AuditLog::query()->delete();
        $this->assertSame(['linked', 'unlinked', 'linked', 'unlinked', 'linked'], $account->ownershipEvents()->orderBy('revision')->pluck('action')->all());
        $this->assertDatabaseHas('game_account_ownership_events', [
            'user_game_account_id' => $id,
            'revision' => 3,
            'previous_user_id' => null,
            'new_user_id' => $second->id,
            'actor_id' => $admin->id,
            'reason' => 'Verified link',
        ]);
        $auditor = Admin::factory()->auditor()->create();
        $this->actingAs($auditor, 'admin')->get('/admin/game-accounts/details?login_server_id='.$server->id.'&login=Legacy01')
            ->assertOk()->assertSee('Verified link');
    }

    public function test_stale_player_account_cannot_change_password_after_relink(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $manager = app(GameAccountOwnershipManager::class);
        $old = $manager->change($admin, $server->id, 'Legacy06', null, 0, $first->id, $world->id, 'Migration');
        $manager->change($admin, $server->id, 'Legacy06', $old->id, 1, null, null, 'Detach');
        $manager->change($admin, $server->id, 'Legacy06', $old->id, 2, $second->id, $world->id, 'Verified link');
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
        $manager->change($admin, $server->id, 'Legacy02', $account->id, 1, null, null, 'Detach');

        try {
            $manager->change($admin, $server->id, 'Legacy02', $account->id, 1, $second->id, $world->id, 'Stale form');
            $this->fail('A stale ownership revision was accepted.');
        } catch (ValidationException) {
            $this->assertNull($account->fresh()->user_id);
            $this->assertSame(2, $account->ownershipEvents()->count());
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

    public function test_admin_can_link_through_form_but_auditor_and_unconfirmed_request_cannot(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $user = User::factory()->create();
        $admin = Admin::factory()->administrator()->create();
        $auditor = Admin::factory()->auditor()->create();
        $this->gateway->summaries[$server->id.':legacy07'] = [
            'login' => 'Legacy07', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
        ];
        $url = route('admin.game-accounts.ownership.update');
        $payload = [
            'login_server_id' => $server->id,
            'login' => 'Legacy07',
            'operation' => 'link',
            'ownership_revision' => 0,
            'new_user_id' => $user->id,
            'registration_game_server_id' => $world->id,
            'reason' => 'Migration',
            'confirm_ownership' => '1',
        ];
        $formUrl = route('admin.game-accounts.ownership', [
            'login_server_id' => $server->id, 'login' => 'Legacy07', 'operation' => 'link', 'target_user_id' => $user->id,
        ]);
        $this->actingAs($auditor, 'admin')->get($formUrl)->assertForbidden();
        $this->post($url, $payload)->assertForbidden();
        $this->actingAs($admin, 'admin')->get($formUrl)->assertOk()->assertSee($user->email);
        $this->from($formUrl)->post($url, array_diff_key($payload, ['confirm_ownership' => true]))->assertSessionHasErrors('confirm_ownership');
        $this->assertDatabaseCount('user_game_accounts', 0);
        $this->post($url, $payload)->assertRedirect();
        $account = UserGameAccount::query()->firstOrFail();
        $this->assertSame($user->id, $account->user_id);
        $this->get(route('admin.users.show', $user))
            ->assertOk()
            ->assertSee('Legacy07')
            ->assertSee(__('Details'))
            ->assertSee(route('admin.game-accounts.show', ['login_server_id' => $server->id, 'login' => 'Legacy07']))
            ->assertDontSee(route('admin.game-accounts.index', ['target_user_id' => $user->id]))
            ->assertDontSee(route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => 'Legacy07', 'operation' => 'transfer']))
            ->assertDontSee(route('admin.game-accounts.ownership', ['login_server_id' => $server->id, 'login' => 'Legacy07', 'operation' => 'unlink']));
        $this->post($url, [
            'login_server_id' => $server->id,
            'login' => 'Legacy07',
            'operation' => 'unlink',
            'account_id' => $account->id,
            'ownership_revision' => 1,
            'reason' => 'Detach',
            'confirm_ownership' => '1',
        ])->assertRedirect();
        $this->assertNull($account->fresh()->user_id);
        $this->assertSame(2, $account->ownershipEvents()->count());
    }

    public function test_direct_transfer_is_rejected_by_routes_and_only_applicable_action_is_shown(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $account = app(GameAccountOwnershipManager::class)->change($admin, $server->id, 'Legacy11', null, 0, $first->id, $world->id, 'Migration');
        $params = ['login_server_id' => $server->id, 'login' => 'Legacy11'];
        $transfer = route('admin.game-accounts.ownership', $params + ['operation' => 'transfer']);
        $link = route('admin.game-accounts.ownership', $params + ['operation' => 'link']);
        $unlink = route('admin.game-accounts.ownership', $params + ['operation' => 'unlink']);
        $details = route('admin.game-accounts.show', $params);

        $this->actingAs($admin, 'admin')->get($details)->assertOk()
            ->assertSee($unlink)
            ->assertDontSee($link)
            ->assertDontSee($transfer);
        $this->getJson($transfer)->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->postJson(route('admin.game-accounts.ownership.update'), $params + [
            'operation' => 'transfer',
            'account_id' => $account->id,
            'ownership_revision' => 1,
            'new_user_id' => $second->id,
            'registration_game_server_id' => $world->id,
            'reason' => 'Direct transfer',
            'confirm_ownership' => '1',
        ])->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertSame($first->id, $account->fresh()->user_id);
        $this->assertSame(1, $account->ownershipEvents()->count());

        app(GameAccountOwnershipManager::class)->change($admin, $server->id, 'Legacy11', $account->id, 1, null, null, 'Detach');
        $this->get($details)->assertOk()->assertSee($link)->assertDontSee($unlink)->assertDontSee($transfer);
    }

    public function test_ownership_write_limit_is_independent_of_navigation_and_other_administrators(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $otherAdmin = Admin::factory()->administrator()->create();
        $user = User::factory()->create();
        $this->gateway->summaries[$server->id.':legacy09'] = [
            'login' => 'Legacy09', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
        ];
        $params = ['login_server_id' => $server->id, 'login' => 'Legacy09', 'operation' => 'link'];
        $formUrl = route('admin.game-accounts.ownership', $params + ['target_user_id' => $user->id]);
        $url = route('admin.game-accounts.ownership.update');
        $payload = $params + [
            'ownership_revision' => 0,
            'new_user_id' => $user->id,
            'registration_game_server_id' => $world->id,
            'reason' => 'Verified ownership',
            'confirm_ownership' => '1',
        ];

        $this->actingAs($admin, 'admin')->actingAs($user, 'web');
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $this->get($formUrl)->assertOk();
        }
        // Invalid submissions must still consume the independent write budget.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->from($formUrl)->post($url, array_diff_key($payload, ['confirm_ownership' => true]))
                ->assertSessionHasErrors('confirm_ownership');
        }
        $this->post($url, $payload)->assertTooManyRequests();
        $this->get($formUrl)->assertOk();
        $this->get(route('admin.game-accounts.index', ['login_server_id' => $server->id]))->assertOk();
        $this->assertDatabaseCount('user_game_accounts', 0);

        $this->actingAs($otherAdmin, 'admin')->actingAs($user, 'web');
        $this->post($url, $payload)->assertRedirect(route('admin.game-accounts.show', [
            'login_server_id' => $server->id, 'login' => 'Legacy09',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_game_accounts', ['game_login' => 'Legacy09', 'user_id' => $user->id]);
        $this->assertDatabaseCount('game_account_ownership_events', 1);
    }

    public function test_ownership_picker_requires_explicit_active_user_selection(): void
    {
        [$server] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $eligible = User::factory()->create(['name' => 'PickerActive', 'email' => 'picker-active@example.test']);
        $disabled = User::factory()->create(['name' => 'PickerDisabled', 'email' => 'picker-disabled@example.test', 'is_active' => false]);
        $this->gateway->summaries[$server->id.':legacy08'] = [
            'login' => 'Legacy08', 'created_at' => null, 'last_active' => 0, 'status' => 'active',
        ];
        $params = ['login_server_id' => $server->id, 'login' => 'Legacy08', 'operation' => 'link'];

        $this->actingAs($admin, 'admin')
            ->get(route('admin.game-accounts.ownership', $params + ['owner_q' => 'Picker']))
            ->assertOk()
            ->assertSee($eligible->email)
            ->assertDontSee($disabled->email)
            ->assertDontSee('name="new_user_id"', false);
        $this->get(route('admin.game-accounts.ownership', $params + ['target_user_id' => $eligible->id, 'owner_q' => 'Picker']))
            ->assertOk()
            ->assertSee($eligible->email)
            ->assertSee('name="new_user_id" value="'.$eligible->id.'"', false)
            ->assertSee('name="confirm_ownership"', false);
        $this->get(route('admin.game-accounts.ownership', $params + ['target_user_id' => $disabled->id]))
            ->assertOk()
            ->assertDontSee($disabled->email)
            ->assertDontSee('name="new_user_id"', false);

        $this->assertDatabaseCount('user_game_accounts', 0);
    }

    public function test_incompatible_world_collation_prevents_linking(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $user = User::factory()->create();
        $this->gateway->compatibleOwnership = false;

        try {
            app(GameAccountOwnershipManager::class)->change($admin, $server->id, 'Legacy08', null, 0, $user->id, $world->id, 'Migration');
            $this->fail('An incompatible ownership mapping was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('user_game_accounts', 0);
        }
    }

    public function test_password_reservation_and_unsettled_queue_block_detachment(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $first = User::factory()->create();
        $queue = new FakeGameRewardQueueGateway;
        $queue->unsettled = true;
        $this->app->instance(GameRewardQueueGateway::class, $queue);
        $manager = app(GameAccountOwnershipManager::class);
        $account = $manager->change($admin, $server->id, 'Legacy09', null, 0, $first->id, $world->id, 'Migration');
        $account->forceFill(['password_write_token' => (string) Str::uuid()])->save();
        try {
            $manager->change($admin, $server->id, 'Legacy09', $account->id, 1, null, null, 'Detach');
            $this->fail('A pending password write did not prevent detachment.');
        } catch (ValidationException) {
            $this->assertSame($first->id, $account->fresh()->user_id);
        }
        $account->forceFill(['password_write_token' => null])->save();
        RewardDelivery::query()->create([
            'operation_uuid' => (string) Str::uuid(),
            'request_token' => (string) Str::uuid(),
            'user_id' => $first->id,
            'game_server_id' => $world->id,
            'user_game_account_id' => $account->id,
            'character_id' => 123,
            'character_name' => 'QueueCharacter',
            'account_login' => $account->game_login,
            'status' => RewardDelivery::STATUS_QUEUED,
            'requested_at' => now(),
            'queued_at' => now(),
        ]);
        try {
            $manager->change($admin, $server->id, 'Legacy09', $account->id, 1, null, null, 'Detach');
            $this->fail('An unsettled external queue did not prevent detachment.');
        } catch (ValidationException) {
            $this->assertSame($first->id, $account->fresh()->user_id);
            $this->assertSame(1, $account->ownershipEvents()->count());
        }
        $delivery = RewardDelivery::query()->where('user_game_account_id', $account->id)->firstOrFail();
        $this->assertNull($delivery->ownership_settled_at);

        $queue->unsettled = false;
        $this->assertNull($manager->change($admin, $server->id, 'Legacy09', $account->id, 1, null, null, 'Detach')->user_id);
        $this->assertNotNull($delivery->refresh()->ownership_settled_at);
        $this->assertSame(RewardDelivery::STATUS_QUEUED, $delivery->status);

        $queue->unsettled = true;
        $second = User::factory()->create();
        $this->assertSame($second->id, $manager->change($admin, $server->id, 'Legacy09', $account->id, 2, $second->id, $world->id, 'Link')->user_id);

        $newDelivery = $delivery->replicate(['ownership_settled_at']);
        $newDelivery->forceFill([
            'operation_uuid' => (string) Str::uuid(),
            'request_token' => (string) Str::uuid(),
            'user_id' => $second->id,
        ])->save();
        try {
            $manager->change($admin, $server->id, 'Legacy09', $account->id, 3, null, null, 'Detach');
            $this->fail('A new unsettled delivery did not prevent detachment.');
        } catch (ValidationException) {
            $this->assertSame($second->id, $account->fresh()->user_id);
            $this->assertNull($newDelivery->refresh()->ownership_settled_at);
        }
    }

    public function test_uncertain_write_resolution_requires_maintenance_and_verification(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $user = User::factory()->create();
        $account = UserGameAccount::factory()->for($user)->registeredOn($world)->create();
        $token = (string) Str::uuid();
        $account->forceFill(['password_write_token' => $token])->save();
        $args = ['kind' => 'password', 'operation' => $token, '--result' => 'applied', '--reason' => 'Verified on LoginServer'];
        $this->artisan('kaevcms:game-account-write-resolve', $args)->assertFailed();
        $this->assertSame($token, $account->fresh()->password_write_token);
        $maintenance = Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(true);
        $this->app->instance(MaintenanceMode::class, $maintenance);
        $this->artisan('kaevcms:game-account-write-resolve', $args + ['--verified' => true])->assertSuccessful();
        $this->assertNull($account->fresh()->password_write_token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'game_account.write_resolved']);
        $this->artisan('kaevcms:game-account-write-resolve', $args + ['--verified' => true])->assertFailed();
        $this->assertSame([], $this->gateway->passwordChanges);
    }

    public function test_managed_world_cannot_be_retargeted_and_incompatible_schema_hides_characters(): void
    {
        [$server, $world] = $this->freshMobiusServerPair();
        $admin = Admin::factory()->administrator()->create();
        $user = User::factory()->create();
        $account = app(GameAccountOwnershipManager::class)->change($admin, $server->id, 'Legacy10', null, 0, $user->id, $world->id, 'Migration');
        $directory = app(AccountCharacterDirectory::class);
        $this->gateway->charactersByServer[$world->id] = [['id' => 123, 'name' => 'ManagedCharacter']];
        $this->assertNotNull($directory->characterRows($world, $account));
        $calls = $this->gateway->characterCalls;
        $this->gateway->compatibleOwnership = false;
        $this->assertNull($directory->characterRows($world, $account));
        $this->assertSame($calls, $this->gateway->characterCalls);

        $other = LoginServer::factory()->create();
        try {
            app(GameServerAdministration::class)->updateConnection($world, [
                'driver' => 'l2j_mobius',
                'login_server_id' => $other->id,
                'use_login_server_connection' => true,
            ]);
            $this->fail('A managed GameServer was redirected to another LoginServer.');
        } catch (ValidationException) {
            $this->assertSame($server->id, $world->fresh()->login_server_id);
            $this->assertSame($user->id, $account->fresh()->user_id);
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
