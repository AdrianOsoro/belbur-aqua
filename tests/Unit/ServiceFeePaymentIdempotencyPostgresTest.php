<?php

namespace Tests\Unit;

use App\Models\ServiceFee;
use App\Services\ServiceFeeService;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\TestCase;
use Throwable;

require_once __DIR__.'/ServiceFeePaymentIdempotencyWorker.php';

// Uses committed UUID-owned fixtures and independent backends, never RefreshDatabase or migrations.
class ServiceFeePaymentIdempotencyPostgresTest extends TestCase
{
    private array $connection;

    protected function setUp(): void
    {
        $env = fn (string $name) => $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($env('DB_CONNECTION') !== 'pgsql' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires PostgreSQL and pdo_pgsql.');
        }
        // Check explicit test settings before Laravel can read .env or cached configuration.
        self::assertSame('testing', $env('APP_ENV'));
        self::assertSame('belbur_aqua_test', $env('DB_DATABASE'));
        self::assertEmpty($env('DB_URL'));
        foreach (['DB_HOST', 'DB_PORT', 'DB_USERNAME'] as $name) {
            self::assertNotEmpty($env($name));
        }
        $this->connection = [
            'driver' => 'pgsql', 'url' => null, 'host' => $env('DB_HOST'), 'port' => $env('DB_PORT'),
            'database' => 'belbur_aqua_test', 'username' => $env('DB_USERNAME'), 'password' => $env('DB_PASSWORD') ?: '',
            'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer',
        ];
        parent::setUp();
        self::assertSame(0, DB::connection()->transactionLevel(), 'Worker fixtures must be committed.');
        if (! is_callable('proc_open') || ! is_callable('proc_terminate') || ! is_executable(PHP_BINARY)) {
            $this->markTestSkipped('Requires PHP process spawning with proc_open/proc_terminate.');
        }
    }

    public function createApplication(): Application
    {
        return \Tests\ServiceFeePaymentIdempotency\boot($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            DB::disconnect();
        }
        parent::tearDown();
    }

    public static function races(): array
    {
        return ['same fee replay' => [0, 'recorded'], 'global key across different fee owners' => [1, 'conflict']];
    }

    #[DataProvider('races')]
    public function test_concurrent_same_key_retries_serialize_or_resolve_a_global_unique_index_race(int $secondFee, string $outcome): void
    {
        $fixture = $this->fixtures();
        $key = (string) Str::uuid();
        $workers = [];
        try {
            $workers[] = $first = $this->startWorker($fixture, 0, $key, true);
            $inserted = $this->event($first, 'inserted');
            self::assertGreaterThan(0, $inserted['level']);
            $workers[] = $second = $this->startWorker($fixture, $secondFee, $key, false);
            $attempting = $this->event($second, 'attempting');
            $parentPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            self::assertNotSame($inserted['pid'], $attempting['pid']);
            self::assertNotSame($parentPid, $inserted['pid']);
            self::assertNotSame($parentPid, $attempting['pid']);

            $deadline = microtime(true) + 5;
            $blocked = null;
            do {
                $blocked = DB::selectOne(
                    "SELECT query FROM pg_stat_activity
                     WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'",
                    [$attempting['pid'], $inserted['pid']],
                );
                if ($blocked) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($blocked, 'The independent retry must visibly wait on the first backend.');
            if ($secondFee === 0) {
                // The receipt is locked before the customer (one lock order for every payment path), so a retry
                // with the same reference waits on the receipt lock; without one, on the customer row.
                str_contains($blocked->query, 'pg_advisory_xact_lock')
                    ? self::assertStringContainsString('pg_advisory_xact_lock', $blocked->query)
                    : self::assertStringContainsString('"customers"', $blocked->query);
            } else {
                // The retry waits on the first backend's payment-reference lock (taken before the replay check).
                self::assertStringContainsString('pg_advisory_xact_lock', strtolower($blocked->query));
            }
            self::assertSame(8, fwrite($first->pipes[0], "release\n"));
            fflush($first->pipes[0]);
            $winner = $this->event($first, 'done');
            $retry = $this->event($second, 'done');
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }
            self::assertSame('recorded', $winner['outcome']);
            self::assertSame($outcome, $retry['outcome']);
            foreach ([$winner, $retry] as $result) {
                self::assertSame(0, $result['level']);
                self::assertSame(1, $result['probe']);
                if ($result['outcome'] === 'recorded') {
                    self::assertSame($result['payment_id'], $result['retry_id']);
                    self::assertSame('0.30', $result['amount']);
                    self::assertSame(0, $result['retry_writes']);
                }
            }
            $payments = DB::table('payments')->join('payment_allocations', 'payment_allocations.payment_id', '=', 'payments.id')
                ->whereIn('payment_allocations.service_fee_id', $fixture['fees'])->select('payments.*', 'payment_allocations.service_fee_id')->get();
            self::assertCount($secondFee === 0 ? 1 : 2, $payments);
            $keyed = $payments->where('operation_key', $key);
            self::assertCount(1, $keyed);
            self::assertSame($winner['payment_id'], $keyed->first()->id);
            self::assertSame($fixture['fees'][0], $keyed->first()->service_fee_id);
            if ($secondFee === 0) {
                self::assertSame($winner['payment_id'], $retry['payment_id']);
            } else {
                self::assertSame(0, $retry['conflict_level']);
                self::assertSame(1, $retry['conflict_probe']);
                $recovery = $payments->firstWhere('id', $retry['recovery_id']);
                self::assertNotNull($recovery);
                self::assertNotSame($key, $recovery->operation_key);
                self::assertSame($fixture['fees'][1], $recovery->service_fee_id);
                self::assertSame('0.30', $recovery->amount);
            }
            foreach (array_unique([0, $secondFee]) as $index) {
                $fee = ServiceFee::findOrFail($fixture['fees'][$index]);
                self::assertSame('0.00', app(ServiceFeeService::class)->balance($fee));
            }
        } finally {
            try {
                foreach ($workers as $worker) {
                    $this->stopWorker($worker);
                }
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    public function test_an_aborted_worker_rolls_back_its_uncommitted_payment_and_key(): void
    {
        $fixture = $this->fixtures();
        $key = (string) Str::uuid();
        $worker = null;
        try {
            $worker = $this->startWorker($fixture, 0, $key, true);
            $this->event($worker, 'inserted');
            self::assertFalse(DB::table('payments')->where('operation_key', $key)->exists());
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
                self::assertFalse(DB::table('payments')->where('operation_key', $key)->exists());
            } finally {
                $this->cleanup($fixture);
            }
        }
    }

    private function fixtures(): array
    {
        $marker = 'SFI-'.Str::uuid();

        return DB::transaction(function () use ($marker) {
            $actor = DB::table('users')->insertGetId([
                'name' => $marker, 'email' => $marker.'@example.invalid', 'password' => 'not-a-login-hash',
                'role' => 'ADMIN', 'active' => true,
            ]);
            $customers = $connections = $fees = [];
            for ($i = 0; $i < 2; $i++) {
                $customers[] = $customer = DB::table('customers')->insertGetId([
                    'customer_number' => 'SFI-'.rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
                    'name' => $marker, 'status' => 'ACTIVE',
                ]);
                $connections[] = $connection = DB::table('connections')->insertGetId([
                    'customer_id' => $customer, 'connection_number' => 'SFI-'.$customer, 'status' => 'ACTIVE',
                ]);
                $fees[] = DB::table('service_fees')->insertGetId([
                    'connection_id' => $connection, 'standard_fee' => '0.30', 'piping_fee' => '0.00',
                    'assessed_at' => '2026-10-12', 'created_by' => $actor,
                ]);
            }

            return compact('marker', 'actor', 'customers', 'connections', 'fees');
        });
    }

    private function cleanup(array $fixture): void
    {
        // Children must be stopped and reaped before deleting their UUID-owned committed fixtures.
        DB::transaction(function () use ($fixture) {
            $owners = DB::table('customers')->whereIn('id', $fixture['customers'])->orderBy('id')->lockForUpdate()->get();
            self::assertCount(2, $owners);
            foreach ($owners as $owner) {
                self::assertSame($fixture['marker'], $owner->name, 'Cleanup may only touch this test\'s owners.');
            }
            self::assertSame($fixture['marker'], DB::table('users')->where('id', $fixture['actor'])->value('name'));
            $paymentIds = DB::table('payment_allocations')->whereIn('service_fee_id', $fixture['fees'])->pluck('payment_id');
            DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', DB::table('payment_allocations')->whereIn('payment_id', $paymentIds)->select('id'))->delete();
            DB::table('payment_allocations')->whereIn('payment_id', $paymentIds)->delete();
            DB::table('payments')->whereIn('id', $paymentIds)->delete();
            DB::table('service_fees')->whereIn('id', $fixture['fees'])->delete();
            DB::table('connections')->whereIn('id', $fixture['connections'])->delete();
            DB::table('customers')->whereIn('id', $fixture['customers'])->where('name', $fixture['marker'])->delete();
            DB::table('users')->where('id', $fixture['actor'])->where('name', $fixture['marker'])->delete();
        });
        self::assertFalse(DB::table('customers')->where('name', $fixture['marker'])->exists());
        self::assertFalse(DB::table('users')->where('id', $fixture['actor'])->exists());
    }

    private function startWorker(array $fixture, int $index, string $key, bool $hold): stdClass
    {
        $request = json_encode([
            'connection' => $this->connection, 'fee' => $fixture['fees'][$index], 'customer' => $fixture['customers'][$index],
            'actor' => $fixture['actor'], 'marker' => $fixture['marker'], 'key' => $key,
            'recovery_key' => (string) Str::uuid(), 'hold' => $hold,
        ], JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = @proc_open([PHP_BINARY, __DIR__.'/ServiceFeePaymentIdempotencyWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            $this->markTestSkipped('Unable to spawn the independent PHP worker.');
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        try {
            foreach ([1, 2] as $pipe) {
                stream_set_blocking($pipes[$pipe], false);
            }
            if (fwrite($pipes[0], $request) !== strlen($request) || ! fflush($pipes[0])) {
                throw new RuntimeException('Unable to send explicit test DB settings to the worker.');
            }
        } catch (Throwable $exception) {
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
        if (proc_get_status($worker->process)['running']) {
            proc_terminate($worker->process, 9);
        }
        foreach ($worker->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($worker->process);
    }
}
