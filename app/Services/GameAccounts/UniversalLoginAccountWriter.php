<?php

namespace App\Services\GameAccounts;

use App\Support\GameAccounts\PreparedGameAccount;
use App\Support\UniversalDrivers\ProfileFormat;
use App\Support\UniversalDrivers\ProfileSchema;
use App\Support\UniversalDrivers\ProfileValidationException;
use App\Support\UniversalDrivers\ProfileValidator;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * MySQL LoginServer writes using a validated profile. Connection selection,
 * ownership and account reservation/recovery remain the caller's responsibility.
 *
 * Callers must persist the prepared credential before an external CREATE, and
 * must retain both hashes for recovery of an ambiguous password update.
 */
final class UniversalLoginAccountWriter
{
    public function __construct(private readonly ProfileValidator $validator = new ProfileValidator) {}

    /** @param array<string,mixed> $profile */
    public function preparePassword(array $profile, string $password): string
    {
        $config = $this->configuration($profile, 'password_change', checkCapability: false);
        $passwordConfig = $config['password'];
        $hash = match ($passwordConfig['scheme']) {
            'sha1_base64', 'whirlpool_base64' => base64_encode(hash(ProfileFormat::BASE64_PASSWORD_SCHEMES[$passwordConfig['scheme']][0], $password, true)),
            'bcrypt_2a' => $this->bcrypt($password, $passwordConfig['cost']),
            'sha1_hex', 'md5_hex', 'sha256_hex', 'whirlpool_hex' => hash(ProfileFormat::HEX_PASSWORD_SCHEMES[$passwordConfig['scheme']][0], $password),
            default => throw new ProfileValidationException('Unsupported game password scheme.'),
        };

        if (! $this->acceptsCredential($profile, $hash)) {
            throw new RuntimeException('Failed to prepare the selected game password format.');
        }

        return $hash;
    }

    /** @param array<string,mixed> $profile */
    public function acceptsCredential(array $profile, string $credential): bool
    {
        $config = $this->configuration($profile, 'password_change', checkCapability: false);
        $password = $config['password'];
        if (isset(ProfileFormat::BASE64_PASSWORD_SCHEMES[$password['scheme']])) {
            $decoded = base64_decode($credential, true);

            return is_string($decoded) && strlen($decoded) === ProfileFormat::BASE64_PASSWORD_SCHEMES[$password['scheme']][1]
                && base64_encode($decoded) === $credential;
        }
        if (isset(ProfileFormat::HEX_PASSWORD_SCHEMES[$password['scheme']])) {
            return preg_match('/\A[0-9a-f]{'.ProfileFormat::HEX_PASSWORD_SCHEMES[$password['scheme']][1].'}\z/D', $credential) === 1;
        }
        if ($password['scheme'] === 'bcrypt_2a') {
            return preg_match('/\A\$2a\$(\d\d)\$[.\/A-Za-z0-9]{53}\z/D', $credential, $matches) === 1
                && (int) $matches[1] === $password['cost'];
        }

        return false;
    }

    /**
     * A duplicate-key exception is intentionally not swallowed: the existing
     * GameAccountGateway translates it and performs recovery using inspect().
     * Never perform a pre-insert 'exists then insert' without a unique index.
     *
     * @param  array<string,mixed>  $profile
     */
    public function create(Connection $database, array $profile, PreparedGameAccount $account): void
    {
        $config = $this->databaseConfig($database, $profile, 'account_creation');
        if (! $this->acceptsCredential($profile, $account->credential)) {
            throw new ProfileValidationException('Prepared account password is incompatible with the selected driver.');
        }
        if ($account->login === '' || $account->login !== trim($account->login)
            || preg_match('/\A[A-Za-z0-9]+\z/D', $account->login) !== 1) {
            throw new ProfileValidationException('Invalid game account login.');
        }
        $table = $config['accounts']['table'];
        $loginColumn = $config['accounts']['fields']['login'];
        $mapping = $config['accounts']['create']['columns'];
        $fixed = $config['accounts']['create']['fixed_values'] ?? [];
        $this->requireWritableSchema($database, $table, $loginColumn, array_merge(array_keys($mapping), array_keys($fixed)));
        $credentialColumn = array_search('credential', $mapping, true);
        if (is_string($credentialColumn)) {
            $this->requireColumnFits($database, $table, $credentialColumn, strlen($account->credential));
        }

        $values = [];
        foreach ($mapping as $column => $source) {
            $values[$column] = match ($source) {
                'login' => $account->login,
                'credential' => $account->credential,
                'email' => $account->email,
                default => throw new ProfileValidationException('Unsupported account insertion source.'),
            };
        }
        foreach ($fixed as $column => $constant) {
            $values[$column] = $constant;
        }
        $database->table($table)->insert($values);
    }

    /**
     * Compare-and-set with a PREPARED, immutable target hash, rather than a
     * newly salted BCrypt hash on every retry. True means changed/already
     * applied; false means absent. A conflicting stored hash fails closed.
     * On an unknown network outcome retry only with the SAME prepared hash.
     *
     * @param  array<string,mixed>  $profile
     */
    public function changePreparedPassword(
        Connection $database,
        array $profile,
        string $login,
        string $expectedCredential,
        string $replacementCredential,
    ): bool {
        $config = $this->databaseConfig($database, $profile, 'password_change');
        if ($login === '' || $login !== trim($login)
            || preg_match('/\A[A-Za-z0-9]+\z/D', $login) !== 1) {
            throw new ProfileValidationException('Invalid game account login.');
        }
        if (! $this->acceptsCredential($profile, $replacementCredential)) {
            throw new ProfileValidationException('Replacement game password has an incompatible format.');
        }
        $table = $config['accounts']['table'];
        $fields = $config['accounts']['fields'];
        $loginColumn = $fields['login'];
        $passwordColumn = $fields['password'];
        $this->requireWritableSchema($database, $table, $loginColumn, [$loginColumn, $passwordColumn]);
        $this->requireColumnFits($database, $table, $passwordColumn, strlen($replacementCredential));

        // Keep the indexed lookup and require the exact canonical login bytes.
        // A case-insensitive alias must not select a replacement identity.
        $query = $database->table($table)->where($loginColumn, $login)
            ->whereRaw('BINARY '.$database->getQueryGrammar()->wrap($loginColumn).' = BINARY ?', [$login]);

        // First inspect: never change a password if the expected proof has
        // already been replaced by a third party.
        $stored = (clone $query)->first([$passwordColumn]);
        if ($stored === null) {
            return false;
        }
        if (hash_equals($replacementCredential, (string) $stored->{$passwordColumn})) {
            return true;
        }
        if (! hash_equals($expectedCredential, (string) $stored->{$passwordColumn})) {
            throw new RuntimeException('Game password differs from the expected credential.');
        }
        // Compare credential bytes, not the database's potentially case-insensitive collation.
        $affected = (clone $query)
            ->whereRaw('BINARY '.$database->getQueryGrammar()->wrap($passwordColumn).' = BINARY ?', [$expectedCredential])
            ->update([$passwordColumn => $replacementCredential]);
        if ($affected === 1) {
            return true;
        }
        // In the window after a concurrent update, only an identical target
        // counts as successful. An unrelated update is never overwritten.
        $current = (clone $query)->first([$passwordColumn]);
        if ($current === null) {
            return false;
        }
        if (hash_equals($replacementCredential, (string) $current->{$passwordColumn})) {
            return true;
        }
        throw new RuntimeException('Game password changed concurrently.');
    }

    /** @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function configuration(array $profile, string $capability, bool $checkCapability = true): array
    {
        $this->validator->validate($profile);
        if ($profile['type'] !== 'login' || $profile['config']['database']['dialect'] !== 'mysql') {
            throw new ProfileValidationException('Only a MySQL LoginServer profile is supported for game account writes.');
        }
        $config = $profile['config'];
        if ($checkCapability && ! in_array($capability, $config['capabilities'], true)) {
            throw new ProfileValidationException('The LoginServer profile does not support the requested write operation.');
        }
        if (! isset($config['password'])) {
            throw new ProfileValidationException('The LoginServer profile has no password scheme.');
        }

        return $config;
    }

    /** @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function databaseConfig(Connection $database, array $profile, string $capability): array
    {
        // Reject invalid config BEFORE even inspecting the external connection.
        $config = $this->configuration($profile, $capability);
        if ($database->getDriverName() !== 'mysql') {
            throw new ProfileValidationException('Account writes require an existing MySQL connection.');
        }

        return $config;
    }

    /** @param list<string> $writeColumns */
    private function requireWritableSchema(Connection $database, string $table, string $loginColumn, array $writeColumns): void
    {
        $schema = $database->getSchemaBuilder();
        if (! $schema->hasTable($table)) {
            throw new ProfileValidationException('Required LoginServer account table is missing.');
        }
        $available = $schema->getColumnListing($table);
        foreach ($writeColumns as $column) {
            if (! in_array($column, $available, true)) {
                throw new ProfileValidationException('Required LoginServer write column is missing: '.$table.'.'.$column);
            }
        }
        if (! ProfileSchema::identityColumnMatches($database, $table, $loginColumn, 'login')) {
            throw new ProfileValidationException('LoginServer account login must use a string column.');
        }
        // Without a unique LOGIN index an update may alter several game
        // accounts, while an INSERT would not be protected against races.
        if (! ProfileSchema::hasUniqueColumn($database, $table, $loginColumn)) {
            throw new ProfileValidationException('LoginServer writes require a unique login index.');
        }
    }

    /**
     * A hash longer than its column is silently cut by a non-strict server (the account can then
     * never log in) or rejected by a strict one. Refuse early with a clear reason: classic L2J
     * tables often keep passwords in VARCHAR(45), which fits SHA-1 but not Whirlpool.
     */
    private function requireColumnFits(Connection $database, string $table, string $column, int $length): void
    {
        $problem = ProfileSchema::passwordColumnProblem($database, $table, $column, $length);
        if ($problem === null) {
            return;
        }

        if ($problem['key'] === 'drivers.schema_password_length') {
            throw new ProfileValidationException(sprintf(
                'The password column %s holds %d characters, but this password format needs %d.',
                $problem['replace']['column'],
                $problem['replace']['actual'],
                $length,
            ));
        }

        throw new ProfileValidationException('The password column '.$table.'.'.$column.' cannot store a game password hash.');
    }

    private function bcrypt(string $password, int $cost): string
    {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => $cost]);
        if (! str_starts_with($hash, '$2y$') || strlen($hash) !== 60) {
            throw new RuntimeException('Unable to prepare game BCrypt credential.');
        }

        return '$2a$'.substr($hash, 4);
    }
}
