<?php

/**
 * Part of mysql-fixtures.php: disposable, localhost-only MySQL, Composer vendor.
 * Exercises the same writer used by verified LoginServer profiles.
 */
if (getenv('KAEV_UNIVERSAL_MYSQL_TEST') !== '1' || ! isset($pdo, $databaseNames)) {
    throw new RuntimeException('Universal LoginServer write parity needs isolated MySQL fixtures.');
}
require_once __DIR__.'/../../../vendor/autoload.php';

use App\Services\GameAccounts\UniversalLoginAccountReader;
use App\Services\GameAccounts\UniversalLoginAccountWriter;
use App\Services\Servers\UniversalProfileSchemaProbe;
use App\Support\GameAccounts\ExternalGameAccountState;
use App\Support\GameAccounts\PreparedGameAccount;
use App\Support\UniversalDrivers\BundledProfileCatalog;
use App\Support\UniversalDrivers\LoginProfileEditor;
use App\Support\UniversalDrivers\ProfileEditorDraft;
use App\Support\UniversalDrivers\ProfileFormat;
use App\Support\UniversalDrivers\ProfileValidationException;
use App\Support\UniversalDrivers\ProfileValidator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;

$profiles = (new BundledProfileCatalog)->all();
$writer = new UniversalLoginAccountWriter;
$reader = new UniversalLoginAccountReader;
foreach ($databaseNames as $type => $name) {
    $pdo->exec("USE `$name`");
    $pdo->exec('ALTER TABLE `accounts` MODIFY `login` VARCHAR(255) NOT NULL, ADD UNIQUE KEY `uk_login_i5` (`login`)');
    $db = new MySqlConnection($pdo, $name, '', ['driver' => 'mysql', 'database' => $name, 'prefix' => '']);
    foreach (($type === 'rusacis' ? ['rusacis'] : ['l2j_mobius', 'l2j_mobius_legacy', 'l2j_server']) as $id) {
        $profile = $profiles['login:'.$id];
        $hash = $writer->preparePassword($profile, 'Testing123');
        if (! $writer->acceptsCredential($profile, $hash)) {
            throw new RuntimeException("Prepared password format is incompatible for $id");
        }
        if ($id === 'rusacis') {
            if (! str_starts_with($hash, '$2a$10$') || ! password_verify('Testing123', $hash)) {
                throw new RuntimeException('RUSaCis BCrypt $2a$ proof is invalid.');
            }
        } elseif ($hash !== base64_encode(sha1('Testing123', true))) {
            throw new RuntimeException("$id SHA1/Base64 password parity failed.");
        }
        $login = match ($id) {
            'rusacis' => 'testRusacis',
            'l2j_mobius' => 'testMobius',
            'l2j_mobius_legacy' => 'testLegacy',
            'l2j_server' => 'testL2JServer',
        };
        $email = 'test@example.invalid';
        $prepared = new PreparedGameAccount($login, $hash, $email);
        if ($reader->inspect($db, $profile, $prepared) !== ExternalGameAccountState::Missing) {
            throw new RuntimeException('A new login should not exist yet.');
        }
        $writer->create($db, $profile, $prepared);
        if ($reader->inspect($db, $profile, $prepared) !== ExternalGameAccountState::Matching) {
            throw new RuntimeException('Created game account does not match immutable recovery proof.');
        }
        $stored = $db->table('accounts')->where('login', $login)->first();
        if ($stored === null || $stored->password !== $hash
            || ($type === 'rusacis' && ((int) $stored->last_active !== 0 || (int) $stored->last_server !== 1))
            || ($type !== 'rusacis' && $stored->email !== $email)) {
            throw new RuntimeException('Account creation changed the credential, identity or server-owned defaults.');
        }
        // Simulate lost client response after the committed insert: a retry
        // must fail at the unique index; read-only inspection resolves state.
        try {
            $writer->create($db, $profile, $prepared);
            throw new RuntimeException('Repeated account creation inserted duplicate.');
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
        }
        if ($reader->inspect($db, $profile, $prepared) !== ExternalGameAccountState::Matching) {
            throw new RuntimeException('Account creation recovery must match original proof.');
        }
        $next = $writer->preparePassword($profile, 'Changed123');
        if (! $writer->changePreparedPassword($db, $profile, $login, $hash, $next)
            || ! $writer->changePreparedPassword($db, $profile, $login, $hash, $next)) {
            throw new RuntimeException('Password change/retry was not idempotent.');
        }
        if ($reader->inspect($db, $profile, new PreparedGameAccount($login, $next, $email)) !== ExternalGameAccountState::Matching) {
            throw new RuntimeException('Stored replacement password does not match proof.');
        }
        $alias = strtolower($login) !== $login ? strtolower($login) : strtoupper($login);
        if ($alias !== $login && $writer->changePreparedPassword($db, $profile, $alias, $next, $hash) !== false) {
            throw new RuntimeException("Password writer accepted a noncanonical login for $profileId.");
        }
        if ($writer->changePreparedPassword($db, $profile, 'missingAccount', $hash, $next) !== false) {
            throw new RuntimeException('Password change must not create unknown account.');
        }
        try {
            $writer->changePreparedPassword($db, $profile, $login, $hash, $writer->preparePassword($profile, 'Other123'));
            throw new RuntimeException('A stale password change unexpectedly overwrote an account.');
        } catch (RuntimeException $e) {
            if (! str_contains($e->getMessage(), 'differs')) {
                throw $e;
            }
        }
        $bad = $profile;
        $bad['config']['capabilities'] = ['account_lookup'];
        try {
            $writer->create($db, $bad, $prepared);
            throw new RuntimeException('Creation without capability was accepted.');
        } catch (ProfileValidationException) {
            // Expected.
        }
        echo "OK: $id write parity, unique index, immutable BCrypt/SHA1, retry, conflict and ownership proof\n";
    }
    if ($type === 'l2j_mobius') {
        // Unsalted hex schemes go through the same create / recovery / change flow on a real server.
        foreach (['whirlpool_hex' => 'hexWhirlpool', 'sha1_hex' => 'hexSha1', 'sha256_hex' => 'hexSha256', 'md5_hex' => 'hexMd5'] as $scheme => $hexLogin) {
            $hexProfile = $profiles['login:l2j_mobius'];
            $hexProfile['config']['password'] = ['scheme' => $scheme];
            $algorithm = ProfileFormat::HEX_PASSWORD_SCHEMES[$scheme][0];
            $hexHash = $writer->preparePassword($hexProfile, 'Testing123');
            if ($hexHash !== hash($algorithm, 'Testing123')) {
                throw new RuntimeException("$scheme digest differs from the reference implementation.");
            }
            $hexPrepared = new PreparedGameAccount($hexLogin, $hexHash, 'hex@example.invalid');
            $writer->create($db, $hexProfile, $hexPrepared);
            if ($reader->inspect($db, $hexProfile, $hexPrepared) !== ExternalGameAccountState::Matching) {
                throw new RuntimeException("$scheme account does not match its recovery proof.");
            }
            $stored = $pdo->query("SELECT password FROM accounts WHERE login = '$hexLogin'")->fetchColumn();
            if ($stored !== $hexHash) {
                throw new RuntimeException("$scheme hash was stored altered or truncated.");
            }
            $hexNext = $writer->preparePassword($hexProfile, 'Changed123');
            if (! $writer->changePreparedPassword($db, $hexProfile, $hexLogin, $hexHash, $hexNext)
                || ! $writer->changePreparedPassword($db, $hexProfile, $hexLogin, $hexHash, $hexNext)) {
                throw new RuntimeException("$scheme password change was not idempotent.");
            }
            echo "OK: $scheme create, read-back, inspect and idempotent change on a real server\n";
        }
        // A password column that cannot hold the digest is refused before any write.
        $pdo->exec("DELETE FROM accounts WHERE login LIKE 'hex%'");
        $pdo->exec('ALTER TABLE `accounts` MODIFY `password` VARCHAR(45) NULL');
        $narrow = $profiles['login:l2j_mobius'];
        $narrow['config']['password'] = ['scheme' => 'whirlpool_hex'];
        try {
            $writer->create($db, $narrow, new PreparedGameAccount('narrowColumn', $writer->preparePassword($narrow, 'Testing123'), 'n@example.invalid'));
            throw new RuntimeException('A 128-character hash was written into VARCHAR(45).');
        } catch (ProfileValidationException $e) {
            if (! str_contains($e->getMessage(), 'holds 45 characters')) {
                throw $e;
            }
        }
        $sha1Profile = $profiles['login:l2j_mobius'];
        $writer->create($db, $sha1Profile, new PreparedGameAccount('narrowOk', $writer->preparePassword($sha1Profile, 'Testing123'), 'n@example.invalid'));
        $pdo->exec('ALTER TABLE `accounts` MODIFY `password` VARCHAR(255) NULL');
        echo "OK: password column width guard (VARCHAR(45) refuses Whirlpool, accepts SHA-1/Base64)\n";

        $lucera = $profiles['login:lucera2'];
        $probe = new UniversalProfileSchemaProbe;
        $credential = $writer->preparePassword($lucera, 'Testing123');
        $pdo->exec('ALTER TABLE `accounts` MODIFY `password` VARCHAR(87) NULL');
        if (array_column($probe->problems($db, $lucera), 'key') !== ['drivers.schema_password_length']) {
            throw new RuntimeException('Lucera preflight accepted a column smaller than 88 characters.');
        }
        $pdo->exec('ALTER TABLE `accounts` MODIFY `password` VARCHAR(88) NULL');
        if ($probe->problems($db, $lucera) !== []) {
            throw new RuntimeException('Lucera preflight rejected an 88-character column.');
        }
        $account = new PreparedGameAccount('luceraFixture', $credential, 'lucera@example.invalid');
        $writer->create($db, $lucera, $account);
        if ($reader->inspect($db, $lucera, $account) !== ExternalGameAccountState::Matching) {
            throw new RuntimeException('Lucera account did not match its stored credential.');
        }
        $pdo->exec('ALTER TABLE `accounts` MODIFY `password` VARCHAR(255) NULL');
        echo "OK: Whirlpool/Base64 rejects VARCHAR(87), accepts VARCHAR(88) and writes a recoverable credential\n";
    }
    if ($type === 'l2j_mobius') {
        // A driver assembled the way the editor assembles it: own table and column names, MD5.
        $pdo->exec('CREATE TABLE `site_players` (`user_name` VARCHAR(45) NOT NULL, `pass_hash` VARCHAR(32) NOT NULL, `mail` VARCHAR(100) NULL, UNIQUE KEY `uk_user` (`user_name`))');
        $draft = (new ProfileEditorDraft)->blank('login');
        $draft['id'] = 'custom-md5-site';
        $draft['name'] = 'Custom MD5 site';
        $draft['config']['capabilities'] = ['account_lookup', 'account_creation', 'password_change'];
        $draft['config']['accounts'] = [
            'table' => 'site_players',
            'fields' => ['login' => 'user_name', 'password' => 'pass_hash', 'email' => 'mail'],
            'ownership' => ['identity' => 'login', 'column' => 'user_name'],
            'create' => ['columns' => ['user_name' => 'login', 'pass_hash' => 'credential', 'mail' => 'email']],
        ];
        $draft['config']['password'] = ['scheme' => 'md5_hex'];
        $custom = (new LoginProfileEditor)->prepare($draft, 'accounts');
        (new ProfileValidator)->validate($custom);
        $customHash = $writer->preparePassword($custom, 'Testing123');
        $customAccount = new PreparedGameAccount('customUser', $customHash, 'custom@example.invalid');
        if ($reader->inspect($db, $custom, $customAccount) !== ExternalGameAccountState::Missing) {
            throw new RuntimeException('A custom-schema login should not exist yet.');
        }
        $writer->create($db, $custom, $customAccount);
        if ($reader->inspect($db, $custom, $customAccount) !== ExternalGameAccountState::Matching) {
            throw new RuntimeException('Custom-schema account does not match its recovery proof.');
        }
        $row = $pdo->query("SELECT pass_hash, mail FROM site_players WHERE user_name = 'customUser'")->fetch(PDO::FETCH_ASSOC);
        if ($row !== ['pass_hash' => md5('Testing123'), 'mail' => 'custom@example.invalid']) {
            throw new RuntimeException('Custom-schema row was stored differently from the profile.');
        }
        $customNext = $writer->preparePassword($custom, 'Changed123');
        if (! $writer->changePreparedPassword($db, $custom, 'customUser', $customHash, $customNext)) {
            throw new RuntimeException('Custom-schema password change failed.');
        }
        // A numeric password column is unsafe even when its declared mapping
        // is valid. Both activation and runtime must reject it.
        $pdo->exec('ALTER TABLE `site_players` ADD COLUMN `numeric_hash` BIGINT NULL');
        $numeric = $custom;
        $numeric['config']['accounts']['fields']['password'] = 'numeric_hash';
        unset($numeric['config']['accounts']['create']['columns']['pass_hash']);
        $numeric['config']['accounts']['create']['columns']['numeric_hash'] = 'credential';
        $numeric = (new LoginProfileEditor)->prepare($numeric, 'site_players');
        $issues = (new UniversalProfileSchemaProbe)->problems($db, $numeric);
        if (! in_array('drivers.schema_password_type', array_column($issues, 'key'), true)) {
            throw new RuntimeException('Activation accepted a numeric password column.');
        }
        try {
            $writer->create($db, $numeric, new PreparedGameAccount('numericUser', $customHash, 'numeric@example.invalid'));
            throw new RuntimeException('Runtime accepted a numeric password column.');
        } catch (ProfileValidationException) {
            if ($db->table('site_players')->where('user_name', 'numericUser')->exists()) {
                throw new RuntimeException('Rejected password mapping wrote an account.');
            }
        }
        // A numeric login column with a real unique index is still unsafe.
        $pdo->exec('CREATE TABLE numeric_players (user_name BIGINT NOT NULL PRIMARY KEY, pass_hash VARCHAR(32) NOT NULL, mail VARCHAR(100) NULL)');
        $pdo->exec("INSERT INTO numeric_players VALUES (0, 'd41d8cd98f00b204e9800998ecf8427e', 'fixture@example.invalid')");
        $numericLogin = $custom;
        $numericLogin['config']['accounts']['table'] = 'numeric_players';
        $numericLogin = (new LoginProfileEditor)->prepare($numericLogin, 'site_players');
        if (! in_array('drivers.schema_identity_type', array_column((new UniversalProfileSchemaProbe)->problems($db, $numericLogin), 'key'), true)) {
            throw new RuntimeException('Activation accepted a numeric login column.');
        }
        foreach ([
            static fn () => $reader->summary($db, $numericLogin, 'customUser'),
            static fn () => $writer->create($db, $numericLogin, $customAccount),
        ] as $operation) {
            try {
                $operation();
                throw new RuntimeException('Numeric login mapping reached a game account operation.');
            } catch (ProfileValidationException) {
                // Expected.
            }
        }
        if ($db->table('numeric_players')->count() !== 1) {
            throw new RuntimeException('Rejected login mapping changed the database.');
        }
        $pdo->exec('DROP TABLE numeric_players');
        $pdo->exec('DROP TABLE `site_players`');
        echo "OK: custom-schema MD5 driver built like the editor builds it (own table and columns)\n";
    }
    // A valid JSON mapping alone must not enable unsafe writes or recovery
    // without an enforced unique login key. Restore the index for the
    // following read/inspection parity scenarios sharing this fixture.
    $pdo->exec('ALTER TABLE `accounts` DROP INDEX `uk_login_i5`');
    $profile = $profiles['login:'.($type === 'rusacis' ? 'rusacis' : 'l2j_mobius')];
    $prepared = new PreparedGameAccount('indexMissing', $writer->preparePassword($profile, 'Valid123'), 'test@example.invalid');
    try {
        try {
            $writer->create($db, $profile, $prepared);
            throw new RuntimeException('Unsafe account creation without unique login index was accepted.');
        } catch (ProfileValidationException) {
            // Expected.
        }
        try {
            $reader->inspect($db, $profile, $prepared);
            throw new RuntimeException('Unsafe account recovery without unique login index was accepted.');
        } catch (ProfileValidationException) {
            // Expected.
        }
    } finally {
        $pdo->exec('ALTER TABLE `accounts` ADD UNIQUE KEY `uk_login_i5` (`login`)');
    }
}
