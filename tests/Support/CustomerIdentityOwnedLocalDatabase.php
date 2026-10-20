<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Only the isolated runner removes this database, by disposing of its entire owned cluster. */
final class CustomerIdentityOwnedLocalDatabase
{
    public const CONNECTION = 'customer_identity_owned_local';

    public const OBSERVER = 'customer_identity_owned_local_observer';

    private static ?array $owned = null;

    private function __construct(
        private readonly string $originalDefault,
        public readonly array $ownership,
    ) {}

    /** Validate the runner BEFORE bootstrapping Laravel or opening any database connection. */
    public static function assertRunner(): array
    {
        $root = dirname(__DIR__, 2);
        $directory = dirname($root).'/pgdata';
        $php = dirname($root).'/php-worker';
        $port = getenv('DB_PORT');
        if (PHP_SAPI !== 'cli' || realpath($root) !== $root || basename($root) !== 'project'
            || getenv('BELBUR_ISOLATED_ROOT') !== $root || getenv('APP_BASE_PATH') !== $root
            || getenv('BELBUR_ISOLATED_PHP') !== $php || ! is_executable($php) || realpath($php) !== $php
            || ini_get('auto_prepend_file') !== $root.'/tests/Support/isolated-bootstrap.php'
            || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
            || getenv('DB_DATABASE') !== 'belbur_aqua_test' || getenv('DB_HOST') !== '127.0.0.1'
            || getenv('DB_USERNAME') !== 'postgres' || getenv('DB_PASSWORD') !== '' || getenv('DB_URL') !== ''
            || ! is_string($port) || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535 || (int) $port === 5432
            || ! is_dir($directory) || realpath($directory) !== $directory) {
            throw new RuntimeException('Committed local identity tests require test:isolated and its exact owned pgdata/port; no existing website database is allowed.');
        }

        return ['root' => $root, 'directory' => $directory, 'port' => (int) $port, 'php' => $php];
    }

    /** No caller-supplied credentials, URLs, replicas, PDO options or search paths are accepted. */
    public static function configuration(string $database): array
    {
        $runner = self::assertRunner();
        if (! in_array($database, ['belbur_aqua_test', 'belbur_aqua_dev'], true)) {
            throw new RuntimeException('Unexpected owned identity database name.');
        }

        return [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => $runner['port'],
            'database' => $database, 'username' => 'postgres', 'password' => '',
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable',
        ];
    }

    /** Verify the actual backend, not just a configuration claiming to be local. */
    public static function verify(Connection $connection, string $database, ?array $expected = null): array
    {
        $runner = self::assertRunner();
        if (! in_array($database, ['belbur_aqua_test', 'belbur_aqua_dev'], true)
            || $connection->getDriverName() !== 'pgsql' || $connection->getConfig('database') !== $database
            || $connection->getConfig('host') !== '127.0.0.1' || (int) $connection->getConfig('port') !== $runner['port']
            || $connection->getConfig('username') !== 'postgres' || $connection->getConfig('password') !== ''
            || ! in_array($connection->getConfig('url'), [null, ''], true)
            || $connection->getConfig('read') !== null || $connection->getConfig('write') !== null
            || $connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new RuntimeException('Refusing an unverified or transactional local identity connection.');
        }
        $identity = $connection->selectOne(<<<'SQL'
            SELECT current_database() AS name, current_user AS username,
                current_setting('data_directory') AS directory, host(inet_server_addr()) AS address,
                inet_server_port() AS port,
                (SELECT oid::text FROM pg_catalog.pg_database WHERE datname = current_database()) AS oid
            SQL, [], false);
        if ($identity->name !== $database || $identity->username !== 'postgres' || $identity->address !== '127.0.0.1'
            || $identity->directory !== $runner['directory'] || realpath($identity->directory) !== $runner['directory']
            || (int) $identity->port !== $runner['port']) {
            throw new RuntimeException('Owned PostgreSQL identity mismatch; refusing local identity writes.');
        }
        $ownership = ['root' => $runner['root'], 'directory' => $runner['directory'], 'port' => $runner['port'], 'oid' => $identity->oid];
        if ($expected !== null && $expected !== $ownership) {
            throw new RuntimeException('Owned local identity database changed identity.');
        }

        return $ownership;
    }

    public static function open(): self
    {
        self::assertRunner();
        if (base_path() !== dirname(__DIR__, 2) || ! app()->environment('testing') || config('app.env') !== 'testing') {
            throw new RuntimeException('Verify the isolated testing application before selecting a local database.');
        }
        $original = config('database.default');
        $root = DB::connection($original);
        $rootIdentity = self::verify($root, 'belbur_aqua_test');
        $existing = $root->selectOne("SELECT oid::text AS oid FROM pg_catalog.pg_database WHERE datname = 'belbur_aqua_dev'", [], false);
        if ($existing === null) {
            if (self::$owned !== null) {
                throw new RuntimeException('The previously owned database disappeared; refusing to recreate it.');
            }
            $root->statement('CREATE DATABASE belbur_aqua_dev');
            $existing = $root->selectOne("SELECT oid::text AS oid FROM pg_catalog.pg_database WHERE datname = 'belbur_aqua_dev'", [], false);
            if ($existing === null) {
                throw new RuntimeException('Could not identify the newly created owned local database.');
            }
            $created = true;
        } else {
            $created = false;
        }
        $ownership = array_replace($rootIdentity, ['oid' => $existing->oid]);
        if (! $created && self::$owned !== $ownership) {
            throw new RuntimeException('Refusing a pre-existing/unowned belbur_aqua_dev. Select only CustomerIdentityLocalPostgresTest.php in a new isolated run.');
        }
        config([
            'database.connections.'.self::CONNECTION => self::configuration('belbur_aqua_dev'),
            'database.connections.'.self::OBSERVER => self::configuration('belbur_aqua_dev'),
        ]);
        DB::purge(self::CONNECTION);
        DB::purge(self::OBSERVER);
        $local = DB::connection(self::CONNECTION);
        self::verify($local, 'belbur_aqua_dev', $ownership);
        if ($created) {
            // Ordinary forward migrations ONCE on a database created above; never fresh/refresh/reset.
            $status = Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true, '--no-interaction' => true]);
            if ($status !== 0) {
                throw new RuntimeException('Owned local identity migrations failed: '.Artisan::output());
            }
        }
        self::verify($local, 'belbur_aqua_dev', $ownership);
        self::protect($local);
        $observer = DB::connection(self::OBSERVER);
        self::verify($observer, 'belbur_aqua_dev', $ownership);
        self::protect($observer);
        self::$owned = $ownership;
        DB::setDefaultConnection(self::CONNECTION);

        return new self($original, $ownership);
    }

    public static function protect(Connection $connection): void
    {
        $connection->beforeExecuting(static function (string $sql): void {
            if (preg_match('/\b(?:TRUNCATE|DELETE\s+FROM|DROP\s+(?:TABLE|SCHEMA|DATABASE)|DISABLE\s+TRIGGER|session_replication_role)\b/i', $sql) === 1) {
                throw new RuntimeException('Committed local identity fixtures and enabled triggers must remain intact until owned cluster removal.');
            }
        });
    }

    public function observer(): Connection
    {
        return DB::connection(self::OBSERVER);
    }

    public function close(): void
    {
        // Disconnect only. No fixture cleanup, transaction rollback, database drop or schema reset.
        DB::disconnect(self::OBSERVER);
        DB::disconnect(self::CONNECTION);
        DB::setDefaultConnection($this->originalDefault);
    }
}
