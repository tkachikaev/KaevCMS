<?php

namespace App\Services\GameAccounts;

use App\Contracts\LoginServerDriver;
use App\Support\GameAccounts\ExternalGameAccountState;
use App\Support\GameAccounts\PreparedGameAccount;
use App\Support\UniversalDrivers\ProfileSchema;
use App\Support\UniversalDrivers\ProfileValidationException;
use Illuminate\Database\Connection;

/** Adapter to the existing account reservation/recovery contract. */
final class UniversalLoginDriver implements LoginServerDriver
{
    /** @param array<string,mixed> $profile */
    public function __construct(
        private readonly array $profile,
        private readonly UniversalLoginAccountReader $reader,
        private readonly UniversalLoginAccountWriter $writer,
    ) {}

    public function supportsGameDriver(string $driver): bool
    {
        // The gateway independently verifies both profiles' account-ownership
        // contract. Never assume driver names have to match.
        return ($this->profile['config']['accounts']['ownership']['identity'] ?? null) === 'login';
    }

    public function encodePassword(string $password): string
    {
        return $this->writer->preparePassword($this->profile, $password);
    }

    public function acceptsCredential(string $credential): bool
    {
        return $this->writer->acceptsCredential($this->profile, $credential);
    }

    public function inspect(Connection $database, PreparedGameAccount $account): ExternalGameAccountState
    {
        return $this->reader->inspect($database, $this->profile, $account);
    }

    public function create(Connection $database, PreparedGameAccount $account): void
    {
        $this->writer->create($database, $this->profile, $account);
    }

    public function changePassword(Connection $database, string $login, string $password): bool
    {
        $fields = $this->profile['config']['accounts']['fields'];
        $table = $this->profile['config']['accounts']['table'];
        if (! ProfileSchema::identityColumnMatches($database, $table, $fields['login'], 'login')) {
            throw new ProfileValidationException('LoginServer account login must use a string column.');
        }
        $stored = $database->table($table)->where($fields['login'], $login)
            ->whereRaw('BINARY '.$database->getQueryGrammar()->wrap($fields['login']).' = BINARY ?', [$login])
            ->first([$fields['password']]);
        if ($stored === null) {
            return false;
        }

        // Never retry a lost-response bcrypt change with a freshly generated
        // credential; caller must have a stable operation key for such recovery.
        return $this->writer->changePreparedPassword($database, $this->profile, $login,
            (string) $stored->{$fields['password']}, $this->encodePassword($password));
    }

    public function summary(Connection $database, string $login): ?array
    {
        return $this->reader->summary($database, $this->profile, $login);
    }

    public function loginCollation(Connection $database): ?string
    {
        $accounts = $this->profile['config']['accounts'];
        if (! ProfileSchema::hasUniqueColumn($database, $accounts['table'], $accounts['fields']['login'])) {
            return null;
        }

        return ProfileSchema::textIdentityCollation($database, $accounts['table'], $accounts['fields']['login']);
    }

    public function accountPage(Connection $database, string $prefix = '', ?string $after = null, int $limit = 50): array
    {
        return $this->reader->accountPage($database, $this->profile, $prefix, $after, $limit);
    }
}
