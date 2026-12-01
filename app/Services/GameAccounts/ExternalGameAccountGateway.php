<?php

namespace App\Services\GameAccounts;

use App\Contracts\GameAccountGateway;
use App\Contracts\LoginServerDriver;
use App\Models\GameServer;
use App\Models\LoginServer;
use App\Services\GameWorld\GameWorldDriverResolver;
use App\Services\Servers\MySqlExternalConnection;
use App\Services\Servers\ServerDriverRegistry;
use App\Support\GameAccounts\ExternalGameAccountState;
use App\Support\GameAccounts\ExternalGameAccountWriteResult;
use App\Support\GameAccounts\PreparedGameAccount;
use App\Support\UniversalDrivers\BundledProfileCatalog;
use App\Support\UniversalDrivers\ConnectionProfileSnapshots;
use App\Support\UniversalDrivers\ProfileDatabaseEncoding;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ExternalGameAccountGateway implements GameAccountGateway
{
    public function __construct(
        private readonly LoginServerDriverResolver $loginDrivers,
        private readonly MySqlExternalConnection $connection,
        private readonly GameWorldDriverResolver $worldDrivers,
    ) {}

    public function supportsLoginServer(LoginServer $loginServer): bool
    {
        return $this->loginDrivers->supports($loginServer);
    }

    public function supportsGameServer(GameServer $gameServer): bool
    {
        $login = $gameServer->loginServer;
        if (! $login instanceof LoginServer || ! $this->supportsLoginServer($login)) {
            return false;
        }
        try {
            $gameProfile = app(ConnectionProfileSnapshots::class)->get($gameServer);
            $loginProfile = app(ConnectionProfileSnapshots::class)->get($login);
        } catch (RuntimeException) {
            // Connection configuration or snapshot integrity changed: do not
            // advertise unsafe game-account operations to the player.
            return false;
        }
        $bundled = (new BundledProfileCatalog)->all();
        $game = $gameProfile ?? $bundled['game:'.$gameServer->driver] ?? null;
        $loginDefinition = $loginProfile ?? $bundled['login:'.$login->driver] ?? null;
        if ($game === null || $loginDefinition === null
            || ($game['config']['characters']['owner']['identity'] ?? null) !== 'login'
            || ($loginDefinition['config']['accounts']['ownership']['identity'] ?? null) !== 'login'
            || ! in_array('characters', $game['config']['capabilities'], true)) {
            return false;
        }

        // Without a verified mapping, keep matching families. The legacy
        // Mobius LoginServer identifier belongs to the same Mobius family.
        $family = $login->driver === ServerDriverRegistry::MOBIUS_LEGACY_LOGIN_DRIVER
            ? ServerDriverRegistry::MOBIUS_DRIVER
            : $login->driver;

        return $gameProfile !== null || $loginProfile !== null || $family === $gameServer->driver;
    }

    public function prepareAccount(LoginServer $loginServer, string $login, string $password, string $email): PreparedGameAccount
    {
        return new PreparedGameAccount(
            login: trim($login),
            credential: $this->loginDrivers->resolve($loginServer)->encodePassword($password),
            email: Str::lower(trim($email)),
        );
    }

    public function inspectPreparedAccount(LoginServer $loginServer, PreparedGameAccount $account): ExternalGameAccountState
    {
        return $this->withLoginConnection($loginServer, fn (Connection $database, LoginServerDriver $driver): ExternalGameAccountState => $driver->inspect($database, $account), $account);
    }

    public function createPreparedAccount(LoginServer $loginServer, PreparedGameAccount $account): ExternalGameAccountWriteResult
    {
        return $this->withLoginConnection($loginServer, function (Connection $database, LoginServerDriver $driver) use ($account): ExternalGameAccountWriteResult {
            try {
                $driver->create($database, $account);
            } catch (QueryException $exception) {
                if ($this->isDuplicateKey($exception)) {
                    return ExternalGameAccountWriteResult::AlreadyExists;
                }
                throw $exception;
            }

            return ExternalGameAccountWriteResult::Created;
        }, $account);
    }

    public function changePassword(LoginServer $loginServer, string $login, string $password): bool
    {
        return $this->withLoginConnection($loginServer, fn (Connection $database, LoginServerDriver $driver): bool => $driver->changePassword($database, $login, $password));
    }

    public function accountSummary(LoginServer $loginServer, string $login): ?array
    {
        return $this->withLoginConnection($loginServer, fn (Connection $database, LoginServerDriver $driver): ?array => $driver->summary($database, $login), lookupOnly: true);
    }

    public function accountPage(LoginServer $loginServer, string $prefix = '', ?string $after = null, int $limit = 50): array
    {
        return $this->withLoginConnection($loginServer, fn (Connection $database, LoginServerDriver $driver): array => $driver->accountPage($database, $prefix, $after, $limit), lookupOnly: true);
    }

    public function ownershipCompatible(LoginServer $loginServer, GameServer $gameServer): bool
    {
        if ($gameServer->login_server_id !== $loginServer->id || ! $this->supportsGameServer($gameServer)) {
            return false;
        }
        $login = $this->withLoginConnection($loginServer, fn (Connection $database, LoginServerDriver $driver): ?string => $driver->loginCollation($database), lookupOnly: true);

        return $login !== null && $login === $this->worldDrivers->resolve($gameServer)->ownerCollation($gameServer);
    }

    public function characterCounts(GameServer $gameServer, array $logins): array
    {
        if (! $this->supportsGameServer($gameServer)) {
            throw new RuntimeException('The selected GameServer driver does not support characters.');
        }

        return $this->worldDrivers->resolve($gameServer)->characterCounts($gameServer, $logins);
    }

    public function characters(GameServer $gameServer, string $login): array
    {
        if (! $this->supportsGameServer($gameServer)) {
            throw new RuntimeException('The selected GameServer driver does not support characters.');
        }

        $rows = $this->worldDrivers->resolve($gameServer)->charactersForAccount($gameServer, $login, $this->characterLimit());

        return array_map(fn (array $row): array => [
            'id' => (int) ($row['id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'level' => (int) ($row['level'] ?? 0),
            'class_id' => (int) ($row['class_id'] ?? 0),
            'race' => (int) ($row['race'] ?? 0),
            'gender' => (int) ($row['gender'] ?? 0),
            'title' => trim((string) ($row['title'] ?? '')) !== '' ? trim((string) $row['title']) : null,
            'online' => (int) ($row['online'] ?? 0) === 1,
            'clan' => trim((string) ($row['clan_name'] ?? '')) !== '' ? trim((string) $row['clan_name']) : null,
            'last_access' => max(0, (int) ($row['last_seen_at_ms'] ?? 0)),
            'play_time_seconds' => max(0, (int) ($row['play_time_seconds'] ?? 0)),
            'pvp_kills' => max(0, (int) ($row['pvp_kills'] ?? 0)),
            'pk_kills' => max(0, (int) ($row['pk_kills'] ?? 0)),
            'reputation' => (int) ($row['reputation'] ?? 0),
            'noble' => (int) ($row['noble'] ?? 0) === 1,
            'hero' => (int) ($row['hero'] ?? 0) === 1,
            'created_at' => $this->parseCharacterCreatedAt($row['created_at'] ?? null),
        ], $rows);
    }

    /**
     * @template T
     *
     * @param  Closure(Connection, LoginServerDriver): T  $callback
     * @return T
     */
    private function withLoginConnection(LoginServer $loginServer, Closure $callback, ?PreparedGameAccount $account = null, bool $lookupOnly = false): mixed
    {
        $operation = $this->loginDrivers->forOperation($loginServer, $lookupOnly);
        $driver = $operation['driver'];
        if ($account !== null && ! $driver->acceptsCredential($account->credential)) {
            throw new RuntimeException('The prepared credential does not match the selected LoginServer driver.');
        }

        return $this->connection->run('kaevcms_game_account_', ProfileDatabaseEncoding::apply([
            'host' => $loginServer->database_host,
            'port' => $loginServer->database_port,
            'database' => $loginServer->database_name,
            'username' => $loginServer->database_username,
            'password' => $loginServer->databasePassword() ?? '',
            'charset' => $loginServer->database_charset,
            'tls_ca' => $loginServer->database_tls_ca,
        ], $operation['snapshot']), fn (Connection $database) => $callback($database, $driver));
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $driverCode = $exception->errorInfo[1] ?? null;

        return (string) $exception->getCode() === '23000' && (int) $driverCode === 1062;
    }

    private function parseCharacterCreatedAt(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }

        if (! is_scalar($value)) {
            return null;
        }

        $date = trim((string) $value);
        if ($date === '' || str_starts_with($date, '0000-00-00')) {
            return null;
        }

        try {
            return CarbonImmutable::parse($date)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function characterLimit(): int
    {
        return max(1, min(100, (int) config('cms.external_database.character_limit', 50)));
    }
}
