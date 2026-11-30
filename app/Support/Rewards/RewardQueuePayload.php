<?php

namespace App\Support\Rewards;

use App\Models\RewardDelivery;
use App\Models\RewardDeliveryItem;

/**
 * @phpstan-type QueueItem array{item_id:int,amount:int}
 */
final readonly class RewardQueuePayload
{
    /**
     * @param  list<QueueItem>  $items
     */
    public function __construct(
        public string $requestUuid,
        public int $gameServerId,
        public int $cmsUserId,
        public string $accountName,
        public int $characterId,
        public string $characterName,
        public array $items,
        public string $source = 'web_inventory',
    ) {}

    public static function fromDelivery(RewardDelivery $delivery): self
    {
        return new self(
            requestUuid: $delivery->operation_uuid,
            gameServerId: $delivery->game_server_id,
            cmsUserId: $delivery->user_id,
            accountName: $delivery->account_login,
            characterId: $delivery->character_id,
            characterName: $delivery->character_name,
            items: $delivery->items->map(static fn (RewardDeliveryItem $item): array => [
                'item_id' => $item->item_id,
                'amount' => $item->amount,
            ])->values()->all(),
        );
    }
}
