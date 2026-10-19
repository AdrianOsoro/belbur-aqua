<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerIdentityOutcome;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

// Committed synthetic audit evidence is intentionally retained until the owned cluster is removed.
// No RefreshDatabase, schema reset, trigger disabling or broad fixture deletion is permitted.
final class CustomerIdentityExecutionPostgresTest extends TestCase
{
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('BELBUR_ISOLATED_ROOT') !== base_path()) {
            $this->markTestSkipped('Run identity worker races through test:isolated, never an existing database.');
        }
        self::assertSame('testing', app()->environment());
        self::assertSame('belbur_aqua_test', DB::selectOne('SELECT current_database() AS name')->name);
        self::assertNotSame('5432', (string) config('database.connections.'.config('database.default').'.port'));
        self::assertSame(0, DB::connection()->transactionLevel());
        self::assertTrue(is_callable('proc_open') && is_callable('proc_terminate'));
        config(['customer-imports.identity_execution_enabled' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $this->stop($worker);
        }
        parent::tearDown();
    }

    private function fixture(bool $changed = false, bool $samePlan = false): array
    {
        $marker = 'Synthetic identity race '.Str::uuid();
        $legacy = 'SYN-'.Str::uuid();
        $actor = User::factory()->create(['name' => $marker, 'role' => 'ADMIN', 'active' => true]);
        $plans = $approvals = [];
        foreach ([0, 1] as $index) {
            if ($index === 1 && $samePlan) {
                $plans[] = $plans[0];
                $approvals[] = $approvals[0];

                continue;
            }
            $upload = CustomerImportFixture::csv([[
                'CustomerID' => $legacy, 'Name' => $marker.($changed && $index === 1 ? ' changed' : ''), 'Phone' => '0700000444',
            ]]);
            try {
                $batch = app(CustomerImportPreview::class)->stage($upload, $actor);
            } finally {
                unlink($upload->getPathname());
            }
            $plan = app(CustomerIdentityPlanning::class)->prepare($batch, $actor, 'ACTIVE');
            $plans[] = $plan;
            $approvals[] = app(CustomerIdentityExecution::class)->approve($plan, $actor, $plan->plan_hash, 'Synthetic concurrency approval; identity only.', true);
        }

        return compact('marker', 'legacy', 'actor', 'plans', 'approvals');
    }

    #[DataProvider('races')]
    public function test_competing_executors_have_distinct_backends_observed_locks_and_no_duplicate_customer(bool $changed, bool $samePlan): void
    {
        $fixture = $this->fixture($changed, $samePlan);
        $before = $this->domainCounts();
        $first = $this->start($fixture, 0, 'created');
        $held = $this->event($first, 'held');
        self::assertGreaterThan(0, $held['level']);
        $second = $this->start($fixture, 1, 'none');
        $attempting = $this->event($second, 'attempting');
        self::assertNotSame($held['pid'], $attempting['pid']);
        self::assertNotSame((int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $held['pid']);
        $waiting = null;
        $deadline = microtime(true) + 5;
        do {
            $waiting = DB::selectOne("SELECT query FROM pg_stat_activity WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'", [$attempting['pid'], $held['pid']]);
            if ($waiting !== null) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::assertNotNull($waiting, 'A competing executor must visibly wait, not merely finish sequentially.');
        self::assertStringContainsString('pg_advisory_xact_lock', $waiting->query);
        fwrite($first->pipes[0], "release\n");
        fflush($first->pipes[0]);
        $winner = $this->event($first, 'done');
        $retry = $this->event($second, 'done');
        foreach ([$winner, $retry] as $result) {
            self::assertSame(0, $result['level']);
            self::assertSame(1, $result['probe']);
        }
        self::assertSame(1, $winner['counts']['created']);
        self::assertSame(1, $retry['counts'][$samePlan ? 'created' : ($changed ? 'conflict' : 'identical_retry')]);
        self::assertSame(1, Customer::query()->where('legacy_customer_id', $fixture['legacy'])->count());
        $customer = Customer::query()->where('legacy_customer_id', $fixture['legacy'])->sole();
        self::assertSame($fixture['marker'], $customer->name);
        self::assertTrue($customer->migration_hold);
        self::assertSame(1, CustomerIdentityBinding::query()->where('legacy_customer_id', $fixture['legacy'])->count());
        self::assertSame($samePlan ? 1 : 2, CustomerIdentityOutcome::query()->whereIn('run_id', array_map(fn ($plan) => $plan->id, $fixture['plans']))->count());
        self::assertSame($before, $this->domainCounts());
        $this->finish($first);
        $this->finish($second);
    }

    public static function races(): array
    {
        return ['identical different plans' => [false, false], 'changed payload different plans' => [true, false], 'same approved plan' => [false, true]];
    }

    public function test_killed_worker_rolls_back_customer_binding_and_outcome_and_approval_can_resume(): void
    {
        $fixture = $this->fixture();
        $worker = $this->start($fixture, 0, 'created');
        $this->event($worker, 'held');
        self::assertFalse(Customer::query()->where('legacy_customer_id', $fixture['legacy'])->exists());
        $this->stop($worker);
        $result = app(CustomerIdentityExecution::class)->execute($fixture['approvals'][0], $fixture['actor'], 1);
        self::assertSame(1, $result['created']);
        self::assertSame(0, $result['pending']);
        self::assertSame(1, CustomerIdentityBinding::query()->where('legacy_customer_id', $fixture['legacy'])->count());
    }

    public function test_native_identity_writer_winning_after_conflict_check_is_not_overwritten_and_unique_error_recovers(): void
    {
        $fixture = $this->fixture();
        $worker = $this->start($fixture, 0, 'checked');
        $this->event($worker, 'held');
        $native = Customer::query()->create(['legacy_customer_id' => $fixture['legacy'], 'name' => 'Synthetic native winner', 'phone' => null, 'status' => 'ACTIVE'])->fresh();
        $before = $native->getRawOriginal();
        fwrite($worker->pipes[0], "release\n");
        fflush($worker->pipes[0]);
        $result = $this->event($worker, 'done');
        self::assertSame(1, $result['counts']['conflict']);
        self::assertSame(0, $result['level']);
        self::assertSame(1, $result['probe']);
        self::assertSame($before, $native->fresh()->getRawOriginal());
        self::assertSame(0, CustomerIdentityBinding::query()->where('legacy_customer_id', $fixture['legacy'])->count());
        self::assertSame('EXISTING_CUSTOMER_ID', CustomerIdentityOutcome::query()->where('run_id', $fixture['plans'][0]->id)->sole()->code);
        $this->finish($worker);
    }

    private function domainCounts(): array
    {
        $counts = [];
        foreach (['connections', 'meters', 'meter_installations', 'meter_readings', 'connection_status_events', 'bills', 'payments', 'account_adjustments', 'payment_allocations', 'service_fees', 'service_fee_payments', 'reconnection_requests'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private function start(array $fixture, int $index, string $pause): stdClass
    {
        $connection = config('database.connections.'.config('database.default'));
        $connection['search_path'] = 'public';
        $connection['url'] = null;
        $request = json_encode(['connection' => $connection, 'approval' => $fixture['approvals'][$index]->id,
            'actor' => $fixture['actor']->id, 'marker' => $fixture['marker'], 'pause' => $pause], JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/CustomerIdentityExecutionWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not spawn required identity worker.');
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        $this->workers[] = $worker;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        self::assertSame(strlen($request), fwrite($pipes[0], $request));
        fflush($pipes[0]);

        return $worker;
    }

    private function event(stdClass $worker, string $wanted): array
    {
        $deadline = microtime(true) + 16;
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

    private function finish(stdClass $worker): void
    {
        $deadline = microtime(true) + 3;
        do {
            $status = proc_get_status($worker->process);
            if (! $status['running']) {
                $worker->stderr .= stream_get_contents($worker->pipes[2]);
                self::assertSame(0, $status['exitcode'], $worker->stderr);
                $this->stop($worker);

                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Identity worker failed to exit.');
    }

    private function stop(stdClass $worker): void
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
