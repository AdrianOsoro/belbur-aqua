<?php

namespace Tests\Benchmarks;

use App\Services\AccountService;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AccountLedgerPerformanceQueries;
use Tests\Support\AccountSnapshotDatabase;
use Tests\Support\AccountSnapshotFixture;

/** Run only after the parent schedules exclusive access to the existing test schema. */
final class AccountLedgerPerformance
{
    public static function run(array $options): array
    {
        $months = array_map(fn ($value) => self::positive($value, 12000), explode(',', (string) ($options['months'] ?? '24,240,1200')));
        $connections = self::positive($options['connections'] ?? '3', 10);
        $payments = self::positive($options['payments'] ?? '6', 50);
        $iterations = self::positive($options['iterations'] ?? '7', 30);
        $perPage = self::positive($options['per-page'] ?? '50', 500);
        if ($payments < $connections) {
            throw new RuntimeException('--payments must be at least --connections.');
        }
        AccountSnapshotDatabase::boot(AccountSnapshotDatabase::configuration(), 120);
        $service = app(AccountService::class);
        $metadata = DB::selectOne("SELECT version() AS version, current_database() AS database,
            current_setting('transaction_isolation') AS isolation, current_setting('TimeZone') AS timezone,
            current_setting('work_mem') AS work_mem, current_setting('jit') AS jit,
            current_setting('max_parallel_workers_per_gather') AS parallel_workers");
        $report = [
            'status' => 'measured', 'generated_at' => gmdate('c'),
            'php' => PHP_VERSION, 'database' => (array) $metadata,
            'options' => compact('months', 'connections', 'payments', 'iterations', 'perPage'),
            'notes' => [
                'Existing schema only; UUID-owned fixtures are committed, then deleted in finally. No migrations, truncation, checkpoints or durable cache.',
                'Warm-cache, serial, rotated variant order. Fixture creation, oracle checks, cleanup and EXPLAIN excluded from timed samples.',
                'Query logging overhead included. Client peak memory is not database memory; inspect sort and temporary-block metrics.',
                'Legacy count and data are intentionally separate statements. Fixtures are isolated; concurrency is covered by AccountSnapshotConcurrencyTest.',
                'A read committed statement is consistent by itself; separate page requests do not promise one shared historical snapshot.',
            ],
            'indexes' => DB::select("SELECT tablename, indexname, indexdef FROM pg_indexes WHERE schemaname = 'public'
                AND tablename IN ('bills', 'payments', 'account_adjustments', 'connections', 'payment_allocations') ORDER BY tablename, indexname"),
            'datasets' => [],
        ];
        foreach ($months as $monthCount) {
            $fixture = AccountSnapshotFixture::create();
            try {
                $history = $fixture->history($monthCount, $connections, $payments);
                $customer = $fixture->customer;
                $oracle = $fixture->expectedLedger($customer);
                $total = count($oracle);
                $last = max(1, (int) ceil($total / $perPage));
                $dataset = [
                    'months' => $monthCount,
                    'rows' => ['connections' => $connections, 'bills' => count($history['bills']),
                        'payments' => count($history['payments']), 'adjustments' => count($history['adjustments']),
                        'allocations' => count($history['bills']), 'ledger' => $total],
                    'pages' => [],
                ];
                foreach (['connections', 'bills', 'payments', 'account_adjustments', 'payment_allocations'] as $table) {
                    $dataset['global_table_rows'][$table] = DB::table($table)->count();
                }
                $dataset['statistics_estimates'] = DB::select("SELECT relname, reltuples AS estimated_rows FROM pg_class
                    WHERE relnamespace = 'public'::regnamespace
                    AND relname IN ('connections', 'bills', 'payments', 'account_adjustments', 'payment_allocations') ORDER BY relname");
                $positions = ['first' => 1, 'middle' => max(1, (int) ceil($last / 2)), 'last' => $last, 'out_of_range' => $last + 1];
                foreach ($positions as $position => $page) {
                    $expected = ['total' => $total, 'rows' => array_slice($oracle, ($page - 1) * $perPage, $perPage)];
                    $variants = self::variants($service, $customer, $page, $perPage);
                    $dataset['pages'][$position] = ['page' => $page, 'offset' => ($page - 1) * $perPage,
                        'results' => self::compare($variants, $expected, $iterations, isset($options['include-plans']))];
                }
                $summary = $service->summary($customer);
                $balance = $summary['account_balance'];
                self::parity($oracle[array_key_last($oracle)]['balance'], $balance, 'summary versus independent closing balance');
                $dataset['totals'] = [
                    'summary' => self::compare(['single_snapshot' => fn () => $service->summary($customer)], $summary, $iterations, isset($options['include-plans'])),
                    'balance' => self::compare(['single_snapshot' => fn () => $service->accountBalance($customer)], $balance, $iterations, isset($options['include-plans'])),
                    'batch' => self::compare(['single_snapshot' => fn () => $service->accountBalances([$customer->id, $customer->id, -1])->all()],
                        [$customer->id => $balance, -1 => '0.00'], $iterations, isset($options['include-plans'])),
                ];
                // Correct long-past records, then recheck every variant without reusing balances.
                DB::transaction(function () use ($fixture, $history, $customer): void {
                    DB::table('bills')->where('id', $history['bills'][0])->update(['total_charges' => '17.03', 'status' => 'VOID']);
                    DB::table('payments')->where('id', $history['payments'][array_key_last($history['payments'])])
                        ->update(['amount' => '50000.07', 'paid_at' => '1988-01-01 10:00:00']);
                    $fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.01', '1987-01-01', '2030-01-01 10:00:00');
                });
                $oracle = $fixture->expectedLedger($customer);
                foreach ($positions as $page) {
                    $expected = ['total' => count($oracle), 'rows' => array_slice($oracle, ($page - 1) * $perPage, $perPage)];
                    foreach (self::variants($service, $customer, $page, $perPage) as $name => $callback) {
                        self::parity($expected, $callback(), $name.' after historical correction');
                    }
                }
                $closing = $oracle[array_key_last($oracle)]['balance'];
                self::parity($closing, $service->summary($customer)['account_balance'], 'corrected summary balance');
                self::parity($closing, $service->accountBalance($customer), 'corrected single balance');
                self::parity([$customer->id => $closing, -1 => '0.00'],
                    $service->accountBalances([$customer->id, $customer->id, -1])->all(), 'corrected batch balances');
                $dataset['historical_correction_parity'] = 'passed';
                $report['datasets'][] = $dataset;
                fwrite(STDERR, 'Completed history='.$monthCount.' months, ledger='.$total." rows\n");
            } finally {
                $fixture->cleanup();
            }
        }

        return $report;
    }

    private static function variants(AccountService $service, $customer, int $page, int $perPage): array
    {
        return [
            'legacy_count_window' => fn () => AccountLedgerPerformanceQueries::legacy($service, $customer, $page, $perPage),
            'production_snapshot_window' => fn () => AccountLedgerPerformanceQueries::production($service, $customer, $page, $perPage),
            'count_window' => fn () => AccountLedgerPerformanceQueries::windowCount($service, $customer, $page, $perPage),
            'opening_plus_page' => fn () => AccountLedgerPerformanceQueries::openingPage($service, $customer, $page, $perPage),
        ];
    }

    private static function compare(array $variants, mixed $expected, int $iterations, bool $includePlans): array
    {
        foreach ($variants as $name => $callback) {
            self::parity($expected, $callback(), $name.' warm-up');
        }
        $samples = $sql = [];
        $names = array_keys($variants);
        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            for ($i = 0; $i < count($names); $i++) {
                $name = $names[($i + $iteration) % count($names)];
                [$result, $metrics, $queries] = self::sample($variants[$name]);
                self::parity($expected, $result, $name);
                $samples[$name][] = $metrics;
                $sql[$name] = $queries;
            }
        }
        $results = [];
        foreach ($names as $name) {
            $observations = $samples[$name];
            $results[$name] = [
                'parity' => 'passed', 'iterations' => $iterations,
                'query_counts' => array_values(array_unique(array_column($observations, 'query_count'))),
                'median_wall_ms' => self::percentile(array_column($observations, 'wall_ms'), 0.5),
                'p95_wall_ms' => self::percentile(array_column($observations, 'wall_ms'), 0.95),
                'median_sql_ms' => self::percentile(array_column($observations, 'sql_ms'), 0.5),
                'max_peak_php_bytes' => max(array_column($observations, 'peak_php_bytes')),
                'samples' => $observations,
                'statements' => [],
            ];
            foreach ($sql[$name] as $query) {
                $planRow = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$query['query'], $query['bindings']);
                $plan = json_decode($planRow->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0];
                $statement = [
                    'sql' => $query['query'], 'bindings' => $query['bindings'],
                    'planning_ms' => $plan['Planning Time'], 'execution_ms' => $plan['Execution Time'],
                    'root_shared_hit_blocks' => $plan['Plan']['Shared Hit Blocks'] ?? 0,
                    'root_shared_read_blocks' => $plan['Plan']['Shared Read Blocks'] ?? 0,
                    'root_temp_read_blocks' => $plan['Plan']['Temp Read Blocks'] ?? 0,
                    'root_temp_written_blocks' => $plan['Plan']['Temp Written Blocks'] ?? 0,
                    'nodes' => self::nodes($plan['Plan']),
                ];
                if ($includePlans) {
                    $statement['plan'] = $plan;
                }
                $results[$name]['statements'][] = $statement;
            }
        }

        return $results;
    }

    private static function sample(callable $callback): array
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = hrtime(true);
        try {
            $result = $callback();
            $elapsed = (hrtime(true) - $start) / 1e6;
            $peak = max(0, memory_get_peak_usage() - $memory);
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        return [$result, ['wall_ms' => $elapsed, 'sql_ms' => array_sum(array_column($queries, 'time')),
            'query_count' => count($queries), 'peak_php_bytes' => $peak], $queries];
    }

    private static function nodes(array $node, int $depth = 0): array
    {
        $fields = ['Node Type', 'Relation Name', 'Index Name', 'Actual Rows', 'Actual Loops', 'Plan Rows',
            'Actual Total Time', 'Rows Removed by Filter', 'Rows Removed by Join Filter',
            'Sort Method', 'Sort Space Used', 'Sort Space Type', 'Temp Read Blocks', 'Temp Written Blocks'];
        $rows = [['depth' => $depth] + array_intersect_key($node, array_flip($fields))];
        foreach ($node['Plans'] ?? [] as $child) {
            array_push($rows, ...self::nodes($child, $depth + 1));
        }

        return $rows;
    }

    private static function percentile(array $values, float $quantile): float
    {
        sort($values, SORT_NUMERIC);

        return (float) $values[max(0, (int) ceil(count($values) * $quantile) - 1)];
    }

    private static function parity(mixed $expected, mixed $actual, string $description): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException('Exact-decimal/count/order/running-balance parity failed: '.$description);
        }
    }

    private static function positive(mixed $value, int $maximum): int
    {
        if (! ctype_digit((string) $value) || (int) $value < 1 || (int) $value > $maximum) {
            throw new RuntimeException('Expected an integer between 1 and '.$maximum.'.');
        }

        return (int) $value;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    try {
        $options = getopt('', ['months:', 'connections:', 'payments:', 'iterations:', 'per-page:', 'include-plans', 'help']);
        if (isset($options['help'])) {
            echo "Scheduled PostgreSQL benchmark: --months=24,240,1200 --connections=3 --payments=6 --iterations=7 --per-page=50 [--include-plans]\n";
            exit(0);
        }
        echo json_encode(AccountLedgerPerformance::run($options), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
    } catch (\Throwable $exception) {
        fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
        exit(1);
    }
}
