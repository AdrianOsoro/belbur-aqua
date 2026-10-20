<?php

/**
 * Parent review/run ONLY, standalone in the real local environment (never PHPUnit).
 *
 * Read-only default:
 *   php tests/Support/customer_identity_schema.php --manifest=verified.manifest.json
 * Writes additionally require BOTH --apply --confirm-target=belbur_aqua_dev.
 * Optional --evidence=review.schema-evidence.json creates an exclusive 0600 file in
 * the existing private backup directory. It attests pre-commit checks, NOT commit
 * success or import authorization. Only exit 0 / stdout status=applied attests commit.
 *
 * Pause website/jobs/schema changes through backup and application. Apply's SHARE
 * locks exclude native table writers; check deliberately cannot acquire those locks
 * in READ ONLY mode and is only a snapshot, never a permit for a later application.
 * A changed source (including migration history) requires a new reviewed backup.
 * This gate is specifically for the signed 36-table / 512-customer pre-A.2b state.
 * Table hashes do not attest non-MVCC sequence counters or large-object contents.
 * No website providers, console routes, workbook, model, grants or importer are run.
 * The unmodified framework MigrateCommand runs in-process on the SAME writer PDO;
 * its nested migration transactions are savepoints inside our one outer transaction.
 * This file is inert when included, so its pure guards can be reused in unit tests.
 */

declare(strict_types=1);

namespace Tests\Support;

use App\Imports\Customers\CustomerIdentityLocalEnvironment;
use App\Imports\Customers\CustomerImportBackupVerification;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Database\Connection;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Facade;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

final class CustomerIdentitySchema
{
    public const ALLOWED = [
        '2026_10_19_000002_create_customer_identity_execution',
        '2026_10_20_000000_authorize_local_customer_identity_import',
    ];

    private const REQUIRED = [
        '2026_10_19_000000_create_customer_import_previews',
        '2026_10_19_000001_create_customer_identity_plans',
    ];

    private const NEW_TABLES = [
        'customer_identity_approvals', 'customer_identity_outcomes',
        'customer_identity_local_authorizations', 'customer_identity_permits',
        'customer_identity_reconciliations',
    ];

    private const EMPTY_TABLES = [
        'customer_identity_bindings', 'customer_import_runs',
        'customer_import_run_items', 'customer_import_events',
        ...self::NEW_TABLES,
    ];

    /** Only validated, non-sensitive metadata may be exposed on refusal. */
    public array $metadata = ['environment' => null, 'target' => null, 'backup_sha256' => null,
        'manifest_sha256' => null, 'original_table_count' => null, 'table_count' => null,
        'pending_count' => null, 'changed_count' => null];

    /** @return array{apply: bool, manifest: string, evidence: ?string, help: bool} */
    public static function options(array $arguments): array
    {
        if ($arguments === ['--help']) {
            return ['apply' => false, 'manifest' => '', 'evidence' => null, 'help' => true];
        }
        $values = [];
        foreach ($arguments as $argument) {
            self::ensure(is_string($argument));
            $parts = explode('=', $argument, 2);
            $key = $parts[0];
            self::ensure(! array_key_exists($key, $values));
            if (in_array($key, ['--apply', '--check'], true)) {
                self::ensure(count($parts) === 1);
                $values[$key] = true;
            } else {
                self::ensure(in_array($key, ['--manifest', '--confirm-target', '--evidence'], true) && count($parts) === 2);
                $values[$key] = $parts[1];
            }
        }
        $apply = isset($values['--apply']);
        self::ensure(! ($apply && isset($values['--check']))
            && ($apply ? ($values['--confirm-target'] ?? null) === 'belbur_aqua_dev' : ! isset($values['--confirm-target'])));
        $manifest = $values['--manifest'] ?? null;
        self::ensure(self::leaf($manifest, '.manifest.json'));
        $evidence = $values['--evidence'] ?? null;
        self::ensure($evidence === null || self::leaf($evidence, '.schema-evidence.json'));

        return ['apply' => $apply, 'manifest' => $manifest, 'evidence' => $evidence, 'help' => false];
    }

    /** Additional policy on an ALREADY authenticated CustomerImportBackupVerification result. */
    public static function manifestTables(array $verified): array
    {
        $payload = $verified['payload'];
        self::ensure(($payload['table_hash_format'] ?? null) === CustomerImportDatabaseFingerprint::FORMAT
            && is_array($payload['tables'] ?? null) && array_is_list($payload['tables']) && count($payload['tables']) === 36);
        $tables = [];
        foreach ($payload['tables'] as $table) {
            self::ensure(is_array($table));
            $keys = array_keys($table);
            sort($keys, SORT_STRING);
            self::ensure($keys === ['kind', 'rows', 'schema', 'sha256', 'table']
                && is_string($table['schema']) && is_string($table['table'])
                && ! str_starts_with($table['schema'], 'pg_') && $table['schema'] !== 'information_schema'
                // This gate admits only ordinary physical tables.
                && $table['kind'] === 'r' && is_int($table['rows']) && $table['rows'] >= 0
                && is_string($table['sha256']) && preg_match('/\A[a-f0-9]{64}\z/', $table['sha256']) === 1);
            CustomerImportDatabaseFingerprint::identifier($table['schema']);
            CustomerImportDatabaseFingerprint::identifier($table['table']);
            $key = self::tableKey($table['schema'], $table['table']);
            self::ensure(! isset($tables[$key]));
            $tables[$key] = $table;
        }
        ksort($tables, SORT_STRING);
        self::ensure(($tables[self::tableKey('public', 'customers')]['rows'] ?? null) === 512
            && isset($tables[self::tableKey('public', 'migrations')]));
        foreach (['customer_identity_bindings', 'customer_import_runs', 'customer_import_run_items', 'customer_import_events'] as $name) {
            self::ensure(($tables[self::tableKey('public', $name)]['rows'] ?? null) === 0);
        }
        foreach (self::NEW_TABLES as $name) {
            self::ensure(! isset($tables[self::tableKey('public', $name)]));
        }

        return $tables;
    }

    public static function assertSignedFingerprints(array $signed, array $actual): void
    {
        self::ensure(count($signed) === count($actual));
        foreach ($signed as $key => $table) {
            self::ensure(($actual[$key] ?? null) === ['rows' => $table['rows'], 'sha256' => $table['sha256']]);
        }
    }

    public static function changedOriginalTables(array $before, array $after, bool $migrationWrites): int
    {
        $changed = 0;
        foreach ($before as $key => $hash) {
            self::ensure(isset($after[$key]));
            if ($after[$key] !== $hash) {
                self::ensure($key === self::tableKey('public', 'migrations') && $migrationWrites);
                $changed++;
            }
        }
        self::ensure($changed === ($migrationWrites ? 1 : 0));

        return $changed;
    }

    public static function sameTarget(array $actual, array $signed): bool
    {
        foreach (['database', 'database_oid', 'session_user', 'current_user', 'server_address', 'server_port',
            'server_version_num', 'system_identifier', 'data_directory', 'encoding', 'in_recovery'] as $key) {
            if (! array_key_exists($key, $actual) || ! array_key_exists($key, $signed) || $actual[$key] !== $signed[$key]) {
                return false;
            }
        }

        return ($actual['database'] ?? null) === 'belbur_aqua_dev' && ($actual['encoding'] ?? null) === 'UTF8'
            && ($actual['in_recovery'] ?? null) === false
            && is_string($actual['system_identifier']) && preg_match('/\A[0-9]+\z/', $actual['system_identifier']) === 1
            && is_string($actual['data_directory']) && str_starts_with($actual['data_directory'], '/');
    }

    /** @param list<string> $ran
     * @param  list<string>  $available
     * @return list<string>
     */
    public static function pending(array $ran, array $available): array
    {
        self::ensure(count($ran) === count(array_unique($ran)) && count($available) === count(array_unique($available)));
        foreach (self::REQUIRED as $required) {
            self::ensure(in_array($required, $ran, true) && in_array($required, $available, true));
        }
        self::ensure(array_diff(self::ALLOWED, $available) === [] && array_diff($ran, $available) === []);
        $pending = array_values(array_diff($available, $ran));
        sort($pending, SORT_STRING);
        self::ensure(array_diff($pending, self::ALLOWED) === []);

        return $pending;
    }

    /** Validate all original repository rows, and exactly the normal migrate batch additions. */
    public static function assertHistory(array $before, array $after, array $pending): void
    {
        self::ensure(count($after) === count($before) + count($pending));
        $maxId = 0;
        $maxBatch = 0;
        foreach ($before as $id => $row) {
            self::ensure(isset($after[$id]) && $after[$id] === $row);
            $decoded = json_decode($row, true, 16, JSON_THROW_ON_ERROR);
            $maxId = max($maxId, $decoded['id']);
            $maxBatch = max($maxBatch, $decoded['batch']);
        }
        $added = [];
        foreach (array_diff_key($after, $before) as $row) {
            $decoded = json_decode($row, true, 16, JSON_THROW_ON_ERROR);
            self::ensure($decoded['id'] > $maxId && $decoded['batch'] === $maxBatch + 1);
            $added[] = $decoded['migration'];
        }
        sort($added, SORT_STRING);
        $expected = $pending;
        sort($expected, SORT_STRING);
        self::ensure($added === $expected);
    }

    public function run(string $root, array $options): array
    {
        $app = $this->application($root);
        $this->assertDisabled($app);
        $backups = new CustomerImportBackupVerification;
        $verified = $backups->verify($options['manifest']);
        $signed = self::manifestTables($verified);
        $this->metadata['backup_sha256'] = $verified['archive_hash'];
        $this->metadata['manifest_sha256'] = $verified['manifest_hash'];
        $this->metadata['original_table_count'] = count($signed);
        $settings = $app['config']->get('database.connections.pgsql');
        $pdo = $this->connect($settings);
        $app->register(new DatabaseServiceProvider($app));
        $connection = $app['db']->connection('pgsql');
        $connection->setPdo($pdo)->setReadPdo($pdo);
        $connection->setReconnector(static function (): never {
            throw new RuntimeException('Schema gate refused.');
        });
        $connection->disableQueryLog();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $environment = new CustomerIdentityLocalEnvironment($backups);
        $connection->beginTransaction();
        try {
            $pdo->exec($options['apply'] ? 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED READ WRITE'
                : 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            CustomerImportDatabaseFingerprint::configure($pdo);
            $identity = $environment->identity();
            $target = $this->identity($pdo);
            self::ensure(self::sameTarget($target, $verified['payload']['target_identity'])
                && $target['session_user'] === $settings['username'] && $target['current_user'] === $settings['username']);
            $this->metadata['environment'] = 'local/pgsql';
            $this->metadata['target'] = array_intersect_key($target, array_flip([
                'database', 'database_oid', 'server_address', 'server_port', 'server_version_num', 'system_identifier',
            ]));
            $this->assertSession($pdo, $options['apply']);
            $inventory = $this->inventory($pdo);
            self::ensure($this->names($inventory) === $this->names($signed));
            $this->metadata['table_count'] = count($inventory);
            if ($options['apply']) {
                self::ensure($pdo->query('SELECT pg_try_advisory_xact_lock(1646880019, 20261020)')->fetchColumn() === true);
                // READ COMMITTED hashes are taken AFTER every lock has been acquired:
                // a native writer that committed while we waited cannot hide in an older snapshot.
                foreach ($inventory as $table) {
                    $pdo->exec('LOCK TABLE ONLY '.CustomerImportDatabaseFingerprint::identifier($table['schema']).'.'
                        .CustomerImportDatabaseFingerprint::identifier($table['table']).' IN SHARE MODE');
                }
                self::ensure($this->inventory($pdo) === $inventory);
            }
            $before = $this->fingerprints($pdo, $inventory);
            self::assertSignedFingerprints($signed, $before);
            $this->assertEmpty($before);
            $history = $this->history($pdo);
            $files = $this->migrationFiles($root);
            $pending = self::pending($this->ran($history), array_keys($files));
            $this->metadata['pending_count'] = count($pending);
            $after = $before;
            $finalInventory = $inventory;
            if ($options['apply'] && $pending !== []) {
                // Rehash the archive and recheck wall-clock freshness immediately before DDL.
                $fresh = $backups->verify($options['manifest']);
                self::ensure($fresh === $verified && $this->migrationFiles($root) === $files);
                $this->assertDisabled($app);
                self::ensure($environment->identity() === $identity && $this->identity($pdo) === $target);
                $this->assertSession($pdo, true);
                $this->migrate($app, $connection, $pdo, $root, $pending);
                self::ensure($connection->transactionLevel() === 1 && $connection->getPdo() === $pdo && $pdo->inTransaction());
                $finalInventory = $this->inventory($pdo);
                $expected = $this->names($inventory);
                foreach (self::NEW_TABLES as $name) {
                    $expected[self::tableKey('public', $name)] = ['schema' => 'public', 'table' => $name, 'kind' => 'r'];
                }
                ksort($expected, SORT_STRING);
                self::ensure($this->names($finalInventory) === $expected);
                foreach ($inventory as $key => $table) {
                    self::ensure($finalInventory[$key] === $table);
                }
                $after = $this->fingerprints($pdo, $finalInventory);
                $finalHistory = $this->history($pdo);
                self::assertHistory($history, $finalHistory, $pending);
                self::ensure($this->migrationFiles($root) === $files
                    && self::pending($this->ran($finalHistory), array_keys($files)) === []);
                $this->assertEmpty($after);
                foreach (self::NEW_TABLES as $name) {
                    self::ensure($after[self::tableKey('public', $name)]['rows'] === 0);
                }
            }
            $changed = self::changedOriginalTables($before, $after, $options['apply'] && $pending !== []);
            $this->assertDisabled($app);
            $this->assertSession($pdo, $options['apply']);
            self::ensure($environment->identity() === $identity && $this->identity($pdo) === $target);
            $result = [...$this->metadata, 'table_count' => count($finalInventory), 'changed_count' => $changed];
            if ($options['evidence'] !== null) {
                $this->evidence($root, $app, $options['evidence'], [
                    'status' => 'verified_before_transaction_end', 'mode' => $options['apply'] ? 'apply' : 'check',
                    'transaction_outcome' => 'not_attested', ...$result,
                ]);
            }
            if ($options['apply']) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }

            return $result;
        } catch (Throwable $error) {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                // Disconnect below is the last rollback backstop; never expose an exception.
            }
            throw $error;
        } finally {
            $connection->disconnect();
        }
    }

    private function application(string $root): Application
    {
        self::ensure(realpath($root) === $root);
        $app = new Application($root);
        foreach ([$app->getCachedConfigPath(), $root.'/.env', $app->configPath()] as $path) {
            $this->inside($root, $path);
        }
        $initial = Env::get('APP_ENV');
        self::ensure($initial === null || $initial === 'local');
        if ($initial === 'local') {
            $this->inside($root, $root.'/.env.local');
        }
        (new LoadEnvironmentVariables)->bootstrap($app);
        $this->inside($root, $app->environmentFilePath());
        $this->inside($root, $app->getCachedConfigPath());
        self::ensure(in_array(Env::get('APP_ENV'), [null, 'local'], true));
        (new LoadConfiguration)->bootstrap($app);
        self::ensure(! $app->isBooted() && $app->environment() === 'local' && $app['config']->get('app.env') === 'local'
            && $app['config']->get('database.default') === 'pgsql');
        foreach (['DB_URL', 'DATABASE_URL'] as $name) {
            self::ensure(in_array(Env::get($name), [null, ''], true));
        }
        $settings = $app['config']->get('database.connections.pgsql');
        $allowed = ['driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset',
            'prefix', 'prefix_indexes', 'search_path', 'sslmode'];
        self::ensure(is_array($settings) && array_diff(array_keys($settings), $allowed) === []
            && ($settings['driver'] ?? null) === 'pgsql' && ($settings['database'] ?? null) === 'belbur_aqua_dev'
            && in_array($settings['url'] ?? null, [null, ''], true)
            && in_array($settings['host'] ?? null, ['127.0.0.1', '::1'], true)
            && ($settings['prefix'] ?? '') === '' && ($settings['search_path'] ?? null) === 'public'
            && (is_int($settings['port'] ?? null) || is_string($settings['port'] ?? null))
            && ctype_digit((string) $settings['port']) && (int) $settings['port'] >= 1 && (int) $settings['port'] <= 65535
            && is_string($settings['username'] ?? null) && $settings['username'] !== ''
            && preg_match('/[\x00-\x1f\x7f]/', $settings['username']) === 0
            && is_string($settings['password'] ?? null) && ! str_contains($settings['password'], "\0")
            && in_array(strtolower((string) ($settings['charset'] ?? '')), ['utf8', 'utf-8'], true)
            && in_array($settings['sslmode'] ?? null, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true));
        $migrationTable = $app['config']->get('database.migrations');
        self::ensure((is_array($migrationTable) ? ($migrationTable['table'] ?? null) : $migrationTable) === 'migrations');
        // No alternative connection, replica, provider or console route can be resolved.
        $app['config']->set('database.connections', ['pgsql' => $settings]);

        return $app;
    }

    private function connect(array $settings): PDO
    {
        return new PDO('pgsql:host='.$settings['host'].';port='.(int) $settings['port']
            .';dbname=belbur_aqua_dev;client_encoding=UTF8;sslmode='.$settings['sslmode']
            .";connect_timeout=5;options='-c default_transaction_read_only=on -c lock_timeout=5000 -c statement_timeout=60000'",
            $settings['username'], $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false]);
    }

    private function assertDisabled(Application $app): void
    {
        self::ensure($app['config']->get('customer-imports.identity_local_enabled') === false
            && $app['config']->get('customer-imports.identity_execution_enabled') === false);
    }

    private function assertSession(PDO $pdo, bool $apply): void
    {
        $row = $pdo->query(<<<'SQL'
            SELECT current_setting('transaction_read_only') AS readonly,
                current_setting('transaction_isolation') AS isolation,
                current_setting('lock_timeout') AS lock_timeout,
                current_setting('statement_timeout') AS statement_timeout,
                current_setting('default_transaction_read_only') AS default_readonly,
                current_setting('TimeZone') AS timezone,
                current_setting('search_path') AS search_path,
                current_setting('row_security') AS row_security,
                current_setting('client_encoding') AS encoding,
                current_setting('DateStyle') AS date_style,
                current_setting('IntervalStyle') AS interval_style,
                current_setting('bytea_output') AS bytea_output,
                current_setting('extra_float_digits') AS float_digits,
                current_setting('standard_conforming_strings') AS standard_strings,
                current_setting('belbur.identity_executor', true) AS executor,
                current_setting('belbur.identity_environment', true) AS environment,
                current_setting('belbur.identity_permit_id', true) AS permit
            SQL)->fetch(PDO::FETCH_ASSOC);
        self::ensure($row['readonly'] === ($apply ? 'off' : 'on')
            && $row['isolation'] === ($apply ? 'read committed' : 'repeatable read')
            && $row['lock_timeout'] === '5s' && $row['statement_timeout'] === '1min'
            && $row['default_readonly'] === 'on' && $row['timezone'] === 'UTC' && $row['search_path'] === 'pg_catalog'
            && $row['row_security'] === 'off' && $row['encoding'] === 'UTF8' && $row['date_style'] === 'ISO, YMD'
            && $row['interval_style'] === 'postgres' && $row['bytea_output'] === 'hex' && $row['float_digits'] === '3'
            && $row['standard_strings'] === 'on');
        foreach (['executor', 'environment', 'permit'] as $key) {
            self::ensure(in_array($row[$key], [null, ''], true));
        }
    }

    private function identity(PDO $pdo): array
    {
        return json_decode($pdo->query(<<<'SQL'
            SELECT json_build_object(
                'database', current_database(),
                'database_oid', (SELECT oid::text FROM pg_catalog.pg_database WHERE datname = current_database()),
                'session_user', session_user, 'current_user', current_user,
                'server_address', host(inet_server_addr()), 'server_port', inet_server_port(),
                'server_version_num', current_setting('server_version_num')::int,
                'system_identifier', (SELECT system_identifier::text FROM pg_catalog.pg_control_system()),
                'data_directory', current_setting('data_directory'),
                'encoding', getdatabaseencoding(), 'in_recovery', pg_is_in_recovery())::text
            SQL)->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
    }

    private function inventory(PDO $pdo): array
    {
        $rows = $pdo->query(<<<'SQL'
            SELECT n.nspname AS schema, c.relname AS table, c.relkind::text AS kind, c.oid::text AS oid
            FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' AND c.relkind IN ('r', 'p', 'm', 'f')
            ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $tables = [];
        foreach ($rows as $row) {
            $tables[self::tableKey($row['schema'], $row['table'])] = $row;
        }
        ksort($tables, SORT_STRING);

        return $tables;
    }

    private function names(array $tables): array
    {
        return array_map(static fn (array $table): array => [
            'schema' => $table['schema'], 'table' => $table['table'], 'kind' => $table['kind'],
        ], $tables);
    }

    private function fingerprints(PDO $pdo, array $tables): array
    {
        $hashes = [];
        foreach ($tables as $key => $table) {
            $hashes[$key] = CustomerImportDatabaseFingerprint::table($pdo, $table['schema'], $table['table']);
        }

        return $hashes;
    }

    private function assertEmpty(array $hashes): void
    {
        foreach (self::EMPTY_TABLES as $name) {
            $key = self::tableKey('public', $name);
            if (isset($hashes[$key])) {
                self::ensure($hashes[$key] === ['rows' => 0, 'sha256' => hash('sha256', '')]);
            }
        }
    }

    private function history(PDO $pdo): array
    {
        $history = [];
        foreach (CustomerImportDatabaseFingerprint::stream($pdo, CustomerImportDatabaseFingerprint::tableSelect('public', 'migrations')) as $text) {
            $row = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
            self::ensure(is_array($row) && count($row) === 3 && is_int($row['id'] ?? null) && $row['id'] > 0
                && is_int($row['batch'] ?? null) && $row['batch'] > 0 && is_string($row['migration'] ?? null)
                && ! isset($history[$row['id']]));
            $history[$row['id']] = $text;
        }

        return $history;
    }

    private function ran(array $history): array
    {
        return array_values(array_map(static fn (string $row): string => json_decode($row, true, 16, JSON_THROW_ON_ERROR)['migration'], $history));
    }

    private function migrationFiles(string $root): array
    {
        $this->inside($root, $root.'/database/migrations');
        $paths = glob($root.'/database/migrations/*.php');
        self::ensure(is_array($paths) && $paths !== []);
        $files = [];
        foreach ($paths as $path) {
            $this->inside($root, $path);
            $name = basename($path, '.php');
            self::ensure(is_file($path) && preg_match('/\A[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+\z/', $name) === 1);
            $hash = hash_file('sha256', $path);
            self::ensure(is_string($hash));
            $files[$name] = $hash;
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    private function migrate(Application $app, Connection $connection, PDO $pdo, string $root, array $pending): void
    {
        $connection->beforeExecuting(static function () use ($connection, $pdo): void {
            self::ensure($connection->getPdo() === $pdo && $connection->transactionLevel() >= 1 && $pdo->inTransaction());
        });
        $repository = new DatabaseMigrationRepository($app['db'], 'migrations');
        $repository->setSource('pgsql');
        $migrator = new Migrator($repository, $app['db'], new Filesystem, $app['events']);
        $artisan = new ArtisanApplication($app, $app['events'], $app->version());
        $artisan->addCommand(new MigrateCommand($migrator, $app['events']));
        $paths = array_map(static fn (string $name): string => $root.'/database/migrations/'.$name.'.php', $pending);
        // Hashes use the backup's pg_catalog-only path. DDL must instead CREATE in
        // public, with pg_catalog still searched implicitly first for builtin lookup.
        $pdo->exec('SET LOCAL search_path = public');
        self::ensure($artisan->call('migrate', ['--database' => 'pgsql', '--path' => $paths,
            '--realpath' => true, '--force' => true, '--no-interaction' => true], new NullOutput) === 0);
        $pdo->exec('SET LOCAL search_path = pg_catalog');
    }

    private function evidence(string $root, Application $app, string $leaf, array $metadata): void
    {
        self::ensure(self::leaf($leaf, '.schema-evidence.json') && function_exists('posix_geteuid'));
        $directory = $app->storagePath('app/private/customer-import-backups');
        $this->inside($root, $directory);
        $current = '';
        foreach (explode('/', substr($directory, 1)) as $part) {
            $current .= '/'.$part;
            clearstatcache(true, $current);
            $stat = lstat($current);
            self::ensure(is_array($stat) && ($stat['mode'] & 0170000) === 0040000
                && in_array($stat['uid'], [0, posix_geteuid()], true) && ($stat['mode'] & 0022) === 0);
        }
        self::ensure($stat['uid'] === posix_geteuid() && ($stat['mode'] & 07777) === 0700);
        $oldMask = umask(0077);
        try {
            $stream = fopen($directory.'/'.$leaf, 'x+b');
        } finally {
            umask($oldMask);
        }
        self::ensure(is_resource($stream));
        try {
            $opened = fstat($stream);
            self::ensure(is_array($opened) && ($opened['mode'] & 0170000) === 0100000
                && ($opened['mode'] & 07777) === 0600 && $opened['uid'] === posix_geteuid() && $opened['nlink'] === 1);
            $contents = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            self::ensure(fwrite($stream, $contents) === strlen($contents) && fflush($stream) && fsync($stream));
        } finally {
            fclose($stream);
        }
    }

    private function inside(string $root, string $path): void
    {
        self::ensure(str_starts_with($path, $root.'/') && ! str_contains($path, "\0"));
        $current = $root;
        foreach (explode('/', substr($path, strlen($root) + 1)) as $part) {
            self::ensure(! in_array($part, ['', '.', '..'], true));
            $current .= '/'.$part;
            self::ensure(! is_link($current));
        }
    }

    private static function tableKey(string $schema, string $table): string
    {
        return $schema."\0".$table;
    }

    private static function leaf(mixed $leaf, string $suffix): bool
    {
        return is_string($leaf) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,160}\z/', $leaf) === 1
            && ! str_contains($leaf, '..') && str_ends_with($leaf, $suffix);
    }

    private static function ensure(bool $condition): void
    {
        if (! $condition) {
            throw new RuntimeException('Schema gate refused.');
        }
    }
}

function customerIdentitySchemaMain(array $arguments): int
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '0');
    ob_start(static fn (string $output): string => '');
    set_error_handler(static function (int $severity): bool {
        if ((error_reporting() & $severity) !== 0) {
            throw new RuntimeException('Schema gate refused.');
        }

        return true;
    });
    $gate = new CustomerIdentitySchema;
    $mode = 'check';
    try {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Schema gate refused.');
        }
        $options = CustomerIdentitySchema::options($arguments);
        if ($options['help']) {
            fwrite(STDOUT, "Usage: php tests/Support/customer_identity_schema.php --manifest=NAME.manifest.json [--check | --apply --confirm-target=belbur_aqua_dev] [--evidence=NAME.schema-evidence.json]\nDefault check is READ ONLY. Evidence never authorizes imports or attests commit. Parent review and green validation are required before application.\n");

            return 0;
        }
        $mode = $options['apply'] ? 'apply' : 'check';
        // Set BEFORE environment/configuration loading or any connection. The DSN also
        // supplies these options, so .env/libpq defaults cannot weaken check mode.
        if (! putenv('PGOPTIONS=-c default_transaction_read_only=on -c lock_timeout=5000 -c statement_timeout=60000')) {
            throw new RuntimeException('Schema gate refused.');
        }
        $root = dirname(__DIR__, 2);
        require_once $root.'/vendor/autoload.php';
        require_once __DIR__.'/CustomerImportDatabaseFingerprint.php';
        $result = $gate->run($root, $options);
        fwrite(STDOUT, json_encode(['status' => $options['apply'] ? 'applied' : 'checked', 'mode' => $mode, ...$result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");

        return 0;
    } catch (Throwable) {
        fwrite(STDOUT, json_encode(['status' => 'refused', 'mode' => $mode, ...$gate->metadata], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");

        return 1;
    } finally {
        restore_error_handler();
        ob_end_clean();
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(customerIdentitySchemaMain(array_slice($argv, 1)));
}
