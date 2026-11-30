<?php

namespace App\Contracts;

use App\Models\GameServer;

interface GameWorldDriver
{
    /** @return list<string> */
    public function capabilities(GameServer $server): array;

    /** @return list<array<string,mixed>> */
    public function ranking(GameServer $server, string $section, int $limit): array;

    /** @return list<array<string,mixed>> */
    public function heroes(GameServer $server): array;

    /** @return list<array<string,mixed>> */
    public function castleOwners(GameServer $server): array;

    /** @return list<array<string,mixed>> */
    public function charactersForAccount(GameServer $server, string $accountName, int $limit = 100): array;

    /**
     * @param  list<string>  $logins
     * @return list<int> Counts in the same order as the requested logins.
     */
    public function characterCounts(GameServer $server, array $logins): array;

    public function ownerCollation(GameServer $server): ?string;
}
