<?php

namespace App\Services\Rewards;

use App\Auth\AdminPermission;
use App\Models\Admin;
use App\Models\GameServer;
use App\Models\RewardInventoryGrant;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Rewards\RewardGrantItem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AdminRewardInventoryService
{
    public const MAX_ITEM_ID = 2147483647;

    public function __construct(
        private readonly RewardInventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function grant(Admin $admin, User $user, GameServer $server, int $itemId, int $amount, string $key, string $reason): RewardInventoryGrant
    {
        $reason = $this->reason($reason);
        if ($itemId < 1 || $itemId > self::MAX_ITEM_ID || $amount < 1 || Str::isUuid($key) === false) {
            throw new InvalidArgumentException('Invalid inventory grant.');
        }

        return DB::transaction(function () use ($admin, $user, $server, $itemId, $amount, $key, $reason): RewardInventoryGrant {
            // Acquire the owner's lock before any consistent read in this transaction.
            // Under MySQL REPEATABLE READ a waiting replay must see the committed grant.
            User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorize($admin);
            $grant = $this->inventory->grant(
                user: $user,
                server: $server,
                grantKey: 'admin-inventory:'.Str::lower($key),
                sourceType: 'admin_inventory',
                items: [new RewardGrantItem($itemId, $amount)],
                sourceReference: hash('sha256', $admin->id.':'.$reason),
                sourceLabel: __('rewards.inventory.manual_source'),
                actor: $admin,
            );

            if ($grant->wasRecentlyCreated) {
                $this->record($admin, $user, 'reward.inventory_admin_granted', [
                    'grant_id' => $grant->id,
                    'game_server_id' => $server->id,
                    'item_id' => $itemId,
                    'amount' => $amount,
                    'reason' => $reason,
                ]);
            }

            return $grant;
        }, 3);
    }

    public function revoke(Admin $admin, User $user, int $inventoryItemId, int $amount, int $expectedAmount, string $reason): void
    {
        $reason = $this->reason($reason);
        if ($amount < 1 || $expectedAmount < $amount) {
            throw new InvalidArgumentException('Invalid inventory withdrawal.');
        }

        DB::transaction(function () use ($admin, $user, $inventoryItemId, $amount, $expectedAmount, $reason): void {
            // Acquire the owner's lock before any consistent read in this transaction.
            // Under MySQL REPEATABLE READ a waiting replay must see the committed grant.
            User::query()->lockForUpdate()->findOrFail($user->id);
            $this->authorize($admin);
            $item = RewardInventoryItem::query()->where('user_id', $user->id)
                ->lockForUpdate()->findOrFail($inventoryItemId);
            if ($item->status !== RewardInventoryItem::STATUS_AVAILABLE || (string) $item->getRawOriginal('amount') !== (string) $expectedAmount) {
                throw new InvalidArgumentException('Inventory item is no longer available.');
            }

            // Preserve the original amount: grant replays compare it, and
            // historic delivery rows may reference this exact inventory item.
            $item->forceFill(['status' => RewardInventoryItem::STATUS_REVOKED])->saveOrFail();
            $remaining = $item->amount - $amount;
            $replacementId = null;
            if ($remaining > 0) {
                $replacement = $this->inventory->grant(
                    user: $user,
                    server: $item->gameServer,
                    grantKey: 'admin-inventory-remainder:'.$item->id,
                    sourceType: 'admin_inventory_remainder',
                    items: [new RewardGrantItem($item->item_id, $remaining, $item->item_name)],
                    sourceReference: (string) $item->id,
                    sourceLabel: $item->grant->source_type === 'donation_exchange' ? __('Wallet transfer') : ($item->grant->source_label ?: $item->grant->source_type),
                    actor: $admin,
                );
                $replacementId = $replacement->items->firstOrFail()->id;
            }

            $this->record($admin, $user, 'reward.inventory_admin_revoked', [
                'inventory_item_id' => $item->id,
                'replacement_item_id' => $replacementId,
                'game_server_id' => $item->game_server_id,
                'item_id' => $item->item_id,
                'amount_before' => $item->amount,
                'amount_removed' => $amount,
                'amount_after' => $remaining,
                'reason' => $reason,
            ]);
        }, 3);
    }

    private function authorize(Admin $admin): void
    {
        $actor = auth('admin')->user();
        $current = Admin::query()->sharedLock()->find($admin->id);
        if (
            ($actor instanceof Admin) === false || $actor->id !== $admin->id
            || $current === null || $current->is_active === false || $current->hasPermission(AdminPermission::RewardsManage) === false
        ) {
            throw new AuthorizationException;
        }
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_check_encoding($reason, 'UTF-8') === false || mb_strlen($reason) > 190) {
            throw new InvalidArgumentException('Invalid inventory adjustment reason.');
        }

        return $reason;
    }

    /** @param  array<string, mixed>  $details */
    private function record(Admin $admin, User $user, string $action, array $details): void
    {
        if ($this->audit->success('reward', $action, $admin, $user, $details) === null) {
            throw new RuntimeException('Unable to record inventory adjustment.');
        }
    }
}
