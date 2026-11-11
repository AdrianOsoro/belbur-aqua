<?php

namespace Tests\Unit;

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Services\DataHealthService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use stdClass;
use Tests\TestCase;

require_once __DIR__.'/automatic-credit-worker.php';

/** Existing-schema integration tests: no RefreshDatabase, migrations, or shared fixtures. */
class AutomaticCreditPostgresTest extends TestCase
{
    private array $connection;

    protected function setUp(): void
    {
        $env = fn (string $name) => $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($env('DB_CONNECTION') !== 'pgsql' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires PostgreSQL and pdo_pgsql.');
        }
        // Validate before bootstrapping Laravel; never inherit .env or cached DB configuration.
        self::assertSame('testing', $env('APP_ENV'));
        self::assertSame('belbur_aqua_test', $env('DB_DATABASE'), 'Only the explicit test DB is allowed.');
        self::assertEmpty($env('DB_URL'), 'DB_URL must not override the test database.');
        self::assertNotEmpty($env('DB_HOST'));
        self::assertNotEmpty($env('DB_PORT'));
        self::assertNotEmpty($env('DB_USERNAME'));
        $this->connection = [
            'driver' => 'pgsql', 'url' => null, 'host' => $env('DB_HOST'),
            'port' => $env('DB_PORT'), 'database' => 'belbur_aqua_test',
            'username' => $env('DB_USERNAME'), 'password' => $env('DB_PASSWORD') ?: '',
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer',
        ];
        parent::setUp();
        self::assertSame(0, DB::connection()->transactionLevel(), 'Fixtures must be committed for workers.');
    }

    public function createApplication(): Application
    {
        return \Tests\AutomaticCreditPostgres\boot($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            DB::disconnect();
        }
        parent::tearDown();
    }

    public function test_concurrent_bills_serialize_on_customer_and_cannot_double_spend_credit(): void
    {
        if (! is_callable('proc_open') || ! is_callable('proc_terminate') || ! is_executable(PHP_BINARY)) {
            $this->markTestSkipped('Requires PHP process spawning with proc_open/proc_terminate.');
        }
        $fixture = $this->fixtures(['80.00', '80.00'], 1, 0, '100.00');
        $workers = [];
        try {
            $workers[] = $first = $this->startWorker($fixture, 0, true);
            $locked = $this->event($first, 'locked');
            $workers[] = $second = $this->startWorker($fixture, 1, false);
            $attempting = $this->event($second, 'attempting');
            self::assertNotSame($locked['pid'], $attempting['pid']);
            self::assertNotSame((int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $locked['pid']);

            $deadline = microtime(true) + 5;
            $blocked = null;
            do {
                $blocked = DB::selectOne(
                    "SELECT wait_event_type, query FROM pg_stat_activity
                     WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'",
                    [$attempting['pid'], $locked['pid']],
                );
                if ($blocked) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($blocked, 'Second service call must visibly wait on the first backend.');
            self::assertStringContainsString('"customers"', $blocked->query);
            self::assertStringContainsString('for update', strtolower($blocked->query));
            fwrite($first->pipes[0], "release\n");
            fflush($first->pipes[0]);
            $results = [$this->event($first, 'done'), $this->event($second, 'done')];
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }
            // The first customer-wide pass allocates 80 + 20 in FIFO order,
            // but each helper reports only NEW credit on its supplied bill.
            self::assertSame(['80.00', '0.00'], array_column($results, 'applied'));
            foreach ($results as $result) {
                self::assertSame('0.00', $result['retry']);
                self::assertSame(0, $result['retry_writes']);
                self::assertSame(1, $result['operations']);
            }
            $allocations = DB::table('payment_allocations')->whereIn('bill_id', $fixture['bills'])->get();
            self::assertCount(2, $allocations);
            self::assertSame(['80.00', '20.00'], $allocations->sortBy('bill_id')->values()->pluck('amount')->all());
            $total = (string) DB::table('payment_allocations')->whereIn('bill_id', $fixture['bills'])->sum('amount');
            self::assertLessThanOrEqual(0, Decimal::compare($total, '100.00'));
            self::assertSame('100.00', Decimal::normalize($total));
            self::assertSame(['PAID', 'PARTIALLY_PAID'], Bill::query()->whereIn('id', $fixture['bills'])
                ->orderBy('id')->pluck('status')->all());
            foreach ($allocations as $allocation) {
                self::assertLessThanOrEqual(0, Decimal::compare($allocation->amount, '80.00'));
            }
            $operations = DB::table('payment_allocation_operations')
                ->whereIn('payment_allocation_id', $allocations->pluck('id'))->get();
            self::assertCount(2, $operations);
            self::assertCount(2, $operations->pluck('operation_key')->unique());
            self::assertCount(2, $operations->pluck('payment_allocation_id')->unique());
            foreach ($operations as $operation) {
                self::assertTrue(Str::isUuid($operation->operation_key));
                $allocation = $allocations->firstWhere('id', $operation->payment_allocation_id);
                self::assertSame($allocation->amount, $operation->amount);
                self::assertSame(hash('sha256', json_encode([
                    'payment' => $allocation->payment_id, 'bill' => $allocation->bill_id,
                    'amount' => $operation->amount,
                ], JSON_THROW_ON_ERROR)), $operation->payload_hash);
            }
            fwrite(STDERR, "\nConcurrent credit: distinct backends, observed customer-lock wait, applied 80.00 + 20.00 / 100.00.\n");
        } finally {
            // Stop/reap children before deleting rows even when an assertion or worker fails.
            try {
                foreach ($workers as $worker) {
                    $this->stopWorker($worker);
                }
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    public function test_cleans_committed_fixtures_when_a_worker_fails_while_holding_the_customer_lock(): void
    {
        if (! is_callable('proc_open') || ! is_callable('proc_terminate') || ! is_executable(PHP_BINARY)) {
            $this->markTestSkipped('Requires PHP process spawning with proc_open/proc_terminate.');
        }
        $fixture = $this->fixtures(['80.00', '80.00'], 1, 0, '100.00');
        $worker = null;
        try {
            $worker = $this->startWorker($fixture, 0, true);
            $this->event($worker, 'locked');
            fwrite($worker->pipes[0], "abort\n");
            fflush($worker->pipes[0]);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Worker exited before done');
            $this->event($worker, 'done');
        } finally {
            try {
                if ($worker) {
                    $this->stopWorker($worker);
                }
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    #[Group('credit-history-benchmark')]
    public function test_reports_optimized_credit_query_counts_and_timings_without_thresholds(): void
    {
        $history = $this->benchmarkInteger('CREDIT_HISTORY_EXHAUSTED', 10000, 100000);
        $repetitions = $this->benchmarkInteger('CREDIT_HISTORY_SAMPLES', 6, 20);
        $service = app(PaymentService::class);
        $paths = ['before' => $this->historyScan($service), 'after' => $service->applyAvailableCredit(...)];
        $settings = DB::table('pg_settings')->whereIn('name', [
            'enable_seqscan', 'enable_indexscan', 'enable_bitmapscan', 'random_page_cost',
            'effective_cache_size', 'jit', 'plan_cache_mode',
        ])->orderBy('name')->pluck('setting', 'name')->all();
        $report = [
            'environment' => [
                'postgres' => DB::selectOne('SELECT version() AS version')->version,
                'fetch_limit' => 100,
                'lock_lifetime' => 'Locks accumulate across fetched pages until the outermost transaction ends.',
                'measurement_caveat' => 'The correlated filter examines exhausted history and SUM is also projected; batch counts are not latency evidence.',
                'planner' => $settings,
                'indexes' => DB::table('pg_indexes')->where('schemaname', 'public')
                    ->whereIn('tablename', ['payments', 'payment_allocations'])->orderBy('indexname')
                    ->pluck('indexdef', 'indexname')->all(),
            ],
            'cases' => [],
        ];

        foreach ([0, $history] as $exhausted) {
            foreach ([0, 1, 10, 100, 205] as $available) {
                $fixture = $this->fixtures([
                    Decimal::multiply((string) max(1, $available), '0.01'),
                    Decimal::multiply((string) $exhausted, '0.01'),
                ], $available, $exhausted, '0.01');
                try {
                    if ($exhausted === 0) {
                        // Keep only the measured bill eligible in both algorithms.
                        DB::table('bills')->where('id', $fixture['bills'][1])->update(['status' => 'PAID']);
                    }
                    $bill = Bill::query()->findOrFail($fixture['bills'][0]);
                    // Same committed rows, connection, statistics and work in both paths. Every
                    // sample rolls back its writes/locks; sequences are intentionally not compared.
                    foreach ($paths as $name => $apply) {
                        $this->creditSample($apply, $bill, $available, $exhausted, $name === 'before');
                    }
                    $samples = ['before' => [], 'after' => []];
                    $batches = [];
                    for ($sample = 0; $sample < $repetitions; $sample++) {
                        foreach ($sample % 2 === 0 ? ['before', 'after'] : ['after', 'before'] as $name) {
                            $result = $this->creditSample($paths[$name], $bill, $available, $exhausted, $name === 'before');
                            $batches[$name] = $result['batches'];
                            unset($result['batches']);
                            $samples[$name][] = $result;
                        }
                    }
                    $plans = [];
                    // Replay ALL captured batches, not just the cheap first exhausted page.
                    // Native planner settings remain untouched; EXPLAIN is outside timed samples.
                    foreach (['after', 'before'] as $name) {
                        $plans[$name] = $this->explainBatches($fixture, $batches[$name]);
                        self::assertSame($available + ($name === 'before' ? $exhausted : 0), $plans[$name]['returned_rows']);
                    }
                    $before = $this->summarizeSamples($samples['before']);
                    $after = $this->summarizeSamples($samples['after']);
                    $report['cases'][] = [
                        'available' => $available, 'exhausted' => $exhausted, 'samples_per_path' => $repetitions,
                        'before' => $before, 'after' => $after, 'samples' => $samples,
                        'candidate_queries' => $batches, 'candidate_plans' => $plans,
                    ];
                    fwrite(STDERR, sprintf(
                        'Credit available=%d exhausted=%d: before queries=%d batches=%d median SQL=%.3fms wall=%.3fms'
                        ." | after queries=%d batches=%d median SQL=%.3fms wall=%.3fms\n",
                        $available, $exhausted,
                        $before['queries']['median'], $before['payment_batches']['median'],
                        $before['sql_ms']['median'], $before['wall_ms']['median'],
                        $after['queries']['median'], $after['payment_batches']['median'],
                        $after['sql_ms']['median'], $after['wall_ms']['median'],
                    ));
                } finally {
                    $this->cleanup($fixture);
                }
            }
        }
        $this->writeBenchmarkReport($report);
    }

    public function test_filters_exhausted_history_before_bounded_fifo_keyset_batches(): void
    {
        $fixture = $this->fixtures(['2.04', '1.05'], 205, 105, '0.01');
        try {
            $available = DB::table('payments')->where('customer_id', $fixture['customer'])
                ->where('paid_at', '2026-02-01')->orderBy('id')->pluck('id');
            // Deliberately disagree with insertion order, with timestamp ties spanning pages.
            DB::table('payments')->where('id', $available->first())->update(['paid_at' => '2026-03-01']);
            DB::table('payments')->where('id', $available->last())->update(['paid_at' => '2026-01-01']);
            $expected = DB::table('payments')->whereIn('id', $available)
                ->orderBy('paid_at')->orderBy('id')->limit(204)->pluck('id')->all();
            $bill = Bill::query()->findOrFail($fixture['bills'][0]);
            $service = app(PaymentService::class);
            $result = $this->observeCredit($service->applyAvailableCredit(...), $bill);
            self::assertSame('2.04', $result['applied']);
            self::assertSame('PAID', $bill->fresh()->status);
            self::assertSame($expected, DB::table('payment_allocations')->where('bill_id', $bill->id)
                ->orderBy('id')->pluck('payment_id')->all());
            self::assertSame(0, DB::table('payment_allocations')->where('payment_id', $available->first())->count());
            $batches = $this->paymentBatches($result['queries']);
            self::assertCount(3, $batches);
            foreach ($batches as $index => $batch) {
                self::assertStringContainsString('"payments"."amount" > (select COALESCE(SUM(amount), 0)', $batch['query']);
                self::assertStringContainsString('order by "paid_at" asc, "id" asc limit 100 for update', $batch['query']);
                self::assertStringNotContainsString('offset', $batch['query']);
                if ($index > 0) {
                    self::assertStringContainsString('"paid_at" >', $batch['query']);
                    self::assertStringContainsString('"id" >', $batch['query']);
                }
            }
            $this->assertAutomaticOperations($bill, 204);
            $this->assertWriteFreeRetry($service, $bill);
        } finally {
            $this->cleanup($fixture);
        }
    }

    public function test_uses_exact_numeric_sum_across_allocations_and_tops_up_a_retained_zero_row(): void
    {
        $fixture = $this->fixtures(['0.01', '0.20', '0.39'], 2, 0, '0.30');
        try {
            $payments = DB::table('payments')->where('customer_id', $fixture['customer'])->orderBy('id')->pluck('id');
            DB::transaction(function () use ($fixture, $payments) {
                DB::table('customers')->where('id', $fixture['customer'])->lockForUpdate()->first();
                DB::table('payment_allocations')->insert([
                    ['payment_id' => $payments[0], 'bill_id' => $fixture['bills'][1], 'amount' => '0.10'],
                    ['payment_id' => $payments[0], 'bill_id' => $fixture['bills'][2], 'amount' => '0.20'],
                    ['payment_id' => $payments[1], 'bill_id' => $fixture['bills'][1], 'amount' => '0.10'],
                    ['payment_id' => $payments[1], 'bill_id' => $fixture['bills'][2], 'amount' => '0.19'],
                    ['payment_id' => $payments[1], 'bill_id' => $fixture['bills'][0], 'amount' => '0.00'],
                ]);
                DB::table('bills')->whereIn('id', array_slice($fixture['bills'], 1))->update(['status' => 'PAID']);
            });
            $bill = Bill::query()->findOrFail($fixture['bills'][0]);
            $allocation = $bill->paymentAllocations()->sole();
            $before = DB::table('payments')->whereIn('id', $payments)->orderBy('id')->get()->toJson();
            $service = app(PaymentService::class);
            self::assertSame('0.01', $service->applyAvailableCredit($bill));
            self::assertSame('0.01', $allocation->fresh()->amount);
            self::assertSame($payments[1], $allocation->payment_id);
            self::assertSame('PAID', $bill->fresh()->status);
            self::assertSame('0.30', Decimal::normalize((string) DB::table('payment_allocations')->where('payment_id', $payments[1])->sum('amount')));
            self::assertSame($before, DB::table('payments')->whereIn('id', $payments)->orderBy('id')->get()->toJson());
            $this->assertAutomaticOperations($bill, 1);
            $this->assertWriteFreeRetry($service, $bill);
        } finally {
            $this->cleanup($fixture);
        }
    }

    public function test_locks_only_one_positive_credit_page_and_supports_cross_connection_credit(): void
    {
        $fixture = $this->fixtures(['0.05', '150.00'], 110, 150);
        $foreign = null;
        $probe = null;
        try {
            $foreign = $this->fixtures(['1.00'], 1, 0);
            $source = DB::table('connections')->insertGetId([
                'customer_id' => $fixture['customer'], 'connection_number' => 'CON-'.substr((string) Str::uuid(), 0, 24), 'status' => 'PENDING',
            ]);
            DB::table('payments')->where('customer_id', $fixture['customer'])->update(['connection_id' => $source]);
            $exhausted = DB::table('payments')->where('customer_id', $fixture['customer'])
                ->where('paid_at', '2026-01-01')->orderBy('id')->pluck('id');
            $available = DB::table('payments')->where('customer_id', $fixture['customer'])
                ->where('paid_at', '2026-02-01')->orderBy('id')->pluck('id');
            $foreignPayment = DB::table('payments')->where('customer_id', $foreign['customer'])->value('id');
            $probe = DB::build($this->connection);
            $probe->statement("SET statement_timeout = '2s'");
            self::assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
                $probe->selectOne('SELECT pg_backend_pid() AS pid')->pid);

            DB::beginTransaction();
            try {
                $bill = Bill::query()->findOrFail($fixture['bills'][0]);
                self::assertSame('0.05', app(PaymentService::class)->applyAvailableCredit($bill));
                self::assertSame($available[0], $bill->paymentAllocations()->sole()->payment_id);
                $this->assertPaymentLock($probe, $exhausted->first(), false);
                $this->assertPaymentLock($probe, $exhausted->last(), false);
                $this->assertPaymentLock($probe, $available[0], true);
                $this->assertPaymentLock($probe, $available[99], true);
                $this->assertPaymentLock($probe, $available[100], false);
                $this->assertPaymentLock($probe, $foreignPayment, false);
                self::assertSame(0, DB::table('payment_allocations')->where('payment_id', $foreignPayment)->count());
                $this->assertAutomaticOperations($bill, 1);
            } finally {
                DB::rollBack();
            }
        } finally {
            $probe?->disconnect();
            try {
                if ($foreign !== null) {
                    $this->cleanup($foreign);
                }
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    public function test_retains_locks_from_all_positive_credit_pages_until_outer_transaction_commits(): void
    {
        $fixture = $this->fixtures(['205.00', '150.00'], 205, 150);
        $probe = null;
        try {
            $exhausted = DB::table('payments')->where('customer_id', $fixture['customer'])
                ->where('paid_at', '2026-01-01')->orderBy('id')->pluck('id');
            $available = DB::table('payments')->where('customer_id', $fixture['customer'])
                ->where('paid_at', '2026-02-01')->orderBy('id')->pluck('id');
            self::assertCount(205, $available);
            $probe = DB::build($this->connection);
            $probe->statement("SET statement_timeout = '2s'");
            self::assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
                $probe->selectOne('SELECT pg_backend_pid() AS pid')->pid);

            DB::transaction(function () use ($fixture, $exhausted, $available, $probe) {
                $bill = Bill::query()->findOrFail($fixture['bills'][0]);
                $service = app(PaymentService::class);
                $result = $this->observeCredit($service->applyAvailableCredit(...), $bill);
                self::assertSame('205.00', $result['applied']);
                self::assertSame('PAID', $bill->fresh()->status);
                self::assertSame($available->all(), $bill->paymentAllocations()->orderBy('id')->pluck('payment_id')->all());
                $batches = $this->paymentBatches($result['queries']);
                self::assertCount(3, $batches);
                foreach ($batches as $index => $batch) {
                    self::assertStringContainsString('limit 100 for update', $batch['query']);
                    self::assertStringNotContainsString('offset', $batch['query']);
                    if ($index > 0) {
                        self::assertStringContainsString('"paid_at" >', $batch['query']);
                        self::assertStringContainsString('"id" >', $batch['query']);
                    }
                }
                // The service's nested transaction has returned, but all three pages' locks
                // remain in the outer transaction: 100 is a fetch bound, not a total lock cap.
                foreach ($available as $paymentId) {
                    $this->assertPaymentLock($probe, $paymentId, true);
                }
                $this->assertPaymentLock($probe, $exhausted->first(), false);
                $this->assertPaymentLock($probe, $exhausted->last(), false);
                $this->assertAutomaticOperations($bill, 205);
            });

            self::assertSame(0, DB::connection()->transactionLevel());
            // After the outermost commit, accumulated locks from every page must be released.
            foreach ($available as $paymentId) {
                $this->assertPaymentLock($probe, $paymentId, false);
            }
        } finally {
            try {
                $probe?->disconnect();
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    public function test_rediscovers_partial_and_full_correction_releases_with_allocation_audit_intact(): void
    {
        $fixture = $this->fixtures(['0.30', '0.30'], 1, 0, '0.30');
        try {
            DB::beginTransaction();
            try {
                DB::table('tariff_brackets')->insert([
                    'tariff_schedule_id' => $fixture['tariff'], 'min_consumption' => '0.0000',
                    'max_consumption' => null, 'rate_per_m3' => '0.30',
                ]);
                $next = Bill::query()->findOrFail($fixture['bills'][1]);
                $next->meterReading->update(['reading_value' => '2.0000']);
                $next->update(['previous_reading' => '1.0000', 'current_reading' => '2.0000']);
                $bill = Bill::query()->findOrFail($fixture['bills'][0]);
                $service = app(PaymentService::class);
                $corrections = app(MeterReadingCorrectionService::class);
                $actor = User::query()->findOrFail($fixture['actor']);
                self::assertSame('0.30', $service->applyAvailableCredit($bill));
                $allocation = $bill->paymentAllocations()->sole();
                $health = app(DataHealthService::class);
                // After every correction, released credit must already settle the customer's other unpaid
                // bill (oldest first) instead of waiting for the next payment.
                $state = fn (): array => [
                    Bill::query()->whereKey($fixture['bills'])->orderBy('id')->get()->map(fn (Bill $b) => [$b->total_charges, (string) $b->paymentAllocations()->sum('amount'), $b->status])->all(),
                    $health->count('credit_not_applied'),
                ];
                $steps = [];
                foreach (['0.3333', '1.0000', '0.0000', '1.0000'] as $value) {
                    $corrections->correct($bill->fresh()->meterReading, $value, $actor, 'Correction credit regression '.$value);
                    $steps[] = $state();
                }
                // [bill total, allocated, status] for both bills, and the integrity finding count, after each step.
                // The single 0.30 payment is always fully used, oldest bill first.
                self::assertSame([
                    [[['0.10', '0.10', 'PAID'], ['0.50', '0.20', 'PARTIALLY_PAID']], 0],
                    [[['0.30', '0.10', 'PARTIALLY_PAID'], ['0.30', '0.20', 'PARTIALLY_PAID']], 0],
                    [[['0.00', '0.00', 'PAID'], ['0.60', '0.30', 'PARTIALLY_PAID']], 0],
                    [[['0.30', '0.00', 'UNPAID'], ['0.30', '0.30', 'PAID']], 0],
                ], $steps);
                self::assertSame('0.00', $service->applyAvailableCredit($bill));
                self::assertSame(['0.10', '0.00'], DB::table('payment_allocation_adjustments')
                    ->where('payment_allocation_id', $allocation->id)->orderBy('id')->pluck('new_amount')->all());
                $this->assertWriteFreeRetry($service, $bill);
            } finally {
                // Keep correction/revision/adjustment fixtures out of the committed cleanup path.
                DB::rollBack();
            }
        } finally {
            $this->cleanup($fixture);
        }
    }

    private function observeCredit(Closure $apply, Bill $bill): array
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        // Query logging is identical for both paths; SQL counts omit transaction control.
        // Wall time includes the service's transaction/savepoint but not setup or assertions.
        $start = hrtime(true);
        try {
            $applied = $apply($bill);
            $elapsed = (hrtime(true) - $start) / 1e6;
            $queries = DB::connection()->getQueryLog();

            return ['applied' => $applied, 'queries' => $queries, 'wall_ms' => $elapsed,
                'sql_ms' => array_sum(array_column($queries, 'time'))];
        } finally {
            DB::connection()->disableQueryLog();
            DB::connection()->flushQueryLog();
        }
    }

    private function paymentBatches(array $queries): array
    {
        // Eligible-charge UNIONs also expose allocated_amount; only the top-level
        // payment scan represents a keyset batch.
        return array_values(array_filter($queries, fn ($query) => preg_match('/^select "payments"\.\*, /i', $query['query'])
            && str_contains($query['query'], 'as "allocated_amount" from "payments"')));
    }

    private function creditSample(Closure $apply, Bill $bill, int $available, int $exhausted, bool $before): array
    {
        DB::beginTransaction();
        try {
            $result = $this->observeCredit($apply, $bill);
            self::assertSame(Decimal::multiply((string) $available, '0.01'), $result['applied']);
            self::assertSame($available ? 'PAID' : 'UNPAID', $bill->fresh()->status);
            self::assertSame($available, $bill->paymentAllocations()->count());
            $this->assertAutomaticOperations($bill, $available);
            $batches = $this->paymentBatches($result['queries']);
            $expected = $before
                ? ($available ? (int) ceil(($available + $exhausted) / 100) : intdiv($exhausted, 100) + 1)
                : max(1, (int) ceil($available / 100));
            self::assertCount($expected, $batches);
            foreach ($batches as $batch) {
                self::assertStringContainsString('limit 100 for update', $batch['query']);
                self::assertStringNotContainsString('offset', $batch['query']);
            }

            return ['queries' => count($result['queries']), 'payment_batches' => count($batches),
                'sql_ms' => $result['sql_ms'], 'wall_ms' => $result['wall_ms'], 'batches' => $batches];
        } finally {
            DB::rollBack();
        }
    }

    private function assertAutomaticOperations(Bill $bill, int $count): void
    {
        $allocations = $bill->paymentAllocations()->get()->keyBy('id');
        $operations = DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocations->keys())->get();
        self::assertCount($count, $operations);
        self::assertCount($count, $operations->pluck('operation_key')->unique());
        foreach ($operations as $operation) {
            self::assertTrue(Str::isUuid($operation->operation_key));
            $allocation = $allocations[$operation->payment_allocation_id];
            self::assertSame(hash('sha256', json_encode([
                'payment' => $allocation->payment_id, 'bill' => $bill->id, 'amount' => $operation->amount,
            ], JSON_THROW_ON_ERROR)), $operation->payload_hash);
        }
    }

    private function assertWriteFreeRetry(PaymentService $service, Bill $bill): void
    {
        $before = $bill->fresh()->getAttributes();
        $allocations = $bill->paymentAllocations()->orderBy('id')->get()->toJson();
        $operations = DB::table('payment_allocation_operations')->whereIn('payment_allocation_id',
            $bill->paymentAllocations()->select('id'))->orderBy('id')->get()->toJson();
        $retry = $this->observeCredit($service->applyAvailableCredit(...), $bill);
        self::assertSame('0.00', $retry['applied']);
        self::assertSame([], array_values(array_filter($retry['queries'],
            fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']))));
        self::assertSame($before, $bill->fresh()->getAttributes());
        self::assertSame($allocations, $bill->paymentAllocations()->orderBy('id')->get()->toJson());
        self::assertSame($operations, DB::table('payment_allocation_operations')->whereIn('payment_allocation_id',
            $bill->paymentAllocations()->select('id'))->orderBy('id')->get()->toJson());
    }

    private function assertPaymentLock(ConnectionInterface $probe, int $paymentId, bool $locked): void
    {
        try {
            $rows = $probe->select('SELECT id FROM payments WHERE id = ? FOR UPDATE NOWAIT', [$paymentId]);
            self::assertCount(1, $rows);
            self::assertFalse($locked, 'A payment expected to stay locked until transaction end was lockable.');
        } catch (QueryException $exception) {
            self::assertTrue($locked, 'A payment expected to be unlocked was still locked.');
            self::assertSame('55P03', $exception->errorInfo[0]);
        }
    }

    private function benchmarkInteger(string $name, int $default, int $maximum): int
    {
        $value = (string) ($_ENV[$name] ?? $_SERVER[$name] ?? (getenv($name) ?: $default));
        self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $value, $name.' must be a positive integer.');
        self::assertLessThanOrEqual($maximum, (int) $value, $name.' exceeds the fixture/sample safety bound.');

        return (int) $value;
    }

    private function summarizeSamples(array $samples): array
    {
        $summary = [];
        foreach (['queries', 'payment_batches', 'sql_ms', 'wall_ms'] as $metric) {
            $values = array_column($samples, $metric);
            sort($values);
            $middle = intdiv(count($values), 2);
            $summary[$metric] = ['min' => $values[0], 'median' => count($values) % 2
                ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2, 'max' => $values[array_key_last($values)]];
        }

        return $summary;
    }

    private function writeBenchmarkReport(array $report): void
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('Credit benchmark reports may only be written in testing.');
        }
        // Use the repository's fixed artifact directory, never an overridden storage path.
        $project = realpath(dirname(__DIR__, 2));
        if ($project === false || realpath($project.'/storage/framework') !== $project.'/storage/framework') {
            throw new RuntimeException('Credit benchmark artifacts must stay inside the project storage directory.');
        }
        $directory = $project.'/storage/framework/testing';
        if (is_link($directory)) {
            throw new RuntimeException('Credit benchmark artifacts must not use a symlinked testing directory.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0775) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the credit benchmark artifact directory.');
        }
        if (realpath($directory) !== $directory) {
            throw new RuntimeException('Credit benchmark artifact directory resolved outside its fixed location.');
        }
        $path = $directory.'/credit-history-benchmark.json';
        if (is_link($path) || (file_exists($path) && ! is_file($path))) {
            throw new RuntimeException('Credit benchmark report must be a regular file inside test artifacts.');
        }
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (@file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Unable to write the complete credit benchmark report: '.$path);
        }
    }

    private function explainBatches(array $fixture, array $batches): array
    {
        DB::beginTransaction();
        try {
            // Match the production lock protocol even for observational EXPLAIN executions.
            DB::table('customers')->where('id', $fixture['customer'])->lockForUpdate()->first();
            DB::table('connections')->where('id', $fixture['connection'])->lockForUpdate()->first();
            DB::table('bills')->where('id', $fixture['bills'][0])->lockForUpdate()->first();
            $plans = [];
            foreach ($batches as $batch) {
                $row = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$batch['query'], $batch['bindings']);
                $plan = json_decode(array_values((array) $row)[0], true, flags: JSON_THROW_ON_ERROR)[0];
                self::assertLessThanOrEqual(100, $plan['Plan']['Actual Rows']);
                $plans[] = $plan;
            }

            return [
                'batches' => count($plans),
                'returned_rows' => (int) array_sum(array_column(array_column($plans, 'Plan'), 'Actual Rows')),
                'planning_ms' => array_sum(array_column($plans, 'Planning Time')),
                'execution_ms' => array_sum(array_column($plans, 'Execution Time')),
                'shared_hits' => array_sum(array_column(array_column($plans, 'Plan'), 'Shared Hit Blocks')),
                'shared_reads' => array_sum(array_column(array_column($plans, 'Plan'), 'Shared Read Blocks')),
                'first_plan' => $plans[0]['Plan'], 'last_plan' => $plans[array_key_last($plans)]['Plan'],
                'batch_plans' => $plans,
            ];
        } finally {
            DB::rollBack();
        }
    }

    private function historyScan(PaymentService $service): Closure
    {
        // Legacy single-bill history scan, on fixtures with only one eligible bill.
        // Keep its cached-balance writes frozen here: production targeting/audit
        // helpers now implement richer customer-wide policy and are not this baseline.
        return Closure::bind(function (Bill $bill): string {
            return DB::transaction(function () use ($bill) {
                $connectionId = Bill::query()->whereKey($bill->id)->value('connection_id');
                $customerId = Connection::query()->whereKey($connectionId)->value('customer_id');
                $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
                $bill = $this->lockBill($bill, $customer, 'Bill ownership changed while applying credit. Please retry.');
                $remaining = $this->outstanding($bill);
                $applied = '0.00';
                $cursor = null;
                while (Decimal::compare($remaining, '0') > 0) {
                    $query = Payment::query()->where('customer_id', $customer->id)
                        ->select('payments.*')
                        ->selectSub(DB::table('payment_allocations')->selectRaw('COALESCE(SUM(amount), 0)')
                            ->whereColumn('payment_id', 'payments.id'), 'allocated_amount');
                    if ($cursor !== null) {
                        $query->where(function ($query) use ($cursor) {
                            $query->where('paid_at', '>', $cursor['paid_at'])
                                ->orWhere(function ($query) use ($cursor) {
                                    $query->where('paid_at', $cursor['paid_at'])->where('id', '>', $cursor['id']);
                                });
                        });
                    }
                    $payments = $query->orderBy('paid_at')->orderBy('id')->limit(100)->lockForUpdate()->get();
                    if ($payments->isEmpty()) {
                        break;
                    }
                    foreach ($payments as $payment) {
                        $cursor = ['paid_at' => $payment->getRawOriginal('paid_at'), 'id' => $payment->id];
                        $available = Decimal::subtract((string) $payment->amount, (string) $payment->getAttribute('allocated_amount'));
                        if (Decimal::compare($available, '0') <= 0) {
                            continue;
                        }
                        $amount = Decimal::compare($available, $remaining) < 0 ? $available : $remaining;
                        $allocation = $payment->allocations()->where('bill_id', $bill->id)->lockForUpdate()->first();
                        if ($allocation) {
                            $allocation->update(['amount' => Decimal::add((string) $allocation->amount, $amount)]);
                        } else {
                            $allocation = $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => $amount]);
                        }
                        DB::table('payment_allocation_operations')->insert([
                            'operation_key' => (string) Str::uuid(),
                            'payload_hash' => hash('sha256', json_encode([
                                'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $amount,
                            ], JSON_THROW_ON_ERROR)),
                            'payment_allocation_id' => $allocation->id, 'amount' => $amount,
                            'allocation_mode' => 'FIFO', 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $applied = Decimal::add($applied, $amount);
                        $remaining = Decimal::subtract($remaining, $amount);
                        if (Decimal::compare($remaining, '0') === 0) {
                            break;
                        }
                    }
                    if ($payments->count() < 100) {
                        break;
                    }
                }
                if (Decimal::compare($applied, '0') > 0) {
                    $bill->update(['status' => Decimal::compare($remaining, '0') === 0 ? 'PAID' : 'PARTIALLY_PAID']);
                }

                return $applied;
            });
        }, $service, PaymentService::class) ?? throw new RuntimeException('Unable to bind the credit-history baseline.');
    }

    private function fixtures(array $charges, int $available, int $exhausted, string $paymentAmount = '1.00'): array
    {
        $marker = 'CUS-'.Str::uuid();

        // A setup failure rolls back every fixture; success is committed before any process starts.
        return DB::transaction(function () use ($marker, $charges, $available, $exhausted, $paymentAmount) {
            $actor = DB::table('users')->insertGetId([
                'name' => $marker, 'email' => $marker.'@example.invalid', 'password' => 'not-a-login-hash',
                'role' => 'ADMIN', 'active' => true,
            ]);
            $customer = DB::table('customers')->insertGetId([
                'customer_number' => 'CUS-'.rtrim(strtr(base64_encode(hex2bin(str_replace('-', '', substr($marker, 4)))), '+/', '-_'), '='),
                'name' => $marker, 'status' => 'ACTIVE',
            ]);
            $connection = DB::table('connections')->insertGetId([
                'customer_id' => $customer, 'connection_number' => 'CON-'.$customer, 'status' => 'ACTIVE',
            ]);
            $meter = DB::table('meters')->insertGetId(['meter_number' => 'MTR-'.Str::uuid(), 'status' => 'INSTALLED']);
            $installation = DB::table('meter_installations')->insertGetId([
                'connection_id' => $connection, 'meter_id' => $meter, 'installed_at' => '2026-01-01',
                'initial_reading' => '0.0000', 'created_by' => $actor,
            ]);
            // Finite, actor-separated dates before existing coverage also respect tariff exclusions.
            $tariffDate = CarbonImmutable::parse(DB::table('tariff_schedules')->min('effective_from') ?? '4000-01-01')
                ->subDays($actor + 1)->toDateString();
            $tariff = DB::table('tariff_schedules')->insertGetId([
                'name' => $marker, 'effective_from' => $tariffDate, 'effective_to' => $tariffDate,
                'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $actor,
            ]);
            $bills = [];
            foreach ($charges as $index => $charge) {
                $period = sprintf('2026-%02d-01', $index + 1);
                $reading = DB::table('meter_readings')->insertGetId([
                    'meter_installation_id' => $installation, 'billing_period' => $period,
                    'reading_date' => $period, 'reading_value' => '1.0000', 'recorded_by' => $actor,
                    'reading_purpose' => 'BILLING',
                ]);
                $bills[] = DB::table('bills')->insertGetId([
                    'bill_number' => 'BIL-'.Str::uuid(), 'connection_id' => $connection,
                    'meter_reading_id' => $reading, 'tariff_schedule_id' => $tariff,
                    'billing_period' => $period, 'previous_reading' => '0.0000', 'current_reading' => '1.0000',
                    'consumption' => '1.0000', 'rate_per_m3' => $charge, 'consumption_charge' => $charge,
                    'standing_fee' => '0.00', 'total_charges' => $charge, 'due_date' => $period, 'status' => 'UNPAID',
                ]);
            }
            $payments = [];
            for ($i = 0; $i < $available + $exhausted; $i++) {
                $payments[] = [
                    'payment_number' => 'PAY-'.Str::uuid(), 'customer_id' => $customer, 'connection_id' => $connection,
                    'amount' => $paymentAmount, 'method' => 'CASH', 'paid_at' => $i < $exhausted ? '2026-01-01' : '2026-02-01',
                    'recorded_by' => $actor, 'notes' => $marker,
                ];
            }
            foreach (array_chunk($payments, 100) as $chunk) {
                DB::table('payments')->insert($chunk);
            }
            if ($exhausted) {
                $ids = DB::table('payments')->where('customer_id', $customer)->orderBy('paid_at')->orderBy('id')
                    ->limit($exhausted)->pluck('id');
                foreach ($ids->chunk(100) as $chunk) {
                    DB::table('payment_allocations')->insert($chunk->map(fn ($id) => [
                        'payment_id' => $id, 'bill_id' => $bills[1], 'amount' => $paymentAmount,
                    ])->all());
                }
                DB::table('bills')->where('id', $bills[1])->update(['status' => 'PAID']);
            }

            return compact('marker', 'actor', 'customer', 'connection', 'meter', 'installation', 'tariff', 'bills');
        });
    }

    private function cleanup(array $fixture): void
    {
        DB::transaction(function () use ($fixture) {
            $owner = DB::table('customers')->where('id', $fixture['customer'])->lockForUpdate()->first();
            self::assertSame($fixture['marker'], $owner?->name, 'Cleanup must only touch our UUID owner.');
            $payments = DB::table('payments')->where('customer_id', $fixture['customer'])->select('id');
            $allocations = DB::table('payment_allocations')->whereIn('payment_id', $payments)->select('id');
            DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocations)->delete();
            DB::table('payment_allocations')->whereIn('payment_id', $payments)->delete();
            DB::table('payments')->where('customer_id', $fixture['customer'])->delete();
            DB::table('bills')->where('connection_id', $fixture['connection'])->delete();
            DB::table('meter_readings')->where('meter_installation_id', $fixture['installation'])->delete();
            DB::table('meter_installations')->where('connection_id', $fixture['connection'])->delete();
            DB::table('connections')->where('customer_id', $fixture['customer'])->delete();
            DB::table('customers')->where('id', $fixture['customer'])->delete();
            DB::table('meters')->where('id', $fixture['meter'])->delete();
            DB::table('tariff_schedules')->where('id', $fixture['tariff'])->where('name', $fixture['marker'])->delete();
            DB::table('users')->where('id', $fixture['actor'])->where('name', $fixture['marker'])->delete();
        });
        self::assertFalse(DB::table('customers')->where('name', $fixture['marker'])->exists());
        self::assertFalse(DB::table('users')->where('id', $fixture['actor'])->exists());
    }

    private function startWorker(array $fixture, int $billIndex, bool $hold): stdClass
    {
        $request = json_encode([
            'connection' => $this->connection, 'bill' => $fixture['bills'][$billIndex],
            'customer' => $fixture['customer'], 'marker' => $fixture['marker'], 'hold' => $hold,
        ], JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = @proc_open([PHP_BINARY, __DIR__.'/automatic-credit-worker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
            ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            $this->markTestSkipped('proc_open could not spawn the PHP worker.');
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        try {
            foreach ([1, 2] as $index) {
                stream_set_blocking($pipes[$index], false);
            }
            if (fwrite($pipes[0], $request) !== strlen($request) || ! fflush($pipes[0])) {
                throw new RuntimeException('Unable to send explicit test DB configuration to worker.');
            }
        } catch (\Throwable $exception) {
            $this->stopWorker($worker);
            throw $exception;
        }

        return $worker;
    }

    private function event(stdClass $worker, string $wanted): array
    {
        $deadline = microtime(true) + 12;
        do {
            $worker->stdout .= stream_get_contents($worker->pipes[1]);
            $worker->stderr .= stream_get_contents($worker->pipes[2]);
            while (($newline = strpos($worker->stdout, "\n")) !== false) {
                $line = substr($worker->stdout, 0, $newline);
                $worker->stdout = substr($worker->stdout, $newline + 1);
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($event['event'] === $wanted) {
                    return $event;
                }
            }
            if (feof($worker->pipes[1])) {
                throw new RuntimeException('Worker exited before '.$wanted.': '.$worker->stderr);
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Worker timed out waiting for '.$wanted.': '.$worker->stderr);
    }

    private function finishWorker(stdClass $worker): void
    {
        $deadline = microtime(true) + 3;
        do {
            $status = proc_get_status($worker->process);
            if (! $status['running']) {
                $worker->stderr .= stream_get_contents($worker->pipes[2]);
                self::assertSame(0, $status['exitcode'], $worker->stderr);
                $this->stopWorker($worker);

                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Worker did not exit within three seconds.');
    }

    private function stopWorker(stdClass $worker): void
    {
        if (! is_resource($worker->process)) {
            return;
        }
        $status = proc_get_status($worker->process);
        if ($status['running']) {
            proc_terminate($worker->process, 9);
        }
        foreach ($worker->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($worker->process);
    }
}
