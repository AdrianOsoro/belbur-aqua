<?php

/**
 * PRIVATE subprocess protocol for customer_import_backup.py; never invoke directly.
 * Both standard input and standard output must be pipes. No providers are booted.
 * Configuration, APP_KEY and credentials are sent ONLY to the parent's private pipe.
 */

declare(strict_types=1);
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Env;

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '0');
error_reporting(0);
ob_start();

function backupReply(array $response): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $encoded = json_encode($response, JSON_THROW_ON_ERROR)."\n";
    for ($offset = 0, $length = strlen($encoded); $offset < $length;) {
        $written = fwrite(STDOUT, substr($encoded, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException;
        }
        $offset += $written;
    }
    fflush(STDOUT);
    ob_start();
}

function backupPipe($stream): bool
{
    $stat = fstat($stream);

    return $stat !== false && ($stat['mode'] & 0170000) === 0010000;
}

function backupRequest(): array
{
    $line = fgets(STDIN, 4097);
    if ($line === false || ! str_ends_with($line, "\n")) {
        throw new RuntimeException;
    }
    $request = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
    if (! is_array($request) || ($request['protocol'] ?? null) !== 'customer-import-backup/v1') {
        throw new RuntimeException;
    }

    return $request;
}

function backupInside(string $root, string $path): void
{
    if (! str_starts_with($path, $root.'/') || str_contains($path, "\0")) {
        throw new RuntimeException;
    }
    $current = $root;
    foreach (explode('/', substr($path, strlen($root) + 1)) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new RuntimeException;
        }
        $current .= '/'.$part;
        if (is_link($current)) {
            throw new RuntimeException;
        }
    }
}

function backupText(mixed $value, bool $empty = false): string
{
    if (! is_string($value) || (! $empty && $value === '') || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new RuntimeException;
    }

    return $value;
}

function backupIdentifier(string $value): string
{
    return '"'.str_replace('"', '""', $value).'"';
}

function backupIdentitySql(): string
{
    return <<<'SQL'
SELECT json_build_object(
    'database', current_database(),
    'database_oid', (SELECT oid::text FROM pg_database WHERE datname = current_database()),
    'session_user', session_user,
    'current_user', current_user,
    'server_address', host(inet_server_addr()),
    'server_port', inet_server_port(),
    'server_version_num', current_setting('server_version_num')::int,
    'system_identifier', (SELECT system_identifier::text FROM pg_control_system()),
    'data_directory', current_setting('data_directory'),
    'encoding', getdatabaseencoding(),
    'in_recovery', pg_is_in_recovery(),
    'transaction_read_only', current_setting('transaction_read_only'),
    'transaction_isolation', current_setting('transaction_isolation'),
    'listen_addresses', current_setting('listen_addresses'),
    'socket_directories', current_setting('unix_socket_directories')
)::text
SQL;
}

function backupTablesSql(): string
{
    return <<<'SQL'
SELECT coalesce(json_agg(json_build_object(
    'schema', n.nspname, 'table', c.relname, 'kind', c.relkind::text
) ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"), '[]'::json)::text
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
  AND c.relkind IN ('r', 'p', 'm', 'f')
SQL;
}

$pdo = null;

try {
    if (PHP_SAPI !== 'cli' || ! backupPipe(STDIN) || ! backupPipe(STDOUT) || $argc !== 1) {
        throw new RuntimeException;
    }
    $request = backupRequest();
    if (($request['action'] ?? null) === 'probe') {
        backupReply(['ok' => true, 'extensions' => get_loaded_extensions(), 'extension_dir' => ini_get('extension_dir')]);
        exit(0);
    }
    if (($request['action'] ?? null) !== 'snapshot') {
        throw new RuntimeException;
    }
    $timeout = $request['timeout_seconds'] ?? null;
    $statementTimeout = $request['statement_timeout_ms'] ?? null;
    if (! is_int($timeout) || $timeout < 1 || $timeout > 86400
        || ! is_int($statementTimeout) || $statementTimeout < 1000 || $statementTimeout > 86400000) {
        throw new RuntimeException;
    }
    $root = dirname(__DIR__, 2);
    require $root.'/vendor/autoload.php';

    // Deliberately NOT bootstrap/app.php, Artisan, a kernel, RegisterProviders or BootProviders.
    $app = new Application($root);
    backupInside($root, $app->getCachedConfigPath());
    backupInside($root, $root.'/.env');
    $initialEnv = Env::get('APP_ENV');
    if ($initialEnv !== null) {
        if ($initialEnv !== 'local') {
            throw new RuntimeException;
        }
        backupInside($root, $root.'/.env.local');
    }
    (new LoadEnvironmentVariables)->bootstrap($app);
    backupInside($root, $app->environmentFilePath());
    backupInside($root, $app->getCachedConfigPath());
    backupInside($root, $app->configPath());
    $rawEnv = Env::get('APP_ENV');
    if ($rawEnv !== null && $rawEnv !== 'local') {
        throw new RuntimeException;
    }
    (new LoadConfiguration)->bootstrap($app);
    $config = $app['config'];
    if ($app->isBooted() || $app->environment() !== 'local' || $config->get('app.env') !== 'local'
        || $config->get('database.default') !== 'pgsql') {
        throw new RuntimeException;
    }
    foreach (['DB_URL', 'DATABASE_URL'] as $name) {
        if (! in_array(Env::get($name), [null, ''], true)) {
            throw new RuntimeException;
        }
    }
    $connection = $config->get('database.connections.pgsql');
    $allowed = ['driver', 'url', 'host', 'port', 'database', 'username', 'password', 'charset',
        'prefix', 'prefix_indexes', 'search_path', 'sslmode'];
    if (! is_array($connection) || array_diff(array_keys($connection), $allowed) !== []
        || ($connection['driver'] ?? null) !== 'pgsql'
        || ($connection['database'] ?? null) !== 'belbur_aqua_dev'
        || ! in_array($connection['url'] ?? null, [null, ''], true)
        || ($connection['prefix'] ?? '') !== '') {
        // Unknown options, read/write replicas, multi-host routing and PDO options fail closed.
        throw new RuntimeException;
    }
    $host = backupText($connection['host'] ?? null);
    if (! in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
        throw new RuntimeException;
    }
    // Never resolve localhost using DNS or a libpq service/socket fallback.
    $host = $host === 'localhost' ? '127.0.0.1' : $host;
    $port = $connection['port'] ?? null;
    if ((! is_int($port) && ! is_string($port)) || ! ctype_digit((string) $port)
        || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException;
    }
    $username = backupText($connection['username'] ?? null);
    $password = $connection['password'] ?? '';
    if (! is_string($password) || str_contains($password, "\0")) {
        throw new RuntimeException;
    }
    $sslmode = $connection['sslmode'] ?? 'prefer';
    if (! in_array($sslmode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)
        || ! in_array(strtolower((string) ($connection['charset'] ?? 'utf8')), ['utf8', 'utf-8'], true)) {
        throw new RuntimeException;
    }
    $key = backupText($config->get('app.key'));
    $rawKey = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
    if (! is_string($rawKey) || strlen($rawKey) !== 32) {
        throw new RuntimeException;
    }

    $options = '-c default_transaction_read_only=on -c statement_timeout='.$statementTimeout
        .' -c lock_timeout=5000 -c idle_in_transaction_session_timeout='.(($timeout + 30) * 1000)
        .' -c timezone=UTC -c search_path=pg_catalog -c application_name=customer_import_backup';
    $dsn = 'pgsql:host='.$host.';port='.(int) $port.';dbname=belbur_aqua_dev;sslmode='.$sslmode
        .";connect_timeout=5;options='".$options."'";
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $pdo->exec("SET LOCAL row_security = off; SET LOCAL TIME ZONE 'UTC'");
    $identity = json_decode($pdo->query(backupIdentitySql())->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
    if ($identity['database'] !== 'belbur_aqua_dev' || $identity['session_user'] !== $username
        || $identity['current_user'] !== $username || $identity['server_address'] !== $host
        || $identity['server_port'] !== (int) $port || $identity['in_recovery'] !== false
        || $identity['transaction_read_only'] !== 'on'
        || $identity['transaction_isolation'] !== 'repeatable read' || $identity['encoding'] !== 'UTF8'
        || intdiv($identity['server_version_num'], 10000) !== 18) {
        throw new RuntimeException;
    }
    $unsafe = $pdo->query(<<<'SQL'
SELECT EXISTS (SELECT 1 FROM pg_foreign_server)
    OR EXISTS (SELECT 1 FROM pg_subscription)
    OR EXISTS (SELECT 1 FROM pg_database d JOIN pg_tablespace t ON t.oid = d.dattablespace
               WHERE d.datname = current_database() AND t.spcname <> 'pg_default')
    OR EXISTS (SELECT 1 FROM pg_class WHERE reltablespace <> 0
               AND relnamespace IN (SELECT oid FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'))
    OR EXISTS (SELECT 1 FROM pg_extension WHERE extname NOT IN
               ('plpgsql', 'pgcrypto', 'uuid-ossp', 'citext', 'hstore', 'btree_gist', 'btree_gin',
                'pg_trgm', 'unaccent', 'intarray', 'ltree'))
SQL)->fetchColumn();
    if ($unsafe === true || $unsafe === 't' || $unsafe === '1' || $unsafe === 1) {
        throw new RuntimeException;
    }
    $tables = json_decode($pdo->query(backupTablesSql())->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    foreach ($tables as $table) {
        if ($table['kind'] === 'f') {
            throw new RuntimeException;
        }
        // Retain ACCESS SHARE locks until rollback, preventing concurrent DROP/ALTER of inventoried relations.
        $pdo->query('SELECT 1 FROM ONLY '.backupIdentifier($table['schema']).'.'
            .backupIdentifier($table['table']).' LIMIT 0')->closeCursor();
    }
    $database = json_decode($pdo->query(<<<'SQL'
SELECT json_build_object('owner', pg_get_userbyid(d.datdba), 'encoding', pg_encoding_to_char(d.encoding),
    'collate', d.datcollate, 'ctype', d.datctype, 'locale_provider', d.datlocprovider::text,
    'locale', to_jsonb(d)->>'datlocale')::text
FROM pg_database d WHERE d.datname = current_database()
SQL)->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
    $roles = $pdo->query("SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_' ORDER BY rolname COLLATE \"C\"")->fetchAll(PDO::FETCH_COLUMN);
    $snapshot = $pdo->query('SELECT pg_export_snapshot()')->fetchColumn();
    backupReply([
        'ok' => true,
        'config' => ['app_env' => 'local', 'driver' => 'pgsql', 'database' => 'belbur_aqua_dev',
            'host' => $host, 'port' => (int) $port, 'username' => $username, 'password' => $password,
            'sslmode' => $sslmode, 'app_key' => $key, 'configuration_cached' => $app->configurationIsCached()],
        'identity' => $identity, 'database' => $database, 'tables' => $tables, 'roles' => $roles,
        'snapshot' => $snapshot,
    ]);
    // Pipe EOF (including parent death) rolls back; the parent bounds this entire subprocess lifetime.
    $finish = backupRequest();
    if (($finish['action'] ?? null) !== 'finish') {
        throw new RuntimeException;
    }
    $pdo->exec('ROLLBACK');
    $pdo = null;
    backupReply(['ok' => true, 'closed' => true]);
    exit(0);
} catch (Throwable $error) {
    // Never emit exception messages, SQL, DSNs, configuration, row data or traces.
    if ($pdo instanceof PDO) {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
            // Disconnect also releases a read-only transaction and its exported snapshot.
        }
        $pdo = null;
    }
    if (backupPipe(STDOUT)) {
        try {
            backupReply(['ok' => false, 'error_class' => get_class($error)]);
        } catch (Throwable) {
        }
    }
    exit(1);
}
