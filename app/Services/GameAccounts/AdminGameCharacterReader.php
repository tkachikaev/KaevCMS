<?php

namespace App\Services\GameAccounts;

use App\Contracts\GameAccountGateway;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Services\Servers\ExternalServerCooldown;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Shared read-only character catalogue access for administration pages. */
final class AdminGameCharacterReader
{
    private const GAME_CATALOGUE = 'admin-game-catalogue';

    public function __construct(
        private readonly GameAccountGateway $gateway,
        private readonly ExternalServerCooldown $cooldown,
    ) {}

    /**
     * @param  list<string>  $logins
     * @return list<int>|null
     */
    public function counts(LoginServer $server, array $logins): ?array
    {
        if ($logins === []) {
            return [];
        }
        $worlds = $server->gameServers()->get();
        if ($worlds->isEmpty() || $worlds->contains(fn (GameServer $world): bool => ! $this->canReadWorld($world))) {
            return null;
        }
        $totals = array_fill(0, count($logins), 0);
        foreach ($worlds as $world) {
            $counts = $this->readWorld($world, fn (): array => $this->gateway->characterCounts($world, $logins));
            if ($counts === null || count($counts) !== count($totals)) {
                return null;
            }
            foreach ($counts as $index => $count) {
                $totals[$index] += $count;
            }
        }

        return $totals;
    }

    /**
     * @template T of array
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    public function readWorld(GameServer $server, callable $read): ?array
    {
        if (! $this->canReadWorld($server)) {
            return null;
        }
        try {
            if ($this->gateway->supportsGameServer($server) === false) {
                return null;
            }

            return $read();
        } catch (Throwable $exception) {
            $this->cooldown->trip(self::GAME_CATALOGUE, $server->id);
            Log::warning('Admin game character read failed.', ['game_server_id' => $server->id, 'exception_class' => $exception::class]);

            return null;
        }
    }

    private function canReadWorld(GameServer $server): bool
    {
        return $server->connectionConfigured()
            && ! $this->cooldown->isCoolingDown(ExternalServerCooldown::GAME_SERVER, $server->id)
            && ! $this->cooldown->isCoolingDown(self::GAME_CATALOGUE, $server->id);
    }
}
