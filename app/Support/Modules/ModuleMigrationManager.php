<?php

namespace App\Support\Modules;

use App\Models\ModuleMigration;
use App\Models\ModuleState;
use App\Support\Database\TableExistence;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class ModuleMigrationManager
{
    /** @var array<string, Collection<string, ModuleMigration>>|null */
    private ?array $appliedByModule = null;

    public function __construct(
        private readonly int $lockSeconds,
        private readonly Filesystem $files,
        private readonly ModuleAutoloader $autoloader,
    ) {}

    /**
     * @param  array<string, mixed>  $module
     * @return array<string, mixed>
     */
    public function inspect(array $module): array
    {
        $files = $this->migrationFiles($module);
        $declared = is_string($module['migrations_path'] ?? null);
        $result = [
            'has_migrations' => $declared,
            'tracking_available' => true,
            'available_migrations' => array_keys($files),
            'applied_migrations' => [],
            'pending_migrations' => [],
            'modified_migrations' => [],
            'missing_migrations' => [],
            'available_count' => count($files),
            'applied_count' => 0,
            'pending_count' => 0,
        ];

        if ($this->trackingTableExists() === false) {
            if ($declared) {
                $result['tracking_available'] = false;
                $result['pending_migrations'] = array_keys($files);
                $result['pending_count'] = count($files);
            }

            return $result;
        }

        try {
            $applied = $this->appliedFor((string) $module['id']);
        } catch (Throwable) {
            if ($declared) {
                $result['tracking_available'] = false;
                $result['pending_migrations'] = array_keys($files);
                $result['pending_count'] = count($files);
            }

            return $result;
        }

        if ($declared === false && $applied->isEmpty()) {
            return $result;
        }

        $result['has_migrations'] = true;

        foreach ($files as $name => $path) {
            $record = $applied->get($name);
            if ($record instanceof ModuleMigration) {
                $result['applied_migrations'][] = $name;

                if (! $this->matchesAppliedChecksum($record, $this->checksum($path))) {
                    $result['modified_migrations'][] = $name;
                }

                continue;
            }

            $result['pending_migrations'][] = $name;
        }

        foreach ($applied as $name => $record) {
            if (array_key_exists((string) $name, $files) === false) {
                $result['missing_migrations'][] = (string) $name;
            }
        }

        $result['applied_count'] = count($result['applied_migrations']);
        $result['pending_count'] = count($result['pending_migrations']);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $module
     * @return array<string, mixed>
     */
    public function migrate(array $module): array
    {
        $inspection = $this->inspect($module);
        if ($inspection['has_migrations'] === false) {
            return $this->emptyResult();
        }

        if ($inspection['tracking_available'] === false) {
            throw new RuntimeException(__('Module migration tracking is unavailable. Run the KaevCMS database migrations first.'));
        }

        if ($inspection['modified_migrations'] !== [] || $inspection['missing_migrations'] !== []) {
            throw new RuntimeException(__('An already applied module migration was modified or removed. Restore the original file or add a newer migration.'));
        }

        $moduleId = (string) $module['id'];
        $lock = Cache::lock($this->lockName($moduleId), $this->lockSeconds);
        if ($lock->get() === false) {
            throw new RuntimeException(__('Another database operation is already running for this module. Try again shortly.'));
        }

        try {
            return $this->runPending($module);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $module
     * @return array<string, mixed>
     */
    private function runPending(array $module): array
    {
        $inspection = $this->inspect($module);
        if ($inspection['modified_migrations'] !== [] || $inspection['missing_migrations'] !== []) {
            throw new RuntimeException(__('An already applied module migration was modified or removed. Restore the original file or add a newer migration.'));
        }

        if ($inspection['pending_migrations'] === []) {
            $this->clearFailure((string) $module['id']);

            return $this->emptyResult();
        }

        $moduleId = (string) $module['id'];
        $files = $this->migrationFiles($module);
        $batch = ((int) ModuleMigration::query()->where('module_id', $moduleId)->max('batch')) + 1;
        $completed = [];
        $current = null;
        $currentName = null;

        try {
            foreach ((array) $inspection['pending_migrations'] as $migrationName) {
                if (is_string($migrationName) === false) {
                    throw new RuntimeException('A pending module migration name is invalid.');
                }

                $migrationPath = $files[$migrationName] ?? null;
                if (is_string($migrationPath) === false) {
                    throw new RuntimeException('A pending module migration file is unavailable.');
                }

                $currentName = $migrationName;
                $migrationChecksum = $this->checksum($migrationPath);
                $this->autoloader->register($module);
                $current = $this->loadMigration($migrationPath);
                $this->invokeMigration($current, 'up');

                ModuleMigration::query()->create([
                    'module_id' => $moduleId,
                    'migration' => $migrationName,
                    'checksum' => $migrationChecksum,
                    'batch' => $batch,
                    'ran_at' => now(),
                ]);

                $completed[] = [
                    'name' => $migrationName,
                    'migration' => $current,
                ];
                $current = null;
                $currentName = null;
            }
        } catch (Throwable $exception) {
            $rollbackSucceeded = $this->rollbackCurrentRun($moduleId, $currentName, $current, $completed);
            $this->recordFailure($module, $exception, $rollbackSucceeded);

            Log::error('KaevCMS module database migration failed.', [
                'module_id' => $moduleId,
                'module_version' => (string) $module['version'],
                'migration' => $currentName,
                'exception_class' => $exception::class,
                'rollback_succeeded' => $rollbackSucceeded,
            ]);

            $message = $rollbackSucceeded
                ? __('Module database migration failed. Applied changes were rolled back and module code remains inactive.')
                : __('Module database migration failed and automatic rollback was incomplete. Review the module database before retrying.');

            throw new RuntimeException($message, previous: $exception);
        }

        $this->clearFailure($moduleId);

        return [
            'applied' => array_column($completed, 'name'),
            'applied_count' => count($completed),
            'rolled_back' => false,
        ];
    }

    /**
     * @param  list<array{name: string, migration: Migration}>  $completed
     */
    private function rollbackCurrentRun(
        string $moduleId,
        ?string $currentName,
        ?Migration $current,
        array $completed,
    ): bool {
        $succeeded = true;

        if ($current instanceof Migration) {
            try {
                $this->invokeMigration($current, 'down');
            } catch (Throwable $exception) {
                $succeeded = false;
                $this->logRollbackFailure($moduleId, $currentName, $exception);
            }
        }

        foreach (array_reverse($completed) as $entry) {
            try {
                $this->invokeMigration($entry['migration'], 'down');
                ModuleMigration::query()
                    ->where('module_id', $moduleId)
                    ->where('migration', $entry['name'])
                    ->delete();
            } catch (Throwable $exception) {
                $succeeded = false;
                $this->logRollbackFailure($moduleId, $entry['name'], $exception);
            }
        }

        return $succeeded;
    }

    private function logRollbackFailure(string $moduleId, ?string $migration, Throwable $exception): void
    {
        Log::error('KaevCMS module migration rollback failed.', [
            'module_id' => $moduleId,
            'migration' => $migration,
            'exception_class' => $exception::class,
        ]);
    }

    private function loadMigration(string $path): Migration
    {
        $migration = require $path;
        if (($migration instanceof Migration) === false) {
            throw new RuntimeException('Module migration files must return an Illuminate database migration instance.');
        }

        if (is_callable([$migration, 'up']) === false || is_callable([$migration, 'down']) === false) {
            throw new RuntimeException('Module migrations must provide public up and down methods.');
        }

        return $migration;
    }

    private function invokeMigration(Migration $migration, string $method): void
    {
        (new ReflectionMethod($migration, $method))->invoke($migration);
    }

    /** @param array<string, mixed> $module */
    private function recordFailure(array $module, Throwable $exception, bool $rollbackSucceeded): void
    {
        $error = ($rollbackSucceeded ? 'migration: ' : 'migration-recovery: ').$exception::class;
        $state = ModuleState::query()->find((string) $module['id']);

        if ($state instanceof ModuleState) {
            $state->forceFill([
                'migration_error' => mb_substr($error, 0, 190),
                'migration_error_at' => now(),
            ])->save();

            return;
        }

        ModuleState::query()->create([
            'id' => (string) $module['id'],
            'version' => (string) $module['version'],
            'enabled' => false,
            'migration_error' => mb_substr($error, 0, 190),
            'migration_error_at' => now(),
        ]);
    }

    private function clearFailure(string $moduleId): void
    {
        ModuleState::query()
            ->whereKey($moduleId)
            ->whereNotNull('migration_error')
            ->update([
                'migration_error' => null,
                'migration_error_at' => null,
            ]);
    }

    /**
     * @param  array<string, mixed>  $module
     * @return array<string, string>
     */
    private function migrationFiles(array $module): array
    {
        $result = [];

        foreach ((array) ($module['migration_files'] ?? []) as $name => $path) {
            if (is_string($name) && is_string($path) && $this->files->isFile($path)) {
                $result[$name] = $path;
            }
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    private function matchesAppliedChecksum(ModuleMigration $record, string $checksum): bool
    {
        if ($checksum === $record->checksum) {
            return true;
        }

        // Accept only the reviewed replacement of the unpublished QA trigger migration.
        // The following migration removes the old trigger if it was installed.
        if ($record->module_id === 'donations'
            && $record->migration === '2026_12_08_170000_guard_donation_bonus_settlement.php') {
            return in_array($record->checksum, [
                '09ac8f12a0132145a8c156a1663c186d993382ea0185dd5aaca357e288722623',
                '175bd4988a3b9fc10eead8cdc6806511c62305b687044b35c30a3e4a841807f0',
            ], true)
                && in_array($checksum, [
                    '1923b9e12a88b84cfa237316bd3fe2e5d6be94b7ec8646a269d38a4c67a4ab09',
                    'cd7e097c2b1cf81c85b93c7f34d3c7fd23b2327f9e034d804f902945cd869708',
                ], true);
        }

        // The original PrimePayments migration used a 66-character index name.
        // Accept only this reviewed change of the index name, retaining uniqueness.
        if ($record->module_id === 'donations'
            && $record->migration === '2026_12_09_140000_create_primepayments_admin_tests.php') {
            return in_array($record->checksum, [
                'c645d64b6ef081f609d7d626c9e1ed3bc7123f74c9995d8c46030f415eb510f3',
                '4ace522269d353ec786414a271e136e898267015e93a0f5585109cc2d384e794',
            ], true)
                && in_array($checksum, [
                    '900e25f16f013ae77f30a32f771a4b89780638092694b98369313e7a5e89d32b',
                    '55d79060798a5d62abc697dc69ed00d73f9b4ff72137aefdbb45667fe501a347',
                ], true);
        }

        // The pre-release Donations migration added identical columns using two DDL
        // statements. Accept only the reviewed atomic revision of that exact file.
        return $record->module_id === 'donations'
            && $record->migration === '2026_12_08_160000_add_donation_order_bonus_snapshot.php'
            && in_array($record->checksum, [
                '95bc26b31fd17326036f498b57d096233ffe872d053ee7e31a97b3816a21a054',
                '0edba4b65a4e09389b7b1e15ee35301e65dc661afed4a05350127090185a6332',
            ], true)
            && in_array($checksum, [
                '9adc7a18c2d2ebc60bbc013ba841f72a3e42081b708d94017cbf21f6c97c27ab',
                'a840aab250d74d23e89e2b11c33eefa03d4ef422e947466ece98a0586a5b5cd8',
            ], true);
    }

    private function checksum(string $path): string
    {
        $checksum = hash_file('sha256', $path);
        if (is_string($checksum) === false) {
            throw new RuntimeException('Unable to calculate the module migration checksum.');
        }

        return $checksum;
    }

    /**
     * Applied migrations of every module, read with one query per request: inspecting each
     * module at boot otherwise cost a query per module. ModuleMigration writes reset it.
     *
     * @return Collection<string, ModuleMigration>
     */
    private function appliedFor(string $moduleId): Collection
    {
        if ($this->appliedByModule === null) {
            $grouped = [];
            foreach (ModuleMigration::query()->orderBy('id')->get() as $migration) {
                $grouped[$migration->module_id][$migration->migration] = $migration;
            }
            $this->appliedByModule = array_map(static fn (array $rows): Collection => new Collection($rows), $grouped);
        }

        return $this->appliedByModule[$moduleId] ?? new Collection;
    }

    public function forgetApplied(): void
    {
        $this->appliedByModule = null;
    }

    private function trackingTableExists(): bool
    {
        try {
            return app(TableExistence::class)->has('cms_module_migrations');
        } catch (Throwable) {
            return false;
        }
    }

    private function lockName(string $moduleId): string
    {
        return 'kaevcms:module-migrations:'.$moduleId;
    }

    /** @return array{applied: list<string>, applied_count: int, rolled_back: bool} */
    private function emptyResult(): array
    {
        return [
            'applied' => [],
            'applied_count' => 0,
            'rolled_back' => false,
        ];
    }
}
