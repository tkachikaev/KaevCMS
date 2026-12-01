<?php

namespace App\Services\Servers;

use App\Models\GameServer;
use App\Models\LoginServer;
use App\Models\UserGameAccount;
use App\Services\AuditLogger;
use App\Services\GameServerDeletionImpact;
use App\Services\GameServerSettings;
use App\Support\UniversalDrivers\BundledProfileCatalog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

final class GameServerAdministration
{
    public const CONNECTION_CONNECT = 'connect';

    public const CONNECTION_DISCONNECT = 'disconnect';

    public const CONNECTION_PRESERVE = 'preserve';

    public function __construct(
        private readonly GameServerSettings $settings,
        private readonly GameServerDeletionImpact $deletionImpact,
        private readonly ServerConnectionTester $tester,
        private readonly ServerDatabaseState $databaseState,
        private readonly AuditLogger $audit,
        private readonly ServerAuditValues $auditValues,
    ) {}

    /** @return array<string, mixed> */
    public function testStored(GameServer $server): array
    {
        $server->loadMissing('loginServer');
        $loginServer = $server->loginServer;

        if (! $loginServer instanceof LoginServer) {
            $report = [
                'connected' => false,
                'compatible' => null,
                'driver_ready' => false,
                'error' => 'login_server_missing',
                'checks' => [],
            ];
            $this->databaseState->apply($server, $report);

            return $report;
        }

        $report = $this->tester->testGameServer($server);
        $this->databaseState->apply($server, $report);
        $this->auditConnectionTest($report, $server, $loginServer);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function test(
        array $values,
        LoginServer $loginServer,
        ?GameServer $server,
        string $targetName,
    ): array {
        $values += ['database_tls_ca' => $server?->database_tls_ca];
        if ($server instanceof GameServer
            && ! (bool) ($values['use_login_server_connection'] ?? true)
            && trim((string) ($values['database_password'] ?? '')) === '') {
            $values['database_password'] = $server->databasePassword() ?? '';
        }

        $report = $this->tester->testGameValues($values, $loginServer);
        $this->auditConnectionTest($report, $server ?? $targetName, $loginServer);

        return $report;
    }

    /**
     * @param  array{name: string, rates?: string|null, chronicle?: string|null, mode?: string|null, translations?: array<string, string>, maintenance_enabled?: bool, maintenance_messages?: array<string, string>, statistics_enabled?: bool, statistics_level_enabled?: bool, statistics_pvp_enabled?: bool, statistics_pk_enabled?: bool, statistics_play_time_enabled?: bool, statistics_heroes_enabled?: bool, statistics_castles_enabled?: bool, statistics_level_limit?: int, statistics_pvp_limit?: int, statistics_pk_limit?: int, statistics_play_time_limit?: int}  $profileValues
     * @param  array<string, mixed>|null  $connectionValues
     * @return array{server: GameServer, created: bool}
     */
    public function save(
        ?GameServer $server,
        array $profileValues,
        string $connectionMode = self::CONNECTION_PRESERVE,
        ?array $connectionValues = null,
    ): array {
        if ($connectionValues !== null) {
            $connectionValues += ['database_tls_ca' => $server?->database_tls_ca];
        }
        if ($connectionMode === self::CONNECTION_CONNECT && is_array($connectionValues) &&
            ! isset((new BundledProfileCatalog)->all()['game:'.(string) ($connectionValues['driver'] ?? '')])) {
            $login = LoginServer::query()->findOrFail((int) ($connectionValues['login_server_id'] ?? 0));
            $candidate = $connectionValues;
            if ($server !== null && ! (bool) ($candidate['use_login_server_connection'] ?? true) &&
                trim((string) ($candidate['database_password'] ?? '')) === '') {
                $candidate['database_password'] = $server->databasePassword() ?? '';
            }
            $report = $this->tester->testGameValues($candidate, $login);
            if (! $this->databaseState->isConfigured($report)) {
                throw ValidationException::withMessages(['driver' => __('The driver must pass a real database compatibility check before it can be applied.')]);
            }

            return DB::transaction(function () use ($server, $profileValues, $connectionMode, $connectionValues): array {
                $saved = $this->saveUnchecked($server, $profileValues, $connectionMode, $connectionValues);
                app(UniversalDriverActivation::class)->apply($saved['server']);

                return $saved;
            });
        }

        return $this->saveUnchecked($server, $profileValues, $connectionMode, $connectionValues);
    }

    /**
     * @param  array<string,mixed>  $profileValues
     * @param  array<string,mixed>|null  $connectionValues
     * @return array{server:GameServer,created:bool}
     */
    private function saveUnchecked(?GameServer $server, array $profileValues, string $connectionMode, ?array $connectionValues): array
    {
        if (! in_array($connectionMode, [self::CONNECTION_CONNECT, self::CONNECTION_DISCONNECT, self::CONNECTION_PRESERVE], true)) {
            throw new InvalidArgumentException('Unsupported GameServer connection update mode.');
        }

        $created = ! $server instanceof GameServer;
        $before = $server instanceof GameServer ? $this->auditValues->gameServer($server) : null;
        $beforeConnection = $server instanceof GameServer
            ? $this->auditValues->connectionFingerprints($server)
            : null;

        $server = DB::transaction(function () use ($server, $profileValues, $connectionMode, $connectionValues): GameServer {
            if ($server instanceof GameServer) {
                $server = GameServer::query()->lockForUpdate()->findOrFail($server->id);
                $this->settings->update($server, $profileValues);
                $server->refresh();
            } else {
                $server = $this->settings->create($profileValues);
            }

            if ($connectionMode === self::CONNECTION_CONNECT) {
                if (! is_array($connectionValues)) {
                    throw new InvalidArgumentException('GameServer connection values are required.');
                }

                $this->applyConnection($server, $connectionValues);
            } elseif ($connectionMode === self::CONNECTION_DISCONNECT) {
                $this->disconnect($server);
            }

            return $server->fresh(['translations', 'loginServer']) ?? $server;
        });

        if ($connectionMode === self::CONNECTION_CONNECT) {
            $this->verifyStoredConnection($server);
            $server->refresh();
        } elseif ($connectionMode === self::CONNECTION_DISCONNECT) {
            $this->databaseState->markUnknown($server);
            $server->refresh();
        }

        if ($created) {
            $this->audit->success(
                category: 'admin',
                action: 'game_server.created',
                target: $server,
                details: ['values' => $this->auditValues->gameServer($server)],
            );
        } else {
            $afterConnection = $this->auditValues->connectionFingerprints($server);
            $this->audit->success(
                category: 'admin',
                action: 'game_server.updated',
                target: $server,
                details: [
                    'before' => $before,
                    'after' => $this->auditValues->gameServer($server),
                    'connection_changes' => is_array($beforeConnection)
                        ? $this->auditValues->connectionChanges($beforeConnection, $afterConnection)
                        : [],
                ],
            );
        }

        return ['server' => $server, 'created' => $created];
    }

    /** @param array<string, mixed> $connectionValues */
    public function updateConnection(GameServer $server, array $connectionValues): GameServer
    {
        $connectionValues += ['database_tls_ca' => $server->database_tls_ca];
        $custom = ! isset((new BundledProfileCatalog)->all()['game:'.(string) ($connectionValues['driver'] ?? '')]);
        if ($custom) {
            $login = LoginServer::query()->findOrFail((int) ($connectionValues['login_server_id'] ?? 0));
            $candidate = $connectionValues;
            if (! (bool) ($candidate['use_login_server_connection'] ?? true) && trim((string) ($candidate['database_password'] ?? '')) === '') {
                $candidate['database_password'] = $server->databasePassword() ?? '';
            }
            $report = $this->tester->testGameValues($candidate, $login);
            if (! $this->databaseState->isConfigured($report)) {
                throw ValidationException::withMessages(['driver' => __('The driver must pass a real database compatibility check before it can be applied.')]);
            }

            return DB::transaction(function () use ($server, $connectionValues): GameServer {
                $updated = $this->updateConnectionUnchecked($server, $connectionValues);
                app(UniversalDriverActivation::class)->apply($updated);

                return $updated;
            });
        }

        return $this->updateConnectionUnchecked($server, $connectionValues);
    }

    /** @param array<string,mixed> $connectionValues */
    private function updateConnectionUnchecked(GameServer $server, array $connectionValues): GameServer
    {
        $before = $this->auditValues->gameServer($server);
        $beforeConnection = $this->auditValues->connectionFingerprints($server);

        DB::transaction(function () use ($server, $connectionValues): void {
            $lockedServer = GameServer::query()
                ->lockForUpdate()
                ->findOrFail($server->id);
            $this->applyConnection($lockedServer, $connectionValues);
        });

        $server->refresh();
        $this->verifyStoredConnection($server);
        $server->refresh();
        $this->audit->success(
            category: 'admin',
            action: 'game_server.connection_updated',
            target: $server,
            details: [
                'before' => $before,
                'after' => $this->auditValues->gameServer($server),
                'connection_changes' => $this->auditValues->connectionChanges(
                    $beforeConnection,
                    $this->auditValues->connectionFingerprints($server),
                ),
            ],
        );

        return $server;
    }

    /**
     * @return array{
     *     game_server_id: int,
     *     login_server_id: int|null,
     *     login_server_name: string|null,
     *     replacement_game_server_id: int|null,
     *     login_server_account_count: int,
     *     accounts_becoming_unavailable: int,
     *     unavailable_after_deletion: int,
     *     requires_confirmation: bool,
     *     fingerprint: string
     * }
     */
    public function analyzeDeletion(GameServer $server): array
    {
        return $this->deletionImpact->analyze($server);
    }

    /**
     * @return array{
     *     game_server_id: int,
     *     login_server_id: int|null,
     *     login_server_name: string|null,
     *     replacement_game_server_id: int|null,
     *     login_server_account_count: int,
     *     accounts_becoming_unavailable: int,
     *     unavailable_after_deletion: int,
     *     requires_confirmation: bool,
     *     fingerprint: string
     * }
     */
    public function delete(GameServer $server, ?string $confirmedImpactFingerprint = null): array
    {
        $server->loadMissing(['translations', 'loginServer']);
        $name = $server->name;
        $serverId = $server->id;
        $values = $this->auditValues->gameServer($server);
        $impact = $this->settings->delete($server, $confirmedImpactFingerprint);

        $this->audit->success(
            category: 'admin',
            action: 'game_server.deleted',
            target: $name,
            details: [
                'game_server_id' => $serverId,
                'values' => $values,
                'deletion_impact' => [
                    'login_server_id' => $impact['login_server_id'],
                    'replacement_game_server_id' => $impact['replacement_game_server_id'],
                    'accounts_becoming_unavailable' => $impact['accounts_becoming_unavailable'],
                    'unavailable_after_deletion' => $impact['unavailable_after_deletion'],
                ],
            ],
        );

        return $impact;
    }

    /** @param  array<string, mixed>  $values */
    private function applyConnection(GameServer $server, array $values): void
    {
        $loginId = (int) ($values['login_server_id'] ?? 0);
        $loginIds = array_values(array_unique(array_filter([$server->login_server_id, $loginId])));
        $logins = LoginServer::query()->whereIn('id', $loginIds)->orderBy('id')->lockForUpdate()->get();
        $loginServer = $logins->find($loginId) ?? throw (new ModelNotFoundException)->setModel(LoginServer::class, [$loginId]);
        $useLoginConnection = (bool) ($values['use_login_server_connection'] ?? true);
        $password = (string) ($values['database_password'] ?? '');
        $payload = [
            'login_server_id' => $loginServer->id,
            'driver' => trim((string) ($values['driver'] ?? '')),
            'use_login_server_connection' => $useLoginConnection,
            'database_host' => $useLoginConnection ? null : trim((string) ($values['database_host'] ?? '')),
            'database_port' => $useLoginConnection ? null : (int) ($values['database_port'] ?? 3306),
            'database_name' => $useLoginConnection ? null : trim((string) ($values['database_name'] ?? '')),
            'database_username' => $useLoginConnection ? null : trim((string) ($values['database_username'] ?? '')),
            'database_charset' => $useLoginConnection ? null : trim((string) ($values['database_charset'] ?? 'utf8mb4')),
            'database_tls_ca' => $useLoginConnection ? null : $this->nullableString($values['database_tls_ca'] ?? null),
            'database_status' => 'unknown',
            'database_error' => null,
            'database_checked_at' => null,
            'monitor_status' => 'unknown',
            'monitor_failures' => 0,
            'monitor_checked_at' => null,
            'monitor_last_online_at' => null,
            'online_players' => null,
            'online_checked_at' => null,
            'database_last_success_at' => null,
            'database_last_error_class' => null,
            'database_last_error_at' => null,
            'database_latency_ms' => null,
            'database_schema_profile' => null,
            'database_capabilities' => null,
            'database_table_checks' => null,
        ];

        if (array_key_exists('service_host', $values)) {
            $payload['service_host'] = $this->nullableString($values['service_host']);
        }

        if (array_key_exists('service_port', $values)) {
            $payload['service_port'] = (int) $values['service_port'];
        }

        if ($useLoginConnection) {
            $payload['database_password'] = null;
        } elseif ($password !== '') {
            $payload['database_password'] = $password;
        }

        if ($server->login_server_id !== null && UserGameAccount::query()
            ->where('login_server_id', $server->login_server_id)->where('ownership_revision', '>', 0)->lockForUpdate()->first(['id']) !== null) {
            foreach (['login_server_id', 'driver', 'use_login_server_connection', 'database_host', 'database_port', 'database_name', 'database_charset'] as $field) {
                if ((string) $server->getAttribute($field) !== (string) $payload[$field]) {
                    throw ValidationException::withMessages([$field => __('Create a separate GameServer connection instead of changing the database identity of manually managed game accounts.')]);
                }
            }
        }
        $this->settings->reassignLinkedAccountsBeforeDisconnect($server, $loginServer->id);
        $driverChanged = $server->driver !== $payload['driver'];
        $server->update($payload);
        if ($driverChanged) {
            app(UniversalDriverActivation::class)->invalidate($server);
        }
        // Retain an applied snapshot for the same driver. A changed DB target
        // fails its fingerprint check until the administrator verifies it again.
        $this->settings->restoreOrphanedAccountLinks($server);
    }

    private function disconnect(GameServer $server): void
    {
        if ($server->login_server_id !== null) {
            LoginServer::query()->whereKey($server->login_server_id)->lockForUpdate()->first();
            if (UserGameAccount::query()->where('login_server_id', $server->login_server_id)->where('ownership_revision', '>', 0)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['driver' => __('Create a separate GameServer connection instead of changing the database identity of manually managed game accounts.')]);
            }
        }
        app(UniversalDriverActivation::class)->invalidate($server);
        $this->settings->reassignLinkedAccountsBeforeDisconnect($server);
        $server->update([
            'login_server_id' => null,
            'driver' => null,
            'use_login_server_connection' => true,
            'database_host' => null,
            'database_port' => null,
            'database_name' => null,
            'database_username' => null,
            'database_password' => null,
            'database_charset' => null,
            'database_tls_ca' => null,
            'service_host' => null,
            'service_port' => null,
            'database_status' => 'unknown',
            'database_error' => null,
            'database_checked_at' => null,
            'monitor_status' => 'unknown',
            'monitor_failures' => 0,
            'monitor_checked_at' => null,
            'monitor_last_online_at' => null,
            'online_players' => null,
            'online_checked_at' => null,
            'database_last_success_at' => null,
            'database_last_error_class' => null,
            'database_last_error_at' => null,
            'database_latency_ms' => null,
            'database_schema_profile' => null,
            'database_capabilities' => null,
            'database_table_checks' => null,
        ]);
    }

    private function verifyStoredConnection(GameServer $server): void
    {
        try {
            $server->loadMissing('loginServer');
            $this->databaseState->apply($server, $this->tester->testGameServer($server));
        } catch (Throwable $exception) {
            $this->databaseState->markUnknown($server, 'check_failed', $exception::class);
        }
    }

    /** @param array<string, mixed> $report */
    private function auditConnectionTest(
        array $report,
        GameServer|string $target,
        LoginServer $loginServer,
    ): void {
        $details = [
            'login_server_id' => $loginServer->id,
            'driver' => $report['driver'] ?? null,
            'connected' => $report['connected'] ?? false,
            'compatible' => $report['compatible'] ?? null,
        ];

        if ($this->databaseState->isConfigured($report)) {
            $this->audit->success(
                category: 'admin',
                action: 'game_server.connection_tested',
                target: $target,
                details: $details,
            );
        } else {
            $this->audit->failed(
                category: 'admin',
                action: 'game_server.connection_tested',
                target: $target,
                details: $details,
            );
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
