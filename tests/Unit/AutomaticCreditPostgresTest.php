<?php

namespace Tests\Unit;

use App\Models\Bill;
use App\Services\PaymentService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            self::assertSame(['80.00', '20.00'], array_column($results, 'applied'));
            foreach ($results as $result) {
                self::assertSame('0.00', $result['retry']);
                self::assertSame(0, $result['retry_writes']);
                self::assertSame(1, $result['operations']);
            }
            $allocations = DB::table('payment_allocations')->whereIn('bill_id', $fixture['bills'])->get();
            self::assertCount(2, $allocations);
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

    public function test_reports_optimized_credit_query_counts_and_timings_without_thresholds(): void
    {
        foreach ([[0, 0], [1, 0], [10, 0], [100, 0], [1, 100], [1, 1000]] as [$available, $exhausted]) {
            $fixture = $this->fixtures([(string) max(1, $available), (string) max(1, $exhausted)], $available, $exhausted);
            try {
                $bill = Bill::query()->findOrFail($fixture['bills'][0]);
                DB::connection()->flushQueryLog();
                DB::connection()->enableQueryLog();
                // Service-only observations, excluding fixture setup/cleanup. Query logging adds overhead;
                // SQL counts omit transaction control and results are not production latency guarantees.
                $start = hrtime(true);
                try {
                    $applied = app(PaymentService::class)->applyAvailableCredit($bill);
                    $elapsed = (hrtime(true) - $start) / 1e6;
                    $queries = DB::connection()->getQueryLog();
                } finally {
                    DB::connection()->disableQueryLog();
                    DB::connection()->flushQueryLog();
                }
                self::assertSame(Decimal::normalize((string) $available), $applied);
                self::assertSame($available ? 'PAID' : 'UNPAID', $bill->fresh()->status);
                self::assertSame($available, DB::table('payment_allocations')->where('bill_id', $bill->id)->count());
                self::assertSame($available, DB::table('payment_allocation_operations')->whereIn('payment_allocation_id',
                    DB::table('payment_allocations')->where('bill_id', $bill->id)->select('id'))->count());
                $batches = count(array_filter($queries, fn ($query) => str_contains($query['query'], 'as "allocated_amount"')));
                fwrite(STDERR, sprintf(
                    "\nCredit benchmark available=%d exhausted=%d: queries=%d payment_batches=%d SQL=%.3fms wall=%.3fms\n",
                    $available, $exhausted, count($queries), $batches, array_sum(array_column($queries, 'time')), $elapsed,
                ));
            } finally {
                $this->cleanup($fixture);
            }
        }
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
            // Actor IDs are unique across parallel runs; do not collide on effective_from.
            $tariff = DB::table('tariff_schedules')->insertGetId([
                'name' => $marker, 'effective_from' => CarbonImmutable::parse('4000-01-01')->addDays($actor)->toDateString(),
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
