<?php

namespace Tests\Feature\Admin;

use App\Auth\AdminRole;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\GameServer;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Rewards\AdminRewardInventoryService;
use App\Services\Rewards\RewardInventoryService;
use App\Support\Rewards\RewardGrantItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebInventoryAdministrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_grant_is_idempotent_and_requires_matching_operation(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $user = User::factory()->create();
        $server = GameServer::factory()->create();
        $payload = [
            'server' => $server->id, 'item_id' => 57, 'amount' => 100,
            'operation_key' => (string) Str::uuid(), 'reason' => 'Event prize', 'confirm' => '1',
        ];

        $url = route('admin.rewards.inventory.grant', $user);
        $this->actingAs($admin, 'admin')->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, [...$payload, 'amount' => 200])->assertSessionHasErrors('inventory');
        $this->post($url, [...$payload, 'reason' => 'Different reason'])->assertSessionHasErrors('inventory');

        $this->assertDatabaseCount('reward_inventory_items', 1);
        $this->assertDatabaseHas('reward_inventory_items', [
            'user_id' => $user->id, 'game_server_id' => $server->id, 'item_id' => 57, 'amount' => 100, 'status' => 'available',
        ]);
        $this->assertSame(1, AuditLog::query()->where('action', 'reward.inventory_admin_granted')->count());
    }

    public function test_grant_and_withdrawal_allow_empty_reason_without_grant_confirmation(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $user = User::factory()->create();
        $server = GameServer::factory()->create();
        $this->actingAs($admin, 'admin')->post(route('admin.rewards.inventory.grant', $user), [
            'server' => (string) $server->id, 'item_id' => '453', 'amount' => '100',
            'operation_key' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $item = RewardInventoryItem::query()->where('user_id', $user->id)->sole();
        $this->assertSame(453, $item->item_id);
        $this->assertSame(100, $item->amount);
        $this->post(route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]), [
            'amount' => 100, 'expected_amount' => 100, 'reason' => '',
        ])->assertSessionHasErrors('confirm');
        $this->post(route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]), [
            'amount' => '100', 'expected_amount' => '100', 'reason' => '', 'confirm' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(RewardInventoryItem::STATUS_REVOKED, $item->fresh()->status);
        $this->assertSame(2, AuditLog::query()->where('target_type', 'user')->where('target_id', (string) $user->id)
            ->whereIn('action', ['reward.inventory_admin_granted', 'reward.inventory_admin_revoked'])->count());
    }

    public function test_partial_withdrawal_preserves_grant_replay_and_full_withdrawal_cannot_repeat(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Administrator]);
        $user = User::factory()->create();
        $server = GameServer::factory()->create();
        $inventory = app(RewardInventoryService::class);
        $grant = $inventory->grant($user, $server, 'original-test', 'promo_code', [new RewardGrantItem(57, 100)]);
        $item = $grant->items->firstOrFail();
        $url = route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]);
        $payload = ['amount' => 30, 'expected_amount' => 100, 'reason' => 'Correct prize', 'confirm' => '1'];

        $this->actingAs($admin, 'admin')->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasErrors('inventory');
        $this->assertDatabaseHas('reward_inventory_items', ['id' => $item->id, 'amount' => 100, 'status' => 'revoked']);
        $this->assertSame($grant->id, $inventory->grant($user, $server, 'original-test', 'promo_code', [new RewardGrantItem(57, 100)])->id);
        $remainder = RewardInventoryItem::query()->where('user_id', $user->id)->where('status', 'available')->sole();
        $this->assertSame(70, $remainder->amount);

        $this->post(route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $remainder->id]), [
            'amount' => 70, 'expected_amount' => 70, 'reason' => 'Remove remainder', 'confirm' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, RewardInventoryItem::query()->where('status', 'available')->count());
        $this->assertSame(2, AuditLog::query()->where('action', 'reward.inventory_admin_revoked')->count());
    }

    public function test_other_users_reserved_transferred_and_stale_items_cannot_be_withdrawn(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $server = GameServer::factory()->create();
        $grant = app(RewardInventoryService::class)->grant($user, $server, 'protected-test', 'shop', [new RewardGrantItem(57, 10)]);
        $item = $grant->items->firstOrFail();
        $payload = ['amount' => 5, 'expected_amount' => 10, 'reason' => 'Test withdrawal', 'confirm' => '1'];

        $this->actingAs($admin, 'admin')->post(route('admin.rewards.inventory.revoke', ['user' => $other, 'item' => $item->id]), $payload)->assertNotFound();
        $url = route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]);
        $this->post($url, [...$payload, 'expected_amount' => 9])->assertSessionHasErrors('inventory');
        $this->post($url, [...$payload, 'amount' => 11])->assertSessionHasErrors('inventory');
        foreach (['reserved', 'transferred'] as $status) {
            $item->forceFill(['status' => $status])->save();
            $this->post($url, $payload)->assertSessionHasErrors('inventory');
            $this->assertDatabaseHas('reward_inventory_items', ['id' => $item->id, 'status' => $status, 'amount' => 10]);
        }
        $this->assertSame(0, AuditLog::query()->where('action', 'reward.inventory_admin_revoked')->count());
    }

    public function test_history_is_scoped_to_the_user_and_shows_the_actual_adjustment(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $server = GameServer::factory()->create();
        $this->actingAs($admin, 'admin');
        $inventory = app(AdminRewardInventoryService::class);
        $grant = $inventory->grant($admin, $user, $server, 57, 100, (string) Str::uuid(), 'Visible inventory grant');
        $inventory->grant($admin, $other, $server, 57, 200, (string) Str::uuid(), 'Unrelated user grant');
        $inventory->revoke($admin, $user, $grant->items->firstOrFail()->id, 30, 100, 'Visible withdrawal');

        $this->get(route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'history' => 1]))
            ->assertOk()->assertSee('Visible inventory grant')->assertSee('Visible withdrawal')
            ->assertSee('−30')->assertDontSee('Unrelated user grant');
    }

    public function test_audit_failure_rolls_back_withdrawal_and_grant(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::Owner]);
        $user = User::factory()->create();
        $server = GameServer::factory()->create();
        $grant = app(RewardInventoryService::class)->grant($user, $server, 'audit-test', 'shop', [new RewardGrantItem(57, 10)]);
        $item = $grant->items->firstOrFail();

        $this->mock(AuditLogger::class)->shouldReceive('success')->andReturnNull();
        $this->actingAs($admin, 'admin')->post(route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]), [
            'amount' => 5, 'expected_amount' => 10, 'reason' => 'Audit failure', 'confirm' => '1',
        ])->assertSessionHasErrors('inventory');
        $this->post(route('admin.rewards.inventory.grant', $user), [
            'server' => $server->id, 'item_id' => 57, 'amount' => 10, 'operation_key' => (string) Str::uuid(),
            'reason' => 'Audit failure', 'confirm' => '1',
        ])->assertSessionHasErrors('inventory');

        $this->assertDatabaseCount('reward_inventory_items', 1);
        $this->assertDatabaseCount('reward_inventory_grants', 1);
        $this->assertDatabaseHas('reward_inventory_items', ['id' => $item->id, 'status' => 'available', 'amount' => 10]);
    }

    public function test_catalogue_icons_and_inventory_permissions(): void
    {
        $user = User::factory()->create();
        $server = GameServer::factory()->create(['chronicle' => 'Interlude']);
        $grant = app(RewardInventoryService::class)->grant($user, $server, 'icons-test', 'shop', [new RewardGrantItem(57, 20)]);
        $item = $grant->items->firstOrFail();
        $directory = storage_path('framework/testing/inventory-icons-'.Str::uuid());
        File::ensureDirectoryExists($directory.'/items/common');
        File::put($directory.'/items/common/57.webp', 'icon fixture');
        config(['cms.game_assets.uploads_path' => $directory]);

        try {
            $url = route('admin.rewards.inventory.show', ['user' => $user, 'server' => $server->id, 'q' => '57']);
            $owner = Admin::factory()->create(['role' => AdminRole::Owner]);
            $this->actingAs($owner, 'admin')->get($url)->assertOk()
                ->assertSee('/uploads/game-assets/items/common/57.webp')->assertSee('ID 57')->assertSee('data-testid="admin-inventory-grant"', false);

            $catalogue = route('admin.rewards.inventory.catalogue', ['user' => $user, 'server' => $server, 'q' => '57']);
            $this->getJson($catalogue)->assertOk()->assertJsonPath('items.0.id', 57);

            $auditor = Admin::factory()->create(['role' => AdminRole::Auditor]);
            $this->actingAs($auditor, 'admin')->get($url)->assertOk()
                ->assertSee('/uploads/game-assets/items/common/57.webp')->assertDontSee('data-testid="admin-inventory-grant"', false);
            $this->getJson($catalogue)->assertForbidden();
            $this->post(route('admin.rewards.inventory.grant', $user), [])->assertForbidden();
            $this->post(route('admin.rewards.inventory.revoke', ['user' => $user, 'item' => $item->id]), [])->assertForbidden();

            $editor = Admin::factory()->create(['role' => AdminRole::Editor]);
            $this->actingAs($editor, 'admin')->get($url)->assertForbidden();
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
