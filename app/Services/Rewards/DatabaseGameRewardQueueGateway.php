<?php

namespace App\Services\Rewards;

use App\Contracts\GameRewardQueueGateway;
use App\Contracts\GameServerDatabaseGateway;
use App\Models\GameServer;
use App\Support\Rewards\RewardQueueCapabilities;
use App\Support\Rewards\RewardQueueDiagnostic;
use App\Support\Rewards\RewardQueuePayload;
use App\Support\Rewards\RewardQueueRowStatus;
use App\Support\Rewards\RewardQueueWriteResult;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class DatabaseGameRewardQueueGateway implements GameRewardQueueGateway
{
    private const TABLE = 'kaev_reward_queue';

    /** @var list<string> */
    private const REQUIRED_COLUMNS = [
        'request_uuid',
        'line_number',
        'game_server_id',
        'source',
        'cms_user_id',
        'account_name',
        'character_id',
        'character_name',
        'item_id',
        'amount',
        'status',
        'attempts',
        'error_message',
        'created_at',
        'processing_started_at',
        'processed_at',
    ];

    public function __construct(private readonly GameServerDatabaseGateway $database) {}

    public function capabilities(GameServer $server): RewardQueueCapabilities
    {
        try {
            return $this->database->run($server, static function (Connection $connection): RewardQueueCapabilities {
                $schema = $connection->getSchemaBuilder();

                if (! $schema->hasTable(self::TABLE)) {
                    return RewardQueueCapabilities::unsupported(RewardQueueDiagnostic::NotInstalled->value);
                }

                if (! $schema->hasColumns(self::TABLE, self::REQUIRED_COLUMNS)) {
                    return RewardQueueCapabilities::unsupported(RewardQueueDiagnostic::SchemaInvalid->value);
                }

                return RewardQueueCapabilities::supported();
            });
        } catch (Throwable $exception) {
            Log::warning('GameServer reward queue capability check failed.', [
                'game_server_id' => $server->id,
                'exception_class' => $exception::class,
            ]);

            return RewardQueueCapabilities::unsupported(RewardQueueDiagnostic::Unavailable->value);
        }
    }

    public function deliveriesSettled(GameServer $server, array $deliveries): bool
    {
        if ($deliveries === [] || count($deliveries) > 100) {
            return false;
        }
        try {
            return $this->database->run($server, function (Connection $connection) use ($server, $deliveries): bool {
                $schema = $connection->getSchemaBuilder();
                if (! $schema->hasTable(self::TABLE) || ! $schema->hasColumns(self::TABLE, self::REQUIRED_COLUMNS)) {
                    return false;
                }

                $expectedByRequest = [];
                $expectedCount = 0;
                foreach ($deliveries as $payload) {
                    $expected = $this->rows($payload);
                    if ($payload->gameServerId !== $server->id || $expected === [] || isset($expectedByRequest[$payload->requestUuid])) {
                        return false;
                    }
                    $expectedByRequest[$payload->requestUuid] = $expected;
                    $expectedCount += count($expected);
                }

                $records = $this->rowsForRequests($connection, array_keys($expectedByRequest), $expectedCount + 1);
                if ($records->count() !== $expectedCount) {
                    return false;
                }
                $actualByRequest = $records->groupBy('request_uuid');
                foreach ($expectedByRequest as $uuid => $expected) {
                    $actual = $actualByRequest->get($uuid);
                    if ($actual === null || ! $this->verifyRows($actual->values(), $expected)->isQueued()) {
                        return false;
                    }
                    foreach ($actual as $row) {
                        if (! in_array($row['status'] ?? null, [RewardQueueRowStatus::Delivered->value, RewardQueueRowStatus::Failed->value], true)) {
                            return false;
                        }
                    }
                }

                return true;
            });
        } catch (Throwable) {
            return false;
        }
    }

    public function enqueue(GameServer $server, RewardQueuePayload $payload): RewardQueueWriteResult
    {
        $rows = $this->rows($payload);
        if ($rows === []) {
            return RewardQueueWriteResult::failed(RewardQueueDiagnostic::EmptyPayload->value);
        }

        try {
            return $this->database->run($server, function (Connection $connection) use ($payload, $rows): RewardQueueWriteResult {
                return $connection->transaction(function () use ($connection, $payload, $rows): RewardQueueWriteResult {
                    $existing = $this->existingRows($connection, $payload->requestUuid);
                    if ($existing->isNotEmpty()) {
                        return $this->verifyRows($existing, $rows);
                    }

                    $connection->table(self::TABLE)->insert($rows);

                    return $this->verifyRows(
                        $this->existingRows($connection, $payload->requestUuid),
                        $rows,
                    );
                }, 3);
            });
        } catch (Throwable) {
            return $this->confirmAfterError($server, $payload->requestUuid, $rows);
        }
    }

    /** @return list<array<string,mixed>> */
    private function rows(RewardQueuePayload $payload): array
    {
        if (! Str::isUuid($payload->requestUuid)) {
            return [];
        }

        $timestamp = now('UTC')->format('Y-m-d H:i:s');
        $rows = [];

        foreach ($payload->items as $index => $item) {
            $itemId = $item['item_id'];
            $amount = $item['amount'];
            if ($itemId <= 0 || $amount <= 0) {
                return [];
            }

            $rows[] = [
                'request_uuid' => $payload->requestUuid,
                'line_number' => $index + 1,
                'game_server_id' => $payload->gameServerId,
                'source' => $payload->source,
                'cms_user_id' => $payload->cmsUserId,
                'account_name' => $payload->accountName,
                'character_id' => $payload->characterId,
                'character_name' => $payload->characterName,
                'item_id' => $itemId,
                'amount' => $amount,
                'status' => RewardQueueRowStatus::Pending->value,
                'attempts' => 0,
                'error_message' => null,
                'created_at' => $timestamp,
                'processing_started_at' => null,
                'processed_at' => null,
            ];
        }

        return $rows;
    }

    /** @return Collection<int,array<string,mixed>> */
    private function existingRows(Connection $connection, string $requestUuid): Collection
    {
        return $this->rowsForRequests($connection, [$requestUuid]);
    }

    /**
     * @param  list<string>  $requestUuids
     * @return Collection<int,array<string,mixed>>
     */
    private function rowsForRequests(Connection $connection, array $requestUuids, ?int $limit = null): Collection
    {
        $query = $connection->table(self::TABLE)
            ->whereIn('request_uuid', $requestUuids)
            ->orderBy('request_uuid')->orderBy('line_number');
        if ($limit !== null) {
            $query->limit($limit);
        }
        $records = $query->get([
            'request_uuid',
            'line_number',
            'game_server_id',
            'source',
            'cms_user_id',
            'account_name',
            'character_id',
            'character_name',
            'item_id',
            'amount',
            'status',
        ]);

        /** @var Collection<int,array<string,mixed>> $rows */
        $rows = $records
            ->map(static fn (object $record): array => get_object_vars($record))
            ->values();

        return $rows;
    }

    /**
     * @param  Collection<int,array<string,mixed>>  $existing
     * @param  list<array<string,mixed>>  $expected
     */
    private function verifyRows(Collection $existing, array $expected): RewardQueueWriteResult
    {
        if ($existing->count() !== count($expected)) {
            return RewardQueueWriteResult::failed(RewardQueueDiagnostic::PayloadConflict->value);
        }

        foreach ($expected as $index => $row) {
            $actual = $existing->get($index);
            if (! is_array($actual) || ! $this->rowMatches($actual, $row)) {
                return RewardQueueWriteResult::failed(RewardQueueDiagnostic::PayloadConflict->value);
            }
        }

        return RewardQueueWriteResult::queued();
    }

    /**
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $expected
     */
    private function rowMatches(array $actual, array $expected): bool
    {
        return (string) ($actual['request_uuid'] ?? '') === (string) $expected['request_uuid']
            && (int) ($actual['line_number'] ?? 0) === (int) $expected['line_number']
            && (int) ($actual['game_server_id'] ?? 0) === (int) $expected['game_server_id']
            && (string) ($actual['source'] ?? '') === (string) $expected['source']
            && (int) ($actual['cms_user_id'] ?? 0) === (int) $expected['cms_user_id']
            && (string) ($actual['account_name'] ?? '') === (string) $expected['account_name']
            && (int) ($actual['character_id'] ?? 0) === (int) $expected['character_id']
            && (string) ($actual['character_name'] ?? '') === (string) $expected['character_name']
            && (int) ($actual['item_id'] ?? 0) === (int) $expected['item_id']
            && (int) ($actual['amount'] ?? 0) === (int) $expected['amount'];
    }

    /** @param list<array<string,mixed>> $expected */
    private function confirmAfterError(
        GameServer $server,
        string $requestUuid,
        array $expected,
    ): RewardQueueWriteResult {
        try {
            return $this->database->run($server, function (Connection $connection) use ($requestUuid, $expected): RewardQueueWriteResult {
                $rows = $this->existingRows($connection, $requestUuid);
                if ($rows->isEmpty()) {
                    return RewardQueueWriteResult::failed(RewardQueueDiagnostic::WriteFailed->value);
                }

                return $this->verifyRows($rows, $expected);
            });
        } catch (Throwable) {
            return RewardQueueWriteResult::unknown(RewardQueueDiagnostic::WriteUnknown->value);
        }
    }
}
