<?php

namespace App\Services\Servers;

use App\Models\GameServer;
use App\Models\LoginServer;
use App\Services\AuditLogger;
use App\Support\UniversalDrivers\BundledProfileCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class LoginServerAdministration
{
    public function __construct(
        private readonly ServerConnectionTester $tester,
        private readonly ServerDatabaseState $databaseState,
        private readonly AuditLogger $audit,
        private readonly ServerAuditValues $auditValues,
    ) {}

    /** @return array<string, mixed> */
    public function testStored(LoginServer $server): array
    {
        $report = $this->tester->testLoginServer($server);
        $this->databaseState->apply($server, $report);
        $this->auditConnectionTest($report, $server->name, $server);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function test(array $values, string $name, ?LoginServer $server = null): array
    {
        $values += ['database_tls_ca' => $server?->database_tls_ca];
        if ($server instanceof LoginServer && trim((string) ($values['database_password'] ?? '')) === '') {
            $values['database_password'] = $server->databasePassword() ?? '';
        }

        $report = $this->tester->testLoginValues($values);
        $this->auditConnectionTest($report, $name, $server);

        return $report;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{server: LoginServer, created: bool}
     */
    public function save(?LoginServer $server, array $values): array
    {
        $values += ['database_tls_ca' => $server?->database_tls_ca];
        $key = (string) ($values['driver'] ?? '');
        $custom = ! isset((new BundledProfileCatalog)->all()['login:'.$key]);
        if (! $custom) {
            return $this->saveUnchecked($server, $values);
        }
        // Refuse to switch a working connection to an unverified custom profile.
        $candidate = $values;
        if ($server !== null && trim((string) ($candidate['database_password'] ?? '')) === '') {
            $candidate['database_password'] = $server->databasePassword() ?? '';
        }
        $report = $this->tester->testLoginValues($candidate);
        if (! $this->databaseState->isConfigured($report)) {
            throw ValidationException::withMessages(['driver' => __('The driver must pass a real database compatibility check before it can be applied.')]);
        }

        return DB::transaction(function () use ($server, $values): array {
            $saved = $this->saveUnchecked($server, $values);
            app(UniversalDriverActivation::class)->apply($saved['server']);

            return $saved;
        });
    }

    /** @param array<string,mixed> $values
     * @return array{server:LoginServer,created:bool}
     */
    private function saveUnchecked(?LoginServer $server, array $values): array
    {
        $payload = $this->persistenceValues($values);

        if (! $server instanceof LoginServer) {
            $payload['database_password'] = trim((string) ($payload['database_password'] ?? '')) !== ''
                ? (string) $payload['database_password']
                : null;
            $server = LoginServer::query()->create($payload);
            $this->verifyStoredConnection($server);
            $server->refresh();

            $this->audit->success(
                category: 'admin',
                action: 'login_server.created',
                target: $server,
                details: ['values' => $this->auditValues->loginServer($server)],
            );

            return ['server' => $server, 'created' => true];
        }

        $before = $this->auditValues->loginServer($server);
        $beforeConnection = $this->auditValues->connectionFingerprints($server);
        if (trim((string) ($payload['database_password'] ?? '')) === '') {
            unset($payload['database_password']);
        }

        $server = DB::transaction(function () use ($server, $payload): LoginServer {
            // Inherited connection invalidation touches worlds. Lock them first,
            // in the same order as account ownership and GameServer updates.
            GameServer::query()->where('login_server_id', $server->id)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = LoginServer::query()->lockForUpdate()->findOrFail($server->id);
            if ($locked->driver !== $payload['driver'] && $locked->userGameAccounts()->exists()) {
                throw ValidationException::withMessages([
                    'driver' => __('Create a separate LoginServer connection to change the driver while game accounts are linked.'),
                ]);
            }
            // A manually managed identity is bound to this database, not just
            // to a CMS connection ID. Credential rotation remains supported.
            if ($locked->userGameAccounts()->where('ownership_revision', '>', 0)->lockForUpdate()->first(['id']) !== null) {
                foreach (['database_host', 'database_port', 'database_name', 'database_charset'] as $field) {
                    if ((string) $locked->getAttribute($field) !== (string) $payload[$field]) {
                        throw ValidationException::withMessages([
                            $field => __('Create a separate LoginServer connection instead of changing the database identity of manually managed game accounts.'),
                        ]);
                    }
                }
            }
            $driverChanged = $locked->driver !== $payload['driver'];
            $beforeTarget = [
                $locked->database_host, $locked->database_port, $locked->database_name,
                $locked->database_username, $locked->databasePassword(), $locked->database_charset, $locked->database_tls_ca,
            ];
            $locked->update($payload);
            $afterTarget = [
                $locked->database_host, $locked->database_port, $locked->database_name,
                $locked->database_username, $locked->databasePassword(), $locked->database_charset, $locked->database_tls_ca,
            ];
            if ($driverChanged) {
                app(UniversalDriverActivation::class)->invalidate($locked);
            }
            if ($beforeTarget !== $afterTarget) {
                // Inherited profiles remain recorded but their verification
                // no longer matches the database. Never switch them to PHP.
                GameServer::query()->where('login_server_id', $locked->id)
                    ->where('use_login_server_connection', true)->update([
                        'database_status' => 'unknown',
                        'database_error' => null,
                        'database_checked_at' => null,
                        'database_schema_profile' => null,
                        'database_capabilities' => null,
                        'database_table_checks' => null,
                        'database_latency_ms' => null,
                        'online_players' => null,
                        'online_checked_at' => null,
                    ]);
            }

            return $locked;
        });
        $this->verifyStoredConnection($server);
        $server->refresh();

        $this->audit->success(
            category: 'admin',
            action: 'login_server.updated',
            target: $server,
            details: [
                'before' => $before,
                'after' => $this->auditValues->loginServer($server),
                'connection_changes' => $this->auditValues->connectionChanges(
                    $beforeConnection,
                    $this->auditValues->connectionFingerprints($server),
                ),
            ],
        );

        return ['server' => $server, 'created' => false];
    }

    /** @return array{name: string, values: array<string, mixed>}|null */
    public function delete(LoginServer $server): ?array
    {
        try {
            /** @var array{name: string, values: array<string, mixed>}|null $deleted */
            $deleted = DB::transaction(function () use ($server): ?array {
                $lockedServer = LoginServer::query()
                    ->lockForUpdate()
                    ->findOrFail($server->id);

                if ($lockedServer->gameServers()->exists() || $lockedServer->userGameAccounts()->exists()) {
                    return null;
                }

                $result = [
                    'name' => $lockedServer->name,
                    'values' => $this->auditValues->loginServer($lockedServer),
                ];
                app(UniversalDriverActivation::class)->invalidate($lockedServer);
                $lockedServer->delete();

                return $result;
            });
        } catch (QueryException $exception) {
            if (! $this->isIntegrityConstraintViolation($exception)) {
                throw $exception;
            }

            $deleted = null;
        }

        if ($deleted !== null) {
            $this->audit->success(
                category: 'admin',
                action: 'login_server.deleted',
                target: $deleted['name'],
                details: ['values' => $deleted['values']],
            );
        }

        return $deleted;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function persistenceValues(array $values): array
    {
        $payload = [
            'name' => trim((string) ($values['name'] ?? '')),
            'driver' => trim((string) ($values['driver'] ?? '')),
            'database_host' => trim((string) ($values['database_host'] ?? '')),
            'database_port' => (int) ($values['database_port'] ?? 3306),
            'database_name' => trim((string) ($values['database_name'] ?? '')),
            'database_username' => trim((string) ($values['database_username'] ?? '')),
            'database_password' => (string) ($values['database_password'] ?? ''),
            'database_charset' => trim((string) ($values['database_charset'] ?? 'utf8mb4')),
            'database_tls_ca' => $this->nullableString($values['database_tls_ca'] ?? null),
            'monitor_status' => 'unknown',
            'monitor_failures' => 0,
            'monitor_checked_at' => null,
            'monitor_last_online_at' => null,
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

        return $payload;
    }

    private function verifyStoredConnection(LoginServer $server): void
    {
        try {
            $this->databaseState->apply($server, $this->tester->testLoginServer($server));
        } catch (Throwable $exception) {
            $this->databaseState->markUnknown($server, 'check_failed', $exception::class);
        }
    }

    /** @param array<string, mixed> $report */
    private function auditConnectionTest(array $report, string $name, ?LoginServer $server): void
    {
        $details = [
            'driver' => $report['driver'] ?? null,
            'connected' => $report['connected'] ?? false,
            'compatible' => $report['compatible'] ?? null,
        ];

        if ($this->databaseState->isConfigured($report)) {
            $this->audit->success(
                category: 'admin',
                action: 'login_server.connection_tested',
                target: $server ?? $name,
                details: $details,
            );

            return;
        }

        $this->audit->failed(
            category: 'admin',
            action: 'login_server.connection_tested',
            target: $server ?? $name,
            details: $details,
        );
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function isIntegrityConstraintViolation(QueryException $exception): bool
    {
        $code = (string) $exception->getCode();

        return str_starts_with($code, '23') || in_array($code, ['19', '1451'], true);
    }
}
