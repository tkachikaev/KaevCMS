<?php

/**
 * Included by mysql-fixtures.php inside disposable local MySQL databases.
 * Requires the exact Composer lock dependencies but no running CMS server.
 * Never passes real user credentials, database hosts or production data.
 */
if (getenv('KAEV_UNIVERSAL_MYSQL_TEST') !== '1' || ! isset($pdo, $databaseNames)) {
    throw new RuntimeException('Read-only parity requires the isolated MySQL fixture harness.');
}
$autoload = __DIR__.'/../../../vendor/autoload.php';
if (! is_file($autoload)) {
    throw new RuntimeException('Composer dependencies are required for live driver parity.');
}
require_once $autoload;

use App\Services\GameAccounts\UniversalLoginAccountReader;
use App\Support\GameAccounts\ExternalGameAccountState;
use App\Support\GameAccounts\PreparedGameAccount;
use App\Support\UniversalDrivers\BundledProfileCatalog;
use App\Support\UniversalDrivers\ProfileValidationException;
use Illuminate\Database\MySqlConnection;

$profiles = (new BundledProfileCatalog)->all();
$reader = new UniversalLoginAccountReader;
foreach ($databaseNames as $type => $databaseName) {
    $pdo->exec("USE `$databaseName`");
    $connection = new MySqlConnection($pdo, $databaseName, '', [
        'driver' => 'mysql', 'database' => $databaseName, 'prefix' => '',
    ]);
    $ids = $type === 'rusacis' ? ['rusacis'] : ['l2j_mobius', 'l2j_mobius_legacy', 'l2j_server'];
    $insert = $pdo->prepare('INSERT INTO accounts(login, password) VALUES (?, ?)');
    foreach (['catalog_a', 'catalog_b', 'catalog%literal', 'catalog!literal', 'catalogX'] as $login) {
        $insert->execute([$login, 'fixture-secret']);
    }
    foreach ($ids as $profileId) {
        $profile = $profiles['login:'.$profileId];
        $diagnostics = $reader->diagnose($connection, $profile);
        if ($diagnostics !== ['missing_required' => [], 'missing_optional' => []]) {
            throw new RuntimeException("Unexpected schema gap in fixture $profileId: ".json_encode($diagnostics));
        }
        $alice = $reader->summary($connection, $profile, 'alice');
        if ($alice === null || $alice['login'] !== 'alice' || $alice['status'] !== 'active'
            || $alice['last_active'] !== 1750000000
            || $alice['created_at'] !== ($type === 'rusacis' ? null : '1760000000')) {
            throw new RuntimeException("Account summary mismatch in $profileId");
        }
        foreach (['missing', "alice' OR 1=1 --"] as $login) {
            if ($reader->summary($connection, $profile, $login) !== null) {
                throw new RuntimeException("Unexpected account lookup result in $profileId");
            }
        }
        $bob = $reader->summary($connection, $profile, 'bob');
        if ($bob === null || $bob['status'] !== 'blocked' || $bob['last_active'] <= 0) {
            throw new RuntimeException("Blocked account state not detected: $profileId");
        }
        $firstPage = $reader->accountPage($connection, $profile, 'catalog_', null, 1);
        $secondPage = $reader->accountPage($connection, $profile, 'catalog_', $firstPage['next_cursor'], 1);
        if (array_column($firstPage['accounts'], 'login') !== ['catalog_a'] || $firstPage['next_cursor'] !== 'catalog_a'
            || array_column($secondPage['accounts'], 'login') !== ['catalog_b'] || $secondPage['next_cursor'] !== null
            || array_keys($firstPage['accounts'][0]) !== ['login', 'created_at', 'last_active', 'status']) {
            throw new RuntimeException("Account listing, cursor or public projection failed for $profileId.");
        }
        foreach (['catalog%' => ['catalog%literal'], 'catalog!' => ['catalog!literal'], "catalog' OR 1=1 --" => []] as $prefix => $expectedLogins) {
            if (array_column($reader->accountPage($connection, $profile, $prefix)['accounts'], 'login') !== $expectedLogins) {
                throw new RuntimeException("Account prefix escaping failed for $profileId.");
            }
        }
        $unsafeMetadata = $profile;
        $unsafeMetadata['config']['accounts']['fields']['created_at'] = $profile['config']['accounts']['fields']['password'];
        try {
            $reader->accountPage($connection, $unsafeMetadata);
            throw new RuntimeException('Mapped password column was exposed by account listing.');
        } catch (ProfileValidationException) {
            // Expected: credential columns are not public metadata.
        }
        $email = $type === 'rusacis' ? 'not-read-by-game' : 'alice@example.invalid';
        $credential = $type === 'rusacis' ? '$2a$10$INVALID_FIXTURE_ONLY' : 'fixture';
        $cases = [
            new PreparedGameAccount('alice', $credential, $email),
            new PreparedGameAccount('alice', 'invalid-credential', $email),
            new PreparedGameAccount('absent', $credential, $email),
            new PreparedGameAccount('alice', $credential, 'mismatched@example.invalid'),
        ];
        $expected = [
            ExternalGameAccountState::Matching,
            ExternalGameAccountState::Conflict,
            ExternalGameAccountState::Missing,
            $type === 'rusacis' ? ExternalGameAccountState::Matching : ExternalGameAccountState::Conflict,
        ];
        foreach ($cases as $i => $case) {
            if ($reader->inspect($connection, $profile, $case) !== $expected[$i]) {
                throw new RuntimeException("Prepared credential mismatch in $profileId for {$case->login}");
            }
        }
        $unsafe = $profile;
        $unsafe['config']['accounts']['fields']['login'] = 'login` OR 1=1';
        try {
            $reader->summary($connection, $unsafe, 'alice');
            throw new RuntimeException('Unsafe SQL column was accepted.');
        } catch (ProfileValidationException) {
            // Expected: rejected before touching game data.
        }
        echo "OK: $profileId SQL account lookup, inspection and injection\n";
    }

    $pdo->exec("DELETE FROM accounts WHERE login IN ('catalog_a', 'catalog_b', 'catalog%literal', 'catalog!literal', 'catalogX')");

    // Listing needs a unique identity, even on a readable external table.
    $pdo->exec('ALTER TABLE accounts DROP INDEX uk_login_i5');
    try {
        try {
            $reader->accountPage($connection, $profiles['login:'.$ids[0]]);
            throw new RuntimeException('Account listing accepted a non-unique login column.');
        } catch (ProfileValidationException) {
            // Expected: a stable cursor requires a unique key.
        }
    } finally {
        $pdo->exec('ALTER TABLE accounts ADD UNIQUE KEY uk_login_i5 (login)');
    }

    // Optional game metadata is not required for account lookups.
    $optionalColumn = $type === 'rusacis' ? 'last_active' : 'lastactive';
    $pdo->exec("ALTER TABLE `accounts` DROP COLUMN `$optionalColumn`");
    $diagnostics = $reader->diagnose($connection, $profiles['login:'.$ids[0]]);
    if (! in_array('accounts.'.$optionalColumn, $diagnostics['missing_optional'], true) || $diagnostics['missing_required'] !== []) {
        throw new RuntimeException('Missing optional column not reported correctly.');
    }
    $account = $reader->summary($connection, $profiles['login:'.$ids[0]], 'alice');
    if ($account === null || $account['last_active'] !== 0) {
        throw new RuntimeException('Missing optional activity must not break lookup.');
    }
    $statusColumn = $type === 'rusacis' ? 'access_level' : 'accessLevel';
    $pdo->exec("ALTER TABLE `accounts` DROP COLUMN `$statusColumn`");
    $account = $reader->summary($connection, $profiles['login:'.$ids[0]], 'alice');
    $page = $reader->accountPage($connection, $profiles['login:'.$ids[0]], 'alice');
    if (count($page['accounts']) !== 1 || $page['accounts'][0]['last_active'] !== 0 || $page['accounts'][0]['status'] !== 'unknown') {
        throw new RuntimeException('Missing optional metadata must not break account listing.');
    }
    if ($account === null || $account['status'] !== 'unknown') {
        throw new RuntimeException('Absent access field must not masquerade as active.');
    }
    if ($type !== 'rusacis') {
        // Mobius account identity includes the email. Do not silently accept
        // a matching stored hash if the configured email column vanished.
        $pdo->exec('ALTER TABLE `accounts` DROP COLUMN `email`');
        $emailMissing = new PreparedGameAccount('alice', 'fixture', 'alice@example.invalid');
        if ($reader->inspect($connection, $profiles['login:'.$ids[0]], $emailMissing) !== ExternalGameAccountState::Conflict) {
            throw new RuntimeException('Missing mapped email must cause a conflict.');
        }
    }
    echo "OK: $type missing optional LoginServer metadata\n";
}
