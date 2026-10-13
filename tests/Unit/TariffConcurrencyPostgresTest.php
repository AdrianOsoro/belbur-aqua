<?php

namespace Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\TestCase;
use Throwable;

require_once __DIR__.'/TariffConcurrencyWorker.php';

/** Existing-schema integration tests: committed owned fixtures, no RefreshDatabase or migrations. */
class TariffConcurrencyPostgresTest extends TestCase
{
    private array $connection;

    protected function setUp(): void
    {
        $env = fn (string $name) => $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($env('DB_CONNECTION') !== 'pgsql' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires PostgreSQL and pdo_pgsql.');
        }
        if (! is_callable('proc_open') || ! is_callable('proc_terminate') || ! is_executable(PHP_BINARY)) {
            $this->markTestSkipped('Requires PHP process spawning with proc_open/proc_terminate.');
        }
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
        self::assertNotNull(DB::selectOne(<<<'SQL'
            SELECT conname FROM pg_constraint
            WHERE conrelid = 'tariff_schedules'::regclass
              AND conname = 'tariff_schedules_period_non_overlap' AND contype = 'x'
            SQL), 'Apply the tariff exclusion migration to the test database serially before running these tests.');
    }

    public function createApplication(): Application
    {
        return \Tests\TariffConcurrency\boot($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            DB::disconnect();
        }
        parent::tearDown();
    }

    public static function overlappingPeriods(): array
    {
        return [
            'different month starts overlapping within the period' => [1],
            'different starts sharing the inclusive endpoint' => [2],
            'duplicate start date' => [0],
        ];
    }

    #[DataProvider('overlappingPeriods')]
    public function test_overlapping_creates_reject_the_race_after_rollback_and_allow_another_create(int $secondStart): void
    {
        $fixture = $this->fixtures();
        $workers = [];
        try {
            $workers[] = $first = $this->startWorker($fixture, 'first', 0, 2, true, endAtMonthStart: true);
            $holding = $this->event($first, 'holding');
            $workers[] = $second = $this->startWorker($fixture, 'second', $secondStart, 3, false, true);
            $prechecked = $this->event($second, 'prechecked');
            $this->assertIndependentBackends($holding['pid'], $prechecked['pid']);
            $this->assertInsertBlockedBy($prechecked['pid'], $holding['pid']);

            $this->release($first, 'commit');
            $winner = $this->event($first, 'done');
            $loser = $this->event($second, 'done');
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }

            self::assertSame('created', $winner['status']);
            self::assertSame(2, $winner['brackets']);
            self::assertSame('rejected', $loser['status']);
            self::assertSame([
                'effectiveFrom' => ['This tariff period overlaps an existing tariff schedule.'],
            ], $loser['errors']);
            self::assertSame(1, $loser['transaction_level_after_rejection']);
            self::assertSame(1, $loser['connection_alive']);
            self::assertSame(2, $loser['recovery_brackets']);
            self::assertSame(0, $winner['transaction_level']);
            self::assertSame(0, $loser['transaction_level']);
            $this->assertOwnedRows($fixture, [$winner['id'], $loser['recovery_id']]);
            self::assertFalse(DB::table('tariff_schedules')->where('name', $fixture['marker'].' second')->exists());
        } finally {
            $this->stopWorkersAndCleanup($workers, $fixture);
        }
    }

    public function test_adjacent_next_month_periods_commit_without_waiting_for_the_first_transaction(): void
    {
        $fixture = $this->fixtures();
        $workers = [];
        try {
            $workers[] = $first = $this->startWorker($fixture, 'first', 0, 1, true);
            $holding = $this->event($first, 'holding');
            $workers[] = $second = $this->startWorker($fixture, 'second', 2, 3, false);
            $prechecked = $this->event($second, 'prechecked');
            $this->assertIndependentBackends($holding['pid'], $prechecked['pid']);
            // The disjoint insert must finish while the first transaction is still open.
            $adjacent = $this->event($second, 'done');
            $this->finishWorker($second);
            self::assertSame('created', $adjacent['status']);
            self::assertFalse(DB::table('tariff_schedules')->where('id', $holding['id'])->exists());
            self::assertTrue(DB::table('tariff_schedules')->where('id', $adjacent['id'])->exists());

            $this->release($first, 'commit');
            $winner = $this->event($first, 'done');
            $this->finishWorker($first);
            self::assertSame('created', $winner['status']);
            self::assertSame(0, $winner['transaction_level']);
            self::assertSame(0, $adjacent['transaction_level']);
            $this->assertOwnedRows($fixture, [$winner['id'], $adjacent['id']]);
        } finally {
            $this->stopWorkersAndCleanup($workers, $fixture);
        }
    }

    public function test_rolling_back_the_competing_schedule_allows_the_waiting_overlapping_create(): void
    {
        $fixture = $this->fixtures();
        $workers = [];
        try {
            $workers[] = $first = $this->startWorker($fixture, 'first', 0, 2, true);
            $holding = $this->event($first, 'holding');
            $workers[] = $second = $this->startWorker($fixture, 'second', 1, 3, false);
            $prechecked = $this->event($second, 'prechecked');
            $this->assertIndependentBackends($holding['pid'], $prechecked['pid']);
            $this->assertInsertBlockedBy($prechecked['pid'], $holding['pid']);

            $this->release($first, 'rollback');
            $rolledBack = $this->event($first, 'done');
            $created = $this->event($second, 'done');
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }
            self::assertSame('rolled_back', $rolledBack['status']);
            self::assertSame('created', $created['status']);
            self::assertSame(0, $rolledBack['transaction_level']);
            self::assertSame(0, $created['transaction_level']);
            self::assertFalse(DB::table('tariff_schedules')->where('id', $rolledBack['id'])->exists());
            self::assertFalse(DB::table('tariff_brackets')->where('tariff_schedule_id', $rolledBack['id'])->exists());
            $this->assertOwnedRows($fixture, [$created['id']]);
        } finally {
            $this->stopWorkersAndCleanup($workers, $fixture);
        }
    }

    private function fixtures(): array
    {
        return DB::transaction(function () {
            $marker = 'TariffConcurrency-'.Str::uuid();
            $actor = DB::table('users')->insertGetId([
                'name' => $marker, 'email' => $marker.'@example.invalid', 'password' => 'not-a-login-hash',
                'role' => 'ADMIN', 'active' => true,
            ]);
            // Stay before every existing schedule, including open-ended ones; never alter shared fixtures.
            $earliest = DB::table('tariff_schedules')->min('effective_from') ?? '2027-01-01';
            $base = CarbonImmutable::parse($earliest)->startOfMonth()->subMonths(8);

            return compact('marker', 'actor', 'base');
        });
    }

    private function assertIndependentBackends(int $first, int $second): void
    {
        $parent = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        self::assertNotSame($first, $second);
        self::assertNotSame($parent, $first);
        self::assertNotSame($parent, $second);
    }

    private function assertInsertBlockedBy(int $waiting, int $holding): void
    {
        $deadline = microtime(true) + 5;
        do {
            $blocked = DB::selectOne(<<<'SQL'
                SELECT query FROM pg_stat_activity
                WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'
                SQL, [$waiting, $holding]);
            if ($blocked !== null) {
                self::assertStringContainsString('insert into "tariff_schedules"', strtolower($blocked->query));

                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::fail('The second insert must visibly wait on the first PostgreSQL backend after passing its precheck.');
    }

    private function assertOwnedRows(array $fixture, array $ids): void
    {
        $schedules = DB::table('tariff_schedules')->where('created_by', $fixture['actor'])->orderBy('id')->get();
        sort($ids);
        self::assertSame($ids, $schedules->pluck('id')->all());
        foreach ($ids as $id) {
            self::assertSame(2, DB::table('tariff_brackets')->where('tariff_schedule_id', $id)->count());
        }
    }

    private function stopWorkersAndCleanup(array $workers, array $fixture): void
    {
        try {
            foreach ($workers as $worker) {
                $this->stopWorker($worker);
            }
        } finally {
            DB::transaction(function () use ($fixture) {
                $owner = DB::table('users')->where('id', $fixture['actor'])->lockForUpdate()->first();
                self::assertSame($fixture['marker'], $owner?->name, 'Cleanup must only touch our UUID owner.');
                $tariffs = DB::table('tariff_schedules')->where('created_by', $fixture['actor'])->select('id');
                DB::table('tariff_brackets')->whereIn('tariff_schedule_id', $tariffs)->delete();
                DB::table('tariff_schedules')->where('created_by', $fixture['actor'])->delete();
                DB::table('users')->where('id', $fixture['actor'])->where('name', $fixture['marker'])->delete();
            });
            self::assertFalse(DB::table('users')->where('id', $fixture['actor'])->exists());
            self::assertFalse(DB::table('tariff_schedules')->where('created_by', $fixture['actor'])->exists());
        }
    }

    private function startWorker(array $fixture, string $label, int $from, int $to, bool $hold, bool $recover = false, bool $endAtMonthStart = false): stdClass
    {
        $end = $fixture['base']->addMonths($to);
        $request = [
            'connection' => $this->connection, 'actor' => $fixture['actor'], 'marker' => $fixture['marker'],
            'label' => $label, 'from' => $fixture['base']->addMonths($from)->toDateString(),
            'to' => ($endAtMonthStart ? $end : $end->endOfMonth())->toDateString(), 'hold' => $hold,
        ];
        if ($recover) {
            $request['recovery'] = [
                'from' => $fixture['base']->addMonths(5)->toDateString(),
                'to' => $fixture['base']->addMonths(5)->endOfMonth()->toDateString(),
            ];
        }
        $input = json_encode($request, JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = @proc_open([PHP_BINARY, __DIR__.'/TariffConcurrencyWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2),
            ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new RuntimeException('proc_open could not spawn the tariff worker.');
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        try {
            foreach ([1, 2] as $index) {
                stream_set_blocking($pipes[$index], false);
            }
            if (fwrite($pipes[0], $input) !== strlen($input) || ! fflush($pipes[0])) {
                throw new RuntimeException('Unable to send explicit test DB configuration to worker.');
            }
        } catch (Throwable $exception) {
            $this->stopWorker($worker);
            throw $exception;
        }

        return $worker;
    }

    private function release(stdClass $worker, string $command): void
    {
        self::assertSame(strlen($command) + 1, fwrite($worker->pipes[0], $command."\n"));
        self::assertTrue(fflush($worker->pipes[0]));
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
                if ($event['event'] === 'done') {
                    throw new RuntimeException('Worker finished before '.$wanted.': '.$line);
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
