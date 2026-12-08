<?php

namespace Tests\Feature\Rewards;

use App\Auth\AdminRole;
use App\Contracts\GameAccountGateway;
use App\Contracts\GameRewardQueueGateway;
use App\Exceptions\GameServerHasRewardData;
use App\Exceptions\RewardTransferException;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\GameServer;
use App\Models\RewardDelivery;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\GameServerSettings;
use App\Services\Rewards\AdminRewardInventoryService;
use App\Services\Rewards\RewardDeliveryReconciler;
use App\Services\Rewards\RewardInventoryService;
use App\Services\Rewards\RewardTransferService;
use App\Support\Rewards\RewardGrantItem;
use App\Support\Rewards\RewardQueueWriteResult;
use App\Support\Rewards\RewardTransferFailure;
use App\Support\Themes\AccountThemeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Concerns\InteractsWithServerFixtures;
use Tests\Fakes\FakeGameAccountGateway;
use Tests\Fakes\FakeGameRewardQueueGateway;
use Tests\TestCase;

class WebInventoryTest extends TestCase
{
    use InteractsWithServerFixtures;
    use RefreshDatabase;

    private FakeGameAccountGateway $gameAccounts;

    private FakeGameRewardQueueGateway $rewardQueue;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->gameAccounts = new FakeGameAccountGateway;
        $this->rewardQueue = new FakeGameRewardQueueGateway;
        $this->app->instance(GameAccountGateway::class, $this->gameAccounts);
        $this->app->instance(GameRewardQueueGateway::class, $this->rewardQueue);
    }

    public function test_inventory_item_integer_server_id_uses_the_servers_actual_chronicle(): void
    {
        $server = GameServer::factory()->create(['chronicle' => 'High Five']);
        $item = new RewardInventoryItem([
            'game_server_id' => $server->id,
            'item_id' => 907,
            'item_name' => 'Stored reward name',
            'amount' => 1,
            'status' => RewardInventoryItem::STATUS_AVAILABLE,
        ]);

        $this->assertSame('Stored reward name', $item->displayName());
    }

    public function test_inventory_item_uses_the_interlude_catalog_item_name(): void
    {
        $server = GameServer::factory()->create(['chronicle' => 'Interlude']);
        $item = new RewardInventoryItem([
            'game_server_id' => $server->id,
            'item_id' => 907,
            'amount' => 1,
            'status' => RewardInventoryItem::STATUS_AVAILABLE,
        ]);

        $this->assertSame('Necklace of Anguish', $item->displayName($server));
    }

    public function test_grants_are_idempotent_and_separated_by_server(): void
    {
        $user = User::factory()->create();
        [, $server] = $this->freshMobiusServerPair();
        $otherServer = $server->replicate(['id'])->fill(['name' => 'High Five x5']);
        $otherServer->save();
        $inventory = app(RewardInventoryService::class);

        $first = $inventory->grant(
            user: $user,
            server: $server,
            grantKey: 'promo:activation:100',
            sourceType: 'promo_code',
            items: [new RewardGrantItem(57, 1000000, 'Adena')],
        );
        $repeated = $inventory->grant(
            user: $user,
            server: $server,
            grantKey: 'promo:activation:100',
            sourceType: 'promo_code',
            items: [new RewardGrantItem(57, 1000000, 'Adena')],
        );
        $inventory->grant(
            user: $user,
            server: $otherServer,
            grantKey: 'promo:activation:101',
            sourceType: 'promo_code',
            items: [new RewardGrantItem(4037, 5, 'Coin of Luck')],
        );

        $this->assertSame($first->id, $repeated->id);
        $this->assertDatabaseCount('reward_inventory_grants', 2);
        $this->assertDatabaseCount('reward_inventory_items', 2);
        $this->assertDatabaseHas('reward_inventory_items', [
            'user_id' => $user->id,
            'game_server_id' => $server->id,
            'item_id' => 57,
            'amount' => 1000000,
            'status' => RewardInventoryItem::STATUS_AVAILABLE,
        ]);
    }

    public function test_reusing_grant_key_with_different_reward_data_is_rejected(): void
    {
        $user = User::factory()->create();
        [, $server] = $this->freshMobiusServerPair();
        $inventory = app(RewardInventoryService::class);

        $inventory->grant(
            user: $user,
            server: $server,
            grantKey: 'promo:activation:conflict',
            sourceType: 'promo_code',
            items: [new RewardGrantItem(57, 100, 'Adena')],
            sourceReference: 'ACT-100',
        );

        try {
            $inventory->grant(
                user: $user,
                server: $server,
                grantKey: 'promo:activation:conflict',
                sourceType: 'promo_code',
                items: [new RewardGrantItem(57, 101, 'Adena')],
                sourceReference: 'ACT-100',
            );
            $this->fail('A grant key must not be reused with a different immutable payload.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Reward grant key is already used by a different reward operation.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('reward_inventory_grants', 1);
        $this->assertDatabaseHas('reward_inventory_items', [
            'item_id' => 57,
            'amount' => 100,
        ]);
    }

    public function test_game_server_with_reward_data_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        [, $server] = $this->freshMobiusServerPair();
        app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'admin-gift:server-delete-guard',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        try {
            app(GameServerSettings::class)->delete($server);
            $this->fail('A GameServer with reward data must not be deleted.');
        } catch (GameServerHasRewardData) {
            $this->assertDatabaseHas('game_servers', ['id' => $server->id]);
        }
    }

    public function test_web_inventory_routes_require_authentication_and_support_locales(): void
    {
        $this->get('/account/web-inventory')->assertRedirect(route('login'));

        $user = User::factory()->create(['locale' => 'ru']);

        $this->actingAs($user)
            ->get('/account/web-inventory')
            ->assertOk()
            ->assertSee('Веб-инвентарь');

        $this->actingAs($user)
            ->get('/ru/account/web-inventory')
            ->assertOk()
            ->assertSee('Веб-инвентарь');
    }

    public function test_player_inventory_uses_localized_item_catalog_without_exposing_item_id(): void
    {
        $user = User::factory()->create(['locale' => 'ru']);
        [, $server] = $this->freshMobiusServerPair();
        app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'localized-catalog:57',
            sourceType: 'promo_code',
            items: [new RewardGrantItem(57, 1000000)],
        );

        $this->actingAs($user)
            ->get('/account/web-inventory')
            ->assertOk()
            ->assertSee('Адена')
            ->assertSee('1 000 000')
            ->assertDontSee('Предмет №57')
            ->assertDontSee('ID 57');
    }

    public function test_missing_gameserver_queue_disables_transfer_without_exposing_internals(): void
    {
        $this->rewardQueue->supported = false;
        $this->rewardQueue->unsupportedReason = 'reward_queue_not_installed';
        [$user, $server] = $this->userWithCharacter();
        app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-missing:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        foreach (['luxury', 'kaev-aurelia', 'kaev-classic'] as $theme) {
            app(AccountThemeManager::class)->activate($theme);
            $this->actingAs($user)
                ->get('/account/web-inventory')
                ->assertOk()
                ->assertSee(__('rewards.transfer.temporarily_unavailable'))
                ->assertDontSee('kaev_reward_queue')
                ->assertDontSee('GameServer administrator')
                ->assertDontSee('Send selected rewards to queue');
        }
    }

    public function test_transfer_validation_uses_player_facing_messages_without_internal_field_names(): void
    {
        [$user, $server] = $this->userWithCharacter();

        $response = $this->actingAs($user)
            ->from('/account/web-inventory')
            ->post('/account/web-inventory/transfers', [
                'game_server_id' => $server->id,
                'request_token' => '7a1ca476-8eaa-4aef-8f1d-3dd0938bc577',
            ]);

        $response
            ->assertRedirect('/account/web-inventory')
            ->assertSessionHasErrors([
                'character_id' => __('Select a character.'),
                'inventory_item_ids' => __('Select at least one reward.'),
            ]);

        $this->actingAs($user)
            ->get('/account/web-inventory')
            ->assertOk()
            ->assertSee(__('Select a character.'))
            ->assertSee(__('Select at least one reward.'))
            ->assertDontSee('character id')
            ->assertDontSee('inventory item ids');
    }

    public function test_withdrawn_original_cannot_be_transferred_but_remainder_can(): void
    {
        [$user, $server] = $this->userWithCharacter();
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $this->actingAs($admin, 'admin');
        $inventory = app(AdminRewardInventoryService::class);
        $grant = $inventory->grant($admin, $user, $server, 57, 100, (string) Str::uuid(), 'Manual reward');
        $original = $grant->items->firstOrFail();
        $inventory->revoke($admin, $user, $original->id, 30, 100, 'Partial withdrawal');
        $remainder = RewardInventoryItem::query()->where('user_id', $user->id)
            ->where('game_server_id', $server->id)->where('status', RewardInventoryItem::STATUS_AVAILABLE)->sole();

        $this->actingAs($user, 'web');
        $transfer = app(RewardTransferService::class);
        try {
            $transfer->queue($user, $server, [$original->id], 9001, (string) Str::uuid());
            $this->fail('A withdrawn reward was accepted by the transfer service.');
        } catch (RewardTransferException $exception) {
            $this->assertSame(RewardTransferFailure::ItemsUnavailable, $exception->failure);
        }
        $this->assertDatabaseCount('reward_deliveries', 0);
        $this->assertSame([], $this->rewardQueue->payloads);

        $delivery = $transfer->queue($user, $server, [$remainder->id], 9001, (string) Str::uuid());
        $this->assertSame(RewardDelivery::STATUS_QUEUED, $delivery->status);
        $this->assertSame(70, $delivery->items->firstOrFail()->amount);
        $this->assertSame(RewardInventoryItem::STATUS_REVOKED, $original->fresh()->status);
        $this->assertSame(RewardInventoryItem::STATUS_TRANSFERRED, $remainder->fresh()->status);
        $this->assertCount(1, $this->rewardQueue->payloads);
    }

    public function test_transfer_writes_one_idempotent_queue_payload_and_allows_online_character(): void
    {
        [$user, $server, $account] = $this->userWithCharacter(online: true);
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'promo:activation:200',
            sourceType: 'promo_code',
            items: [
                new RewardGrantItem(57, 1000000, 'Adena'),
                new RewardGrantItem(4037, 10, 'Coin of Luck'),
            ],
        );
        $token = '7d533cac-9e67-4a4d-884f-4f18c18498b5';
        $payload = [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => $token,
        ];

        $this->actingAs($user)->post('/account/web-inventory/transfers', $payload)->assertRedirect();
        $this->actingAs($user)->post('/account/web-inventory/transfers', $payload)->assertRedirect();

        $delivery = RewardDelivery::query()->with('items')->firstOrFail();
        $this->assertDatabaseCount('reward_deliveries', 1);
        $this->assertSame(RewardDelivery::STATUS_QUEUED, $delivery->status);
        $this->assertSame($account->id, $delivery->user_game_account_id);
        $this->assertSame(2, RewardInventoryItem::query()->where('status', RewardInventoryItem::STATUS_TRANSFERRED)->count());
        $this->assertCount(1, $this->rewardQueue->payloads);
        $this->assertSame($delivery->operation_uuid, $this->rewardQueue->payloads[0]->requestUuid);
        $this->assertSame($server->id, $this->rewardQueue->payloads[0]->gameServerId);
        $this->assertSame('RewardPlayer', $this->rewardQueue->payloads[0]->accountName);
        $this->assertSame(9001, $this->rewardQueue->payloads[0]->characterId);
        $this->assertSame([
            ['item_id' => 57, 'amount' => 1000000],
            ['item_id' => 4037, 'amount' => 10],
        ], $this->rewardQueue->payloads[0]->items);

        $grantAudit = AuditLog::query()->where('action', 'reward.inventory_granted')->firstOrFail();
        $queueAudit = AuditLog::query()->where('action', 'reward.queue_written')->firstOrFail();
        $this->assertSame($grant->operation_uuid, data_get($grantAudit->details, 'operation_uuid'));
        $this->assertSame($server->id, data_get($grantAudit->details, 'game_server_id'));
        $this->assertSame($delivery->operation_uuid, data_get($queueAudit->details, 'operation_uuid'));
        $this->assertSame($server->id, data_get($queueAudit->details, 'game_server_id'));
        $this->assertSame(2, data_get($queueAudit->details, 'item_count'));
    }

    public function test_transfer_rejects_ownership_change_during_character_lookup(): void
    {
        [$user, $server, $account] = $this->userWithCharacter();
        $newOwner = User::factory()->create();
        $gateway = new class($account->id, $newOwner->id) extends FakeGameAccountGateway
        {
            public function __construct(
                private readonly int $accountId,
                private readonly int $newOwnerId,
            ) {}

            public function characters(GameServer $gameServer, string $login): array
            {
                UserGameAccount::query()->whereKey($this->accountId)->update([
                    'user_id' => $this->newOwnerId,
                    'ownership_revision' => 1,
                ]);

                return parent::characters($gameServer, $login);
            }
        };
        $gateway->charactersByServer = $this->gameAccounts->charactersByServer;
        $this->app->instance(GameAccountGateway::class, $gateway);
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'ownership-race:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 100, 'Adena')],
        );
        try {
            app(RewardTransferService::class)->queue(
                $user, $server, $grant->items->modelKeys(), 9001, 'f73f998c-40ff-4b03-a02c-688654c5db04',
            );
            $this->fail('A stale character lookup reserved rewards after ownership changed.');
        } catch (RewardTransferException) {
            $this->assertDatabaseCount('reward_deliveries', 0);
            $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $grant->items->first()->fresh()->status);
            $this->assertSame([], $this->rewardQueue->payloads);
        }
    }

    public function test_completed_transfer_replay_does_not_require_a_live_queue_connection(): void
    {
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-replay:completed',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );
        $payload = [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => '6c840af0-f73b-4c16-b356-dd01bf0d111e',
        ];

        $this->actingAs($user)->post('/account/web-inventory/transfers', $payload)->assertRedirect();
        $this->rewardQueue->supported = false;
        $this->rewardQueue->unsupportedReason = 'reward_queue_unavailable';

        $this->actingAs($user)
            ->post('/account/web-inventory/transfers', $payload)
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseCount('reward_deliveries', 1);
        $this->assertCount(1, $this->rewardQueue->payloads);
    }

    public function test_reusing_request_token_with_different_items_is_rejected(): void
    {
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-token-conflict:items',
            sourceType: 'admin_gift',
            items: [
                new RewardGrantItem(57, 1000, 'Adena'),
                new RewardGrantItem(4037, 1, 'Coin of Luck'),
            ],
        );
        $items = $grant->items->sortBy('id')->values();
        $token = 'f135e811-9227-4ff5-a127-577a6c6d1ad2';

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => [$items[0]->id],
            'request_token' => $token,
        ])->assertRedirect();

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => [$items[1]->id],
            'request_token' => $token,
        ])->assertSessionHasErrors('inventory');

        $this->assertDatabaseCount('reward_deliveries', 1);
        $this->assertCount(1, $this->rewardQueue->payloads);
        $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $items[1]->fresh()->status);
    }

    public function test_reusing_another_users_request_token_is_rejected(): void
    {
        [$owner, $server] = $this->userWithCharacter();
        $ownerGrant = app(RewardInventoryService::class)->grant(
            user: $owner,
            server: $server,
            grantKey: 'queue-token-conflict:owner',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );
        $token = 'a00ab9d7-f8db-46ad-a845-9bb2c9ac9b6f';
        $this->actingAs($owner)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $ownerGrant->items->modelKeys(),
            'request_token' => $token,
        ])->assertRedirect();

        [$otherUser] = $this->userWithCharacter(server: $server, gameLogin: 'RewardPlayerOther');
        $otherGrant = app(RewardInventoryService::class)->grant(
            user: $otherUser,
            server: $server,
            grantKey: 'queue-token-conflict:other',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(4037, 1, 'Coin of Luck')],
        );

        $this->actingAs($otherUser)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $otherGrant->items->modelKeys(),
            'request_token' => $token,
        ])->assertSessionHasErrors('inventory');

        $this->assertDatabaseCount('reward_deliveries', 1);
        $this->assertCount(1, $this->rewardQueue->payloads);
        $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $otherGrant->items->firstOrFail()->fresh()->status);
    }

    public function test_confirmed_queue_failure_returns_rewards_to_inventory(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_FAILED;
        $this->rewardQueue->failureCode = 'reward_queue_write_failed';
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-failure:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => '2f21d884-9eb0-4e4d-a5a8-d3f0040940b8',
        ])->assertSessionHasErrors('inventory');

        $this->assertSame(RewardDelivery::STATUS_FAILED, RewardDelivery::query()->firstOrFail()->status);
        $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $grant->items->first()->fresh()->status);
    }

    public function test_unknown_queue_write_keeps_rewards_reserved_for_review(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_UNKNOWN;
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-unknown:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => '520dcbdf-7cbc-460e-8fde-3f24744abec0',
        ])->assertRedirect();

        $this->assertSame(RewardDelivery::STATUS_REVIEW, RewardDelivery::query()->firstOrFail()->status);
        $this->assertSame(RewardInventoryItem::STATUS_RESERVED, $grant->items->first()->fresh()->status);
    }

    public function test_uncertain_queue_write_can_be_reconciled_without_duplicate_local_delivery(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_UNKNOWN;
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-reconcile:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => '06b66ca4-b22a-46b4-a525-3d7ac79b3775',
        ])->assertRedirect();

        $delivery = RewardDelivery::query()->firstOrFail();
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_QUEUED;
        $reconciled = app(RewardDeliveryReconciler::class)->reconcile($delivery);

        $this->assertSame(RewardDelivery::STATUS_QUEUED, $reconciled->status);
        $this->assertSame(RewardInventoryItem::STATUS_TRANSFERRED, $grant->items->first()->fresh()->status);
        $this->assertDatabaseCount('reward_deliveries', 1);
        $this->assertCount(2, $this->rewardQueue->payloads);
        $this->assertSame(
            $this->rewardQueue->payloads[0]->requestUuid,
            $this->rewardQueue->payloads[1]->requestUuid,
        );
    }

    public function test_reconciliation_restores_reserved_rewards_when_queue_confirms_no_write(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_UNKNOWN;
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-reconcile:2',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => '1e472848-4cc9-4929-aaab-c6dd92f0a236',
        ])->assertRedirect();

        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_FAILED;
        $this->rewardQueue->failureCode = 'reward_queue_write_failed';
        $reconciled = app(RewardDeliveryReconciler::class)
            ->reconcile(RewardDelivery::query()->firstOrFail());

        $this->assertSame(RewardDelivery::STATUS_FAILED, $reconciled->status);
        $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $grant->items->first()->fresh()->status);
    }

    public function test_payload_conflict_stays_in_review_and_does_not_release_rewards(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_UNKNOWN;
        [$user, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $user,
            server: $server,
            grantKey: 'queue-reconcile:3',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );

        $this->actingAs($user)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => $grant->items->modelKeys(),
            'request_token' => 'ace8d55d-30c7-45a9-a779-254ef40f21fa',
        ])->assertRedirect();

        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_FAILED;
        $this->rewardQueue->failureCode = 'reward_queue_payload_conflict';
        $reconciled = app(RewardDeliveryReconciler::class)
            ->reconcile(RewardDelivery::query()->firstOrFail());

        $this->assertSame(RewardDelivery::STATUS_REVIEW, $reconciled->status);
        $this->assertSame('reward_queue_payload_conflict', $reconciled->failure_code);
        $this->assertSame(RewardInventoryItem::STATUS_RESERVED, $grant->items->first()->fresh()->status);
    }

    public function test_scheduler_reconciles_stale_pending_operations_but_does_not_retry_review_forever(): void
    {
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_UNKNOWN;
        [$firstUser, $firstServer] = $this->userWithCharacter();
        $firstGrant = app(RewardInventoryService::class)->grant(
            user: $firstUser,
            server: $firstServer,
            grantKey: 'queue-scheduler:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 1000, 'Adena')],
        );
        $this->actingAs($firstUser)->post('/account/web-inventory/transfers', [
            'game_server_id' => $firstServer->id,
            'character_id' => 9001,
            'inventory_item_ids' => $firstGrant->items->modelKeys(),
            'request_token' => 'd811388a-e3aa-4585-af2b-6cd4892ef1a5',
        ])->assertRedirect();
        $pending = RewardDelivery::query()->firstOrFail();

        [$secondUser, $secondServer] = $this->userWithCharacter(
            server: $firstServer,
            gameLogin: 'RewardPlayerTwo',
        );
        $secondGrant = app(RewardInventoryService::class)->grant(
            user: $secondUser,
            server: $secondServer,
            grantKey: 'queue-scheduler:2',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(4037, 5, 'Coin of Luck')],
        );
        $this->actingAs($secondUser)->post('/account/web-inventory/transfers', [
            'game_server_id' => $secondServer->id,
            'character_id' => 9001,
            'inventory_item_ids' => $secondGrant->items->modelKeys(),
            'request_token' => '3e5a1b36-79ef-426b-b99f-b504257e4d24',
        ])->assertRedirect();
        $review = RewardDelivery::query()->latest('id')->firstOrFail();

        DB::table('reward_deliveries')->where('id', $pending->id)->update([
            'status' => RewardDelivery::STATUS_PENDING,
            'updated_at' => now()->subMinutes(10),
        ]);
        DB::table('reward_deliveries')->where('id', $review->id)->update([
            'updated_at' => now()->subMinutes(10),
        ]);

        $this->rewardQueue->payloads = [];
        $this->rewardQueue->outcome = RewardQueueWriteResult::STATUS_QUEUED;

        $this->artisan('kaevcms:rewards-reconcile --older-than=300')->assertSuccessful();

        $this->assertCount(1, $this->rewardQueue->payloads);
        $this->assertSame($pending->operation_uuid, $this->rewardQueue->payloads[0]->requestUuid);
        $this->assertSame(RewardDelivery::STATUS_QUEUED, $pending->fresh()->status);
        $this->assertSame(RewardDelivery::STATUS_REVIEW, $review->fresh()->status);
    }

    public function test_user_cannot_transfer_another_users_reward_or_character(): void
    {
        $owner = User::factory()->create();
        [$attacker, $server] = $this->userWithCharacter();
        $grant = app(RewardInventoryService::class)->grant(
            user: $owner,
            server: $server,
            grantKey: 'gift:owner:1',
            sourceType: 'admin_gift',
            items: [new RewardGrantItem(57, 100, 'Adena')],
        );

        $this->actingAs($attacker)->post('/account/web-inventory/transfers', [
            'game_server_id' => $server->id,
            'character_id' => 9001,
            'inventory_item_ids' => [$grant->items->first()->id],
            'request_token' => 'f73f998c-40ff-4b03-a02c-688654c5db04',
        ])->assertSessionHasErrors('inventory');

        $this->assertDatabaseCount('reward_deliveries', 0);
        $this->assertSame(RewardInventoryItem::STATUS_AVAILABLE, $grant->items->first()->fresh()->status);
        $this->assertCount(0, $this->rewardQueue->payloads);
    }

    /** @return array{User,GameServer,UserGameAccount} */
    private function userWithCharacter(
        bool $online = false,
        ?GameServer $server = null,
        string $gameLogin = 'RewardPlayer',
    ): array {
        $user = User::factory()->create();
        if ($server === null) {
            [, $server] = $this->freshMobiusServerPair();
        }

        $account = UserGameAccount::factory()->for($user)->registeredOn($server)->create([
            'game_login' => $gameLogin,
            'normalized_login' => strtolower($gameLogin),
        ]);
        $this->gameAccounts->charactersByServer[$server->id] = [[
            'id' => 9001,
            'name' => 'Elvenka',
            'level' => 76,
            'class_id' => 25,
            'race' => 1,
            'gender' => 1,
            'title' => null,
            'online' => $online,
            'clan' => null,
            'last_access' => 0,
            'play_time_seconds' => 0,
            'pvp_kills' => 0,
            'pk_kills' => 0,
            'reputation' => 0,
            'noble' => false,
            'hero' => false,
            'created_at' => null,
        ]];

        return [$user, $server, $account];
    }
}
