<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CustomerIdentitySchema;
use Tests\Support\CustomerImportDatabaseFingerprint as Fingerprint;
use Tests\TestCase;

require_once __DIR__.'/../Support/customer_identity_schema.php';

/** No RefreshDatabase, fixtures, schema creation, migrations, resets or application writes. */
final class CustomerImportDatabaseFingerprintTest extends TestCase
{
    private const JSON_NULL = <<<'JSON'
{"a": null, "n": 1, "text": "synthetic \"quote\" \\ slash / tab\t line\n return\r back\b form\f unit\u0001 snow 雪 💧"}
JSON;

    private const JSON_FALSE = <<<'JSON'
{"a": false, "n": 2, "text": "\\N literal . end"}
JSON;

    // Independent literal COPY text oracle: every existing JSON escape gains ONE
    // backslash; Unicode/slashes/quotes stay byte-identical, and only framing adds LF.
    private const COPY_NULL = <<<'COPY'
{"a": null, "n": 1, "text": "synthetic \\"quote\\" \\\\ slash / tab\\t line\\n return\\r back\\b form\\f unit\\u0001 snow 雪 💧"}
COPY;

    private const COPY_FALSE = <<<'COPY'
{"a": false, "n": 2, "text": "\\\\N literal . end"}
COPY;

    public function test_copy_framing_preserves_exact_jsonb_bytes_duplicates_and_one_lf_per_row(): void
    {
        $expected = self::COPY_FALSE."\n".self::COPY_NULL."\n".self::COPY_NULL."\n";
        self::assertSame(self::COPY_NULL."\n", Fingerprint::copyTextRow(self::JSON_NULL));
        self::assertSame(self::COPY_FALSE."\n", Fingerprint::copyTextRow(self::JSON_FALSE));
        $rows = (static function (): iterable {
            yield self::JSON_FALSE;
            yield self::JSON_NULL;
            yield self::JSON_NULL;
        })();
        self::assertSame(['rows' => 3, 'sha256' => hash('sha256', $expected)], Fingerprint::jsonRows($rows));
        self::assertSame(3, substr_count($expected, "\n"));
        self::assertNotSame(hash('sha256', self::JSON_NULL."\n"), Fingerprint::jsonRows([self::JSON_NULL])['sha256']);
        self::assertNotSame(Fingerprint::jsonRows([self::JSON_NULL]), Fingerprint::jsonRows([self::JSON_NULL, self::JSON_NULL]));
        self::assertSame(['rows' => 0, 'sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855'], Fingerprint::jsonRows([]));
    }

    public function test_copy_control_characters_are_escaped_simultaneously_not_recursively(): void
    {
        self::assertSame('\\\\\\b\\f\\n\\r\\t\\v'."\n", Fingerprint::copyTextRow("\\\x08\x0c\n\r\t\x0b"));
        $this->expectException(RuntimeException::class);
        Fingerprint::copyTextRow("synthetic\0invalid");
    }

    public function test_physical_table_sql_uses_only_jsonb_c_order_and_quoted_identifiers(): void
    {
        self::assertSame('SELECT to_jsonb(r.*)::text FROM ONLY "public"."synthetic" AS r ORDER BY (to_jsonb(r.*)::text) COLLATE "C"',
            Fingerprint::tableSelect('public', 'synthetic'));
        self::assertSame('"synthetic""; SELECT 1; --"', Fingerprint::identifier('synthetic"; SELECT 1; --'));
        $this->expectException(RuntimeException::class);
        Fingerprint::identifier("synthetic\ninvalid");
    }

    public function test_same_count_but_changed_source_bytes_cannot_match_a_signed_backup(): void
    {
        $signed = CustomerIdentitySchema::manifestTables($this->verifiedTables());
        $actual = array_map(static fn (array $table): array => ['rows' => $table['rows'], 'sha256' => $table['sha256']], $signed);
        CustomerIdentitySchema::assertSignedFingerprints($signed, $actual);
        $actual["public\0customers"]['sha256'] = str_repeat('a', 64);
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::assertSignedFingerprints($signed, $actual);
    }

    public function test_only_migration_history_may_change_and_an_unrelated_same_count_change_requires_rollback(): void
    {
        $before = ["public\0customers" => ['rows' => 512, 'sha256' => str_repeat('a', 64)],
            "public\0migrations" => ['rows' => 20, 'sha256' => str_repeat('b', 64)]];
        self::assertSame(0, CustomerIdentitySchema::changedOriginalTables($before, $before, false));
        $after = $before;
        $after["public\0migrations"] = ['rows' => 22, 'sha256' => str_repeat('c', 64)];
        self::assertSame(1, CustomerIdentitySchema::changedOriginalTables($before, $after, true));
        $after["public\0customers"]['sha256'] = str_repeat('d', 64);
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::changedOriginalTables($before, $after, true);
    }

    public function test_cli_is_read_only_by_default_and_apply_needs_an_exact_explicit_confirmation(): void
    {
        self::assertSame(['apply' => false, 'manifest' => 'synthetic.manifest.json', 'evidence' => null, 'help' => false],
            CustomerIdentitySchema::options(['--manifest=synthetic.manifest.json']));
        self::assertFalse(CustomerIdentitySchema::options(['--check', '--manifest=synthetic.manifest.json'])['apply']);
        self::assertTrue(CustomerIdentitySchema::options(['--manifest=synthetic.manifest.json', '--apply', '--confirm-target=belbur_aqua_dev'])['apply']);
        self::assertSame('synthetic.schema-evidence.json', CustomerIdentitySchema::options([
            '--manifest=synthetic.manifest.json', '--evidence=synthetic.schema-evidence.json',
        ])['evidence']);
    }

    #[DataProvider('unsafeArguments')]
    public function test_cli_rejects_ambiguous_targets_unknown_flags_paths_and_missing_backup(array $arguments): void
    {
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::options($arguments);
    }

    public static function unsafeArguments(): iterable
    {
        yield 'no backup' => [[]];
        foreach ([['--apply'], ['--confirm-target=belbur_aqua_dev'], ['--apply', '--confirm-target=belbur_aqua_test'],
            ['--apply', '--confirm-target=belbur_aqua_dev', '--check'], ['--apply=true'], ['--path=database/migrations'],
            ['--seed'], ['--fresh'], ['--force'], ['--help'], ['--manifest=another.manifest.json'],
            ['--evidence=../synthetic.schema-evidence.json'], ['--evidence=synthetic.json']] as $flags) {
            yield implode(' ', $flags) => [['--manifest=synthetic.manifest.json', ...$flags]];
        }
        yield 'path traversal' => [['--manifest=../synthetic.manifest.json']];
        yield 'absolute path' => [['--manifest=/synthetic.manifest.json']];
        yield 'split argument' => [['--manifest', 'synthetic.manifest.json']];
        yield 'duplicate apply' => [['--manifest=synthetic.manifest.json', '--apply', '--apply', '--confirm-target=belbur_aqua_dev']];
    }

    public function test_manifest_policy_requires_exact_format_and_36_distinct_tables_and_the_signed_source_counts(): void
    {
        self::assertCount(36, CustomerIdentitySchema::manifestTables($this->verifiedTables()));
    }

    #[DataProvider('invalidInventory')]
    public function test_manifest_policy_rejects_unsupported_or_stale_inventory(string $change): void
    {
        $verified = $this->verifiedTables();
        switch ($change) {
            case 'format': $verified['payload']['table_hash_format'] = 'json';
                break;
            case 'missing': array_pop($verified['payload']['tables']);
                break;
            case 'extra': $verified['payload']['tables'][] = $verified['payload']['tables'][0];
                break;
            case 'duplicate': $verified['payload']['tables'][35] = $verified['payload']['tables'][34];
                break;
            case 'customers': $verified['payload']['tables'][0]['rows'] = 511;
                break;
            case 'bindings': $verified['payload']['tables'][2]['rows'] = 1;
                break;
            case 'plans': $verified['payload']['tables'][3]['rows'] = 1;
                break;
            case 'events': $verified['payload']['tables'][5]['rows'] = 1;
                break;
            case 'bad hash': $verified['payload']['tables'][0]['sha256'] = str_repeat('z', 64);
                break;
            case 'foreign': $verified['payload']['tables'][0]['kind'] = 'f';
                break;
            case 'missing history': $verified['payload']['tables'][1]['table'] = 'synthetic_other';
                break;
            case 'authority already exists': $verified['payload']['tables'][35]['table'] = 'customer_identity_permits';
                break;
        }
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::manifestTables($verified);
    }

    public static function invalidInventory(): iterable
    {
        foreach (['format', 'missing', 'extra', 'duplicate', 'customers', 'bindings', 'plans', 'events',
            'bad hash', 'foreign', 'missing history', 'authority already exists'] as $change) {
            yield $change => [$change];
        }
    }

    public function test_full_target_matches_but_backup_transaction_readonly_state_is_not_the_live_write_state(): void
    {
        $actual = $this->target();
        $signed = [...$actual, 'transaction_read_only' => 'on', 'transaction_isolation' => 'repeatable read'];
        self::assertTrue(CustomerIdentitySchema::sameTarget($actual, $signed));
        self::assertFalse(CustomerIdentitySchema::sameTarget($actual, array_diff_key($signed, ['system_identifier' => true])));
    }

    #[DataProvider('targetFields')]
    public function test_every_backup_target_field_is_bound_exactly_including_role_oid_cluster_and_directory(string $field): void
    {
        $actual = $this->target();
        $signed = $actual;
        $signed[$field] = is_string($signed[$field]) ? $signed[$field].'-different' : (is_int($signed[$field]) ? (string) $signed[$field] : true);
        self::assertFalse(CustomerIdentitySchema::sameTarget($actual, $signed));
    }

    public static function targetFields(): iterable
    {
        foreach (['database', 'database_oid', 'session_user', 'current_user', 'server_address', 'server_port',
            'server_version_num', 'system_identifier', 'data_directory', 'encoding', 'in_recovery'] as $field) {
            yield $field => [$field];
        }
    }

    public function test_only_the_two_fixed_migrations_may_be_pending_and_both_prerequisites_must_have_run(): void
    {
        $ran = $this->prerequisites();
        $available = [...$ran, ...CustomerIdentitySchema::ALLOWED];
        self::assertSame(CustomerIdentitySchema::ALLOWED, CustomerIdentitySchema::pending($ran, $available));
        self::assertSame([], CustomerIdentitySchema::pending($available, $available));
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::pending($ran, [...$available, '2026_10_21_000000_synthetic_unknown']);
    }

    public function test_a_prerequisite_cannot_be_replaced_by_a_pending_earlier_import_migration(): void
    {
        $ran = $this->prerequisites();
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::pending([$ran[0]], [...$ran, ...CustomerIdentitySchema::ALLOWED]);
    }

    public function test_history_preserves_exact_original_rows_and_allows_exactly_the_pending_batch(): void
    {
        $before = [1 => '{"id": 1, "batch": 3, "migration": "synthetic_previous"}'];
        $after = $before;
        foreach (CustomerIdentitySchema::ALLOWED as $index => $migration) {
            $after[$index + 2] = json_encode(['id' => $index + 2, 'batch' => 4, 'migration' => $migration], JSON_THROW_ON_ERROR);
        }
        CustomerIdentitySchema::assertHistory($before, $after, CustomerIdentitySchema::ALLOWED);
        self::assertCount(3, $after);
        $after[1] = '{"id": 1, "batch": 2, "migration": "synthetic_previous"}';
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::assertHistory($before, $after, CustomerIdentitySchema::ALLOWED);
    }

    #[DataProvider('invalidHistory')]
    public function test_changed_counts_alone_cannot_bless_missing_or_unexpected_migration_history(string $change): void
    {
        $before = [1 => '{"id": 1, "batch": 1, "migration": "synthetic_previous"}'];
        $after = $before;
        $after[2] = json_encode(['id' => 2, 'batch' => $change === 'wrong batch' ? 3 : 2,
            'migration' => $change === 'unknown addition' ? 'synthetic_unknown' : CustomerIdentitySchema::ALLOWED[0]], JSON_THROW_ON_ERROR);
        if ($change === 'missing previous') {
            unset($after[1]);
        }
        $this->expectException(RuntimeException::class);
        CustomerIdentitySchema::assertHistory($before, $after, [CustomerIdentitySchema::ALLOWED[0]]);
    }

    public static function invalidHistory(): iterable
    {
        foreach (['wrong batch', 'unknown addition', 'missing previous'] as $change) {
            yield $change => [$change];
        }
    }

    public function test_streamed_select_matches_native_copy_for_synthetic_escapes_empty_rows_and_multiple_fetch_batches(): void
    {
        // Guard configuration BEFORE obtaining a PDO, then verify the actual writer.
        self::assertTrue(app()->environment('testing'));
        self::assertSame('testing', config('app.env'));
        self::assertSame('pgsql', config('database.default'));
        self::assertSame('pgsql', config('database.connections.pgsql.driver'));
        self::assertSame('belbur_aqua_test', config('database.connections.pgsql.database'));
        self::assertContains(config('database.connections.pgsql.host'), ['127.0.0.1', '::1']);
        self::assertContains(config('database.connections.pgsql.url'), [null, '']);
        self::assertNull(config('database.connections.pgsql.read'));
        self::assertNull(config('database.connections.pgsql.write'));
        $connection = DB::connection();
        self::assertSame(0, $connection->transactionLevel());
        $pdo = $connection->getPdo();
        self::assertSame('pgsql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $connection->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $identity = $pdo->query('SELECT current_database() AS database, current_user AS username, session_user AS session_username, host(inet_server_addr()) AS address, inet_server_port() AS port')->fetch(PDO::FETCH_ASSOC);
            self::assertSame('belbur_aqua_test', $identity['database']);
            self::assertSame($connection->getConfig('username'), $identity['username']);
            self::assertSame($connection->getConfig('username'), $identity['session_username']);
            // Docker's published client endpoint differs from its server-side address/port.
            // This read-only COPY test is not the local import authorization gate.
            self::assertIsString($identity['address']);
            self::assertNotFalse(filter_var($identity['address'], FILTER_VALIDATE_IP));
            self::assertGreaterThan(0, (int) $identity['port']);
            self::assertLessThanOrEqual(65535, (int) $identity['port']);
            $pdo->exec("SET LOCAL TIME ZONE 'Africa/Nairobi'");
            Fingerprint::configure($pdo);
            self::assertSame('UTC', $pdo->query("SELECT current_setting('TimeZone')")->fetchColumn());
            self::assertSame('on', $pdo->query("SELECT current_setting('transaction_read_only')")->fetchColumn());
            $input = '['.self::JSON_NULL.','.self::JSON_FALSE.','.self::JSON_NULL.']';
            $select = 'SELECT to_jsonb(r.*)::text FROM jsonb_to_recordset('.$pdo->quote($input)
                .'::jsonb) AS r(a jsonb, n integer, text text) ORDER BY (to_jsonb(r.*)::text) COLLATE "C"';
            $expected = self::COPY_FALSE."\n".self::COPY_NULL."\n".self::COPY_NULL."\n";
            self::assertSame(['rows' => 3, 'sha256' => hash('sha256', $expected)], Fingerprint::select($pdo, $select));
            $nativeCopy = static function (string $query) use ($pdo): array {
                $rows = $pdo->pgsqlCopyToArray('('.$query.')');
                self::assertIsArray($rows);

                // Accommodate PDO versions that strip the COPY row terminator.
                return array_map(static fn (string $row): string => str_ends_with($row, "\n") ? $row : $row."\n", $rows);
            };
            self::assertSame($expected, implode('', $nativeCopy($select)));
            foreach (['SELECT to_jsonb(r.*)::text FROM (SELECT 1 AS n WHERE false) AS r',
                'SELECT to_jsonb(r.*)::text FROM (SELECT n, chr(92) || chr(78) AS text FROM generate_series(1, 270) AS s(n)) AS r ORDER BY (to_jsonb(r.*)::text) COLLATE "C"'] as $query) {
                $copy = $nativeCopy($query);
                self::assertSame(['rows' => count($copy), 'sha256' => hash('sha256', implode('', $copy))], Fingerprint::select($pdo, $query));
            }
            self::assertSame(1, $connection->transactionLevel());
        } finally {
            $connection->rollBack();
        }
        self::assertFalse($pdo->inTransaction());
    }

    private function verifiedTables(): array
    {
        $tables = [];
        $required = ['customers', 'migrations', 'customer_identity_bindings', 'customer_import_runs', 'customer_import_run_items', 'customer_import_events'];
        for ($index = 0; $index < 36; $index++) {
            $tables[] = ['schema' => 'public', 'table' => $required[$index] ?? 'synthetic_table_'.$index,
                'kind' => 'r', 'rows' => $index === 0 ? 512 : 0, 'sha256' => hash('sha256', '')];
        }

        return ['payload' => ['table_hash_format' => Fingerprint::FORMAT, 'tables' => $tables]];
    }

    private function target(): array
    {
        return ['database' => 'belbur_aqua_dev', 'database_oid' => '12345', 'session_user' => 'synthetic_role',
            'current_user' => 'synthetic_role', 'server_address' => '127.0.0.1', 'server_port' => 5432,
            'server_version_num' => 180001, 'system_identifier' => '1234567890123456789',
            'data_directory' => '/synthetic/pgdata', 'encoding' => 'UTF8', 'in_recovery' => false];
    }

    private function prerequisites(): array
    {
        return ['2026_10_19_000000_create_customer_import_previews', '2026_10_19_000001_create_customer_identity_plans'];
    }
}
