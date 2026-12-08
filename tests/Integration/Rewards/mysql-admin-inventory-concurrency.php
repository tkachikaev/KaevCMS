<?php

/**
 * Optional real MySQL/MariaDB concurrency gate for administrative web inventory.
 * Use a disposable, already migrated web_inventory_test database only.
 * APP_ENV=testing DB_CONNECTION=mysql DB_DATABASE=web_inventory_test \
 * INVENTORY_TEST_ALLOW_CONCURRENCY=1 php tests/Integration/Rewards/mysql-admin-inventory-concurrency.php
 * Creates isolated test users and rewards. Game-account and queue gateways are fake.
 */

use App\Auth\AdminRole;
use App\Contracts\GameAccountGateway;
use App\Contracts\GameRewardQueueGateway;
use App\Exceptions\RewardTransferException;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\GameServer;
use App\Models\RewardDelivery;
use App\Models\RewardInventoryItem;
use App\Models\User;
use App\Models\UserGameAccount;
use App\Services\Rewards\AdminRewardInventoryService;
use App\Services\Rewards\RewardInventoryService;
use App\Services\Rewards\RewardTransferService;
use App\Support\Rewards\RewardGrantItem;
use App\Support\Rewards\RewardTransferFailure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fakes\FakeGameAccountGateway;
use Tests\Fakes\FakeGameRewardQueueGateway;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
});

$database = (string) DB::connection()->getDatabaseName();
if (config('app.env') !== 'testing' || DB::connection()->getDriverName() !== 'mysql'
    || preg_match('/\Aweb_inventory_test(?:_[a-z0-9_]+)?\z/D', $database) !== 1
    || getenv('INVENTORY_TEST_ALLOW_CONCURRENCY') !== '1') {
    throw new RuntimeException('Requires APP_ENV=testing, disposable web_inventory_test MySQL database and explicit opt-in.');
}

config(['cache.default' => 'array']);

if (($argv[1] ?? '') === '--worker') {
    $mode = (string) ($argv[2] ?? '');
    $user = User::query()->findOrFail((int) ($argv[3] ?? 0));
    $server = GameServer::query()->findOrFail((int) ($argv[4] ?? 0));
    $admin = Admin::query()->findOrFail((int) ($argv[5] ?? 0));
    auth('admin')->setUser($admin);
    $itemId = (int) ($argv[6] ?? 0);
    $key = (string) ($argv[7] ?? '');

    // Never connect to a real LoginServer or GameServer.
    $accounts = new FakeGameAccountGateway;
    $accounts->charactersByServer[$server->id] = [[
        'id' => 9001, 'name' => 'InventoryTester', 'level' => 76,
        'class_id' => 25, 'race' => 1, 'gender' => 1, 'online' => false,
    ]];
    $queue = new FakeGameRewardQueueGateway;
    $app->instance(GameAccountGateway::class, $accounts);
    $app->instance(GameRewardQueueGateway::class, $queue);

    $start = (float) ($argv[8] ?? 0);
    while (microtime(true) < $start) {
        usleep(2000);
    }

    try {
        $inventory = app(AdminRewardInventoryService::class);
        if ($mode === 'grant') {
            $inventory->grant($admin, $user, $server, 57, 100, $key, 'Concurrency grant');
        } elseif ($mode === 'revoke') {
            $inventory->revoke($admin, $user, $itemId, 30, 100, 'Concurrency withdrawal');
        } elseif ($mode === 'transfer') {
            $delivery = app(RewardTransferService::class)->queue($user, $server, [$itemId], 9001, $key);
            if ($delivery->status !== RewardDelivery::STATUS_QUEUED || count($queue->payloads) !== 1) {
                throw new RuntimeException('Transfer did not enqueue exactly once.');
            }
        } else {
            throw new RuntimeException('Unknown worker mode.');
        }
        echo "accepted\n";
        exit(0);
    } catch (InvalidArgumentException $exception) {
        if ($mode !== 'revoke' || $exception->getMessage() !== 'Inventory item is no longer available.') {
            throw $exception;
        }
    } catch (RewardTransferException $exception) {
        if ($mode !== 'transfer' || $exception->failure !== RewardTransferFailure::ItemsUnavailable || $queue->payloads !== []) {
            throw $exception;
        }
    }
    echo "rejected\n";
    exit(0);
}

function assertInventoryRace(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/**
 * @param  list<string>  $modes
 * @return list<string>
 */
function raceInventory(array $modes, User $user, GameServer $server, Admin $admin, int $itemId, string $key): array
{
    assertInventoryRace(function_exists('proc_open'), 'proc_open is unavailable.');
    $workers = [];
    $start = microtime(true) + 2.5;
    foreach ($modes as $mode) {
        $command = [PHP_BINARY, __FILE__, '--worker', $mode, (string) $user->id, (string) $server->id, (string) $admin->id, (string) $itemId, $key, (string) $start];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        assertInventoryRace(is_resource($process), 'Unable to start worker.');
        fclose($pipes[0]);
        $workers[] = [$process, $pipes];
    }
    $outcomes = [];
    foreach ($workers as [$process, $pipes]) {
        $stdout = trim((string) stream_get_contents($pipes[1]));
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        assertInventoryRace(proc_close($process) === 0, 'Worker failed: '.$stderr);
        assertInventoryRace(in_array($stdout, ['accepted', 'rejected'], true), 'Unexpected worker result: '.$stdout);
        $outcomes[] = $stdout;
    }

    return $outcomes;
}

$admin = Admin::factory()->create(['role' => AdminRole::Owner]);
$user = User::factory()->create();
$server = GameServer::factory()->create();
UserGameAccount::factory()->for($user)->registeredOn($server)->create();
$key = (string) Str::uuid();

$outcomes = raceInventory(array_fill(0, 6, 'grant'), $user, $server, $admin, 0, $key);
assertInventoryRace($outcomes === array_fill(0, 6, 'accepted'), 'Repeated grant must be idempotent.');
$items = RewardInventoryItem::query()->where('user_id', $user->id);
$item = (clone $items)->sole();
assertInventoryRace($item->amount === 100, 'Repeated grant changed the amount.');
$audit = AuditLog::query()->where('target_type', 'user')->where('target_id', (string) $user->id);
assertInventoryRace((clone $audit)->where('action', 'reward.inventory_admin_granted')->count() === 1, 'Duplicate grant audit.');
echo "PASS: six simultaneous identical grants, one reward and audit record.\n";

$outcomes = raceInventory(['revoke', 'revoke'], $user, $server, $admin, $item->id, (string) Str::uuid());
sort($outcomes);
assertInventoryRace($outcomes === ['accepted', 'rejected'], 'Two withdrawals were not mutually exclusive.');
assertInventoryRace($item->fresh()->status === RewardInventoryItem::STATUS_REVOKED, 'Original grant was not closed.');
$remaining = (clone $items)->where('status', RewardInventoryItem::STATUS_AVAILABLE)->sole();
assertInventoryRace($remaining->amount === 70, 'Partial withdrawal remainder is incorrect.');
assertInventoryRace((clone $audit)->where('action', 'reward.inventory_admin_revoked')->count() === 1, 'Duplicate withdrawal audit.');
echo "PASS: simultaneous withdrawals leave exactly one remainder.\n";

for ($attempt = 0; $attempt < 4; $attempt++) {
    $grant = app(RewardInventoryService::class)->grant($user, $server, 'inventory-race:'.Str::uuid(), 'test', [new RewardGrantItem(57, 100)]);
    $original = $grant->items->firstOrFail();
    $key = (string) Str::uuid();
    [$withdrawal, $transfer] = raceInventory(['revoke', 'transfer'], $user, $server, $admin, $original->id, $key);
    $delivery = RewardDelivery::query()->where('request_token', $key)->with('items')->first();
    $original->refresh();
    if ($withdrawal === 'accepted') {
        assertInventoryRace($transfer === 'rejected' && $delivery === null && $original->status === RewardInventoryItem::STATUS_REVOKED, 'Withdrawn item was transferred.');
        $remainder = RewardInventoryItem::query()->whereHas('grant', fn ($query) => $query->where('grant_key', 'admin-inventory-remainder:'.$original->id))->sole();
        assertInventoryRace($remainder->amount === 70 && $remainder->status === RewardInventoryItem::STATUS_AVAILABLE, 'Race lost the remainder.');
    } else {
        assertInventoryRace($transfer === 'accepted' && $delivery !== null && $original->status === RewardInventoryItem::STATUS_TRANSFERRED, 'Transfer and withdrawal race did not resolve safely.');
        assertInventoryRace($delivery->items->sole()->amount === 100, 'Transfer amount was changed by withdrawal.');
        assertInventoryRace(! RewardInventoryItem::query()->whereHas('grant', fn ($query) => $query->where('grant_key', 'admin-inventory-remainder:'.$original->id))->exists(), 'Transferred item created a duplicate remainder.');
    }
}
echo "PASS: concurrent withdrawals and real transfer reservations are mutually exclusive (fake game queue).\n";
