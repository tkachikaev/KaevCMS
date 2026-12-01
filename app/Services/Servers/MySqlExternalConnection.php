<?php

namespace App\Services\Servers;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

/** Shared connection configuration and lifecycle for external MySQL operations. */
final class MySqlExternalConnection
{
    private const TLS_CA_FILENAME = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.(?:pem|crt)\z/iD';

    public function __construct(private readonly MySqlSessionQueryTimeout $queryTimeout) {}

    /** @return list<string> */
    public static function tlsCaRules(): array
    {
        return ['nullable', 'string', 'max:255', 'regex:'.self::TLS_CA_FILENAME];
    }

    /** @return array<int, mixed> */
    private static function tlsOptions(string $filename, string $host, string $database): array
    {
        // Only a locally provisioned CA file in an operator-controlled directory.
        // Never accept streams, URLs, traversal or a path into another directory.
        if (strlen($filename) > 255 || preg_match(self::TLS_CA_FILENAME, $filename) !== 1) {
            throw new RuntimeException('Invalid external database TLS CA filename.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new RuntimeException('Invalid external database TLS hostname.');
        }
        if (strtolower($host) === 'localhost' || preg_match('/[;\x00-\x1f\x7f]/', $database) !== 0) {
            throw new RuntimeException('TLS requires an explicit TCP database address and a valid database name.');
        }
        $root = realpath((string) config('cms.external_database.tls_ca_directory', storage_path('app/database-ca')));
        $path = $root !== false ? realpath($root.DIRECTORY_SEPARATOR.$filename) : false;
        if ($root === false || $path === false || dirname($path) !== $root || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('External database TLS CA file is unavailable.');
        }

        // mysqlnd refuses a server without SSL when CLIENT_SSL is requested.
        // PHP 8.4+ exposes these constants on Pdo\Mysql.
        $caAttribute = defined('Pdo\Mysql::ATTR_SSL_CA') ? 'Pdo\Mysql::ATTR_SSL_CA' : 'PDO::MYSQL_ATTR_SSL_CA';
        $verifyAttribute = defined('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') ? 'Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT' : 'PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT';
        if (! extension_loaded('pdo_mysql') || ! extension_loaded('mysqlnd') || ! extension_loaded('openssl')
            || ! defined($caAttribute) || ! defined($verifyAttribute)) {
            throw new RuntimeException('External database TLS requires PDO MySQL with mysqlnd and OpenSSL.');
        }
        $ca = constant($caAttribute);
        $verify = constant($verifyAttribute);
        if (! is_int($ca) || ! is_int($verify)) {
            throw new RuntimeException('External database TLS options are unavailable.');
        }

        return [$ca => $path, $verify => true];
    }

    /** Refuse an unencrypted session before any application operation. */
    public static function assertTls(PDO $pdo): void
    {
        $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $row = $statement !== false ? $statement->fetch(PDO::FETCH_NUM) : false;
        if (! is_array($row) || ! is_string($row[1] ?? null) || trim($row[1]) === '') {
            throw new RuntimeException('External database TLS was not negotiated.');
        }
    }

    /**
     * @param  array{host:string,port:int,database:string,username:string,password:string,charset:string,collation?:string,tls_ca?:string|null}  $values
     * @return array<string,mixed>
     */
    public static function configuration(array $values): array
    {
        $charset = $values['charset'] !== '' ? $values['charset'] : 'utf8mb4';
        $options = [
            PDO::ATTR_TIMEOUT => max(1, min(30, (int) config('cms.external_database.connect_timeout_seconds', 3))),
        ];
        if (($values['tls_ca'] ?? '') !== '') {
            $options += self::tlsOptions($values['tls_ca'], $values['host'], $values['database']);
        }

        return [
            'driver' => 'mysql',
            'host' => $values['host'],
            'port' => $values['port'],
            'database' => $values['database'],
            'username' => $values['username'],
            'password' => $values['password'],
            'charset' => $charset,
            'collation' => $values['collation'] ?? match ($charset) {
                'utf8' => 'utf8_unicode_ci',
                'latin1' => 'latin1_swedish_ci',
                'cp1251' => 'cp1251_general_ci',
                default => 'utf8mb4_unicode_ci',
            },
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => $options,
        ];
    }

    /**
     * @template TResult
     *
     * @param  array{host:string,port:int,database:string,username:string,password:string,charset:string,collation?:string,tls_ca?:string|null}  $values
     * @param  callable(Connection): TResult  $callback
     * @return TResult
     */
    public function run(string $prefix, array $values, callable $callback): mixed
    {
        $name = $prefix.Str::lower(Str::random(12));
        try {
            $database = DB::connectUsing($name, self::configuration($values), true);
            if ($database instanceof Connection) {
                if (($values['tls_ca'] ?? '') !== '') {
                    $pdo = $this->queryTimeout->withNetworkReadTimeout(static fn (): PDO => $database->getPdo());
                    self::assertTls($pdo);
                    $this->queryTimeout->apply($database, (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
                } else {
                    $this->queryTimeout->apply($database);
                }

                return $callback($database);
            }

            throw new RuntimeException('Unsupported external database connection type.');
        } finally {
            try {
                DB::purge($name);
            } catch (Throwable) {
                // Cleanup must not replace the operation result.
            }
        }
    }
}
