<?php

namespace Tests\Unit;

use App\Models\Customer;
use App\Models\User;
use App\Mpesa\MpesaPayments;
use App\Queries\CashUp;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;
use Tests\Support\AccountSnapshotDatabase;
use Tests\TestCase;

// No RefreshDatabase: workers need committed synthetic fixtures. Requires the owned disposable runner.
final class DiscoveryMoneyConcurrencyTest extends TestCase
{
    private array $configuration;

    protected function setUp(): void
    {
        $this->configuration = AccountSnapshotDatabase::configuration();
        parent::setUp();
        // Real multi-process races need the owned disposable runner (tests/Support/isolated_postgres.py):
        // skipped in the ordinary suite and CI rather than failing there.
        if (getenv('BELBUR_ISOLATED_ROOT') !== base_path()) {
            self::markTestSkipped('Run the discovery money races with tests/Support/isolated_postgres.py.');
        }
        self::assertSame(0, DB::connection()->transactionLevel());
        config(['sms.send.payment_received' => false, 'mpesa.c2b.auto_record' => false]);
    }

    public function createApplication(): Application
    {
        return AccountSnapshotDatabase::boot($this->configuration);
    }

    public function test_two_cash_deposits_validated_on_distinct_backends_cannot_overbank_the_drawer(): void
    {
        $fixture = $this->fixture();
        $workers = [];
        try {
            $workers[] = $a = $this->start($fixture, 'cash', 1);
            $first = $this->event($a, 'validated');
            $workers[] = $b = $this->start($fixture, 'cash', 2);
            $second = $this->event($b, 'cash_attempt');
            self::assertNotSame($first['pid'], $second['pid']);
            self::assertGreaterThan(0, $first['transaction_level']);
            // The second deposit cannot validate against the same drawer while the first is undecided: it
            // visibly waits on the cashbook lock held by the first backend.
            $blocked = null;
            $deadline = microtime(true) + 6;
            do {
                $blocked = DB::selectOne("SELECT query FROM pg_stat_activity WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'", [$second['pid'], $first['pid']]);
                if ($blocked !== null) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($blocked, 'The second deposit must wait for the first to finish before checking the drawer.');
            self::assertStringContainsString('belbur-cashbook', $blocked->query);
            self::assertSame(0, DB::table('cash_deposits')->where('recorded_by', $fixture['actor'])->count());
            $this->release($a);
            $one = $this->event($a, 'done');
            // Released, it reads the drawer after the first deposit and is refused (only KES 200 is left).
            $two = $this->event($b, 'done');
            $deposits = DB::table('cash_deposits')->where('recorded_by', $fixture['actor'])->sum('amount');
            $cash = app(CashUp::class)->day(CarbonImmutable::parse('2026-11-13'))['cashOnHand'];
            fwrite(STDOUT, "\nDISCOVERY_MONEY_CONCURRENCY ".json_encode(['scenario' => 'double_cash_deposit', 'workers' => [$one, $two], 'deposits' => $deposits, 'cash_on_hand' => $cash])."\n");
            self::assertLessThanOrEqual(1, count(array_filter([$one, $two], fn ($result) => $result['outcome'] === 'recorded')), 'Two KES 800 deposits must not both pass against KES 1,000 cash.');
        } finally {
            foreach ($workers as $worker) {
                $this->stop($worker);
            }
            $this->cleanup($fixture);
        }
    }

    public function test_split_and_same_receipt_entry_have_no_customer_reference_lock_cycle(): void
    {
        $fixture = $this->fixture();
        $workers = [];
        try {
            $workers[] = $split = $this->start($fixture, 'split', 1);
            $holding = $this->event($split, 'first_share_inserted');
            $workers[] = $entry = $this->start($fixture, 'same_ref', 2);
            $waiting = $this->event($entry, 'reference_attempt');
            self::assertNotSame($holding['pid'], $waiting['pid']);
            $blocked = null;
            $deadline = microtime(true) + 6;
            do {
                $blocked = DB::selectOne("SELECT query FROM pg_stat_activity WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'", [$waiting['pid'], $holding['pid']]);
                if ($blocked !== null) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertNotNull($blocked, 'The second backend must demonstrably hold customer B while waiting for the split receipt lock.');
            self::assertStringContainsString('pg_advisory_xact_lock', $blocked->query);
            $this->release($split);
            $one = $this->event($split, 'done');
            $two = $this->event($entry, 'done');
            fwrite(STDOUT, "\nDISCOVERY_MONEY_CONCURRENCY ".json_encode(['scenario' => 'split_reference_cycle', 'observed_reference_wait' => true, 'workers' => [$one, $two], 'live_total' => MpesaPayments::liveTotal($fixture['code'])])."\n");
            self::assertNotContains('40P01', array_column([$one, $two], 'sqlstate'), 'Business conflict must not become a PostgreSQL deadlock/HTTP 500.');
        } finally {
            foreach ($workers as $worker) {
                $this->stop($worker);
            }
            $this->cleanup($fixture);
        }
    }

    private function fixture(): array
    {
        $marker = 'DISC-MONEY-'.bin2hex(random_bytes(8));
        $actor = DB::table('users')->insertGetId(['name' => $marker, 'email' => $marker.'@example.invalid', 'password' => 'not-a-login-hash', 'role' => 'ADMIN', 'active' => true]);
        $customers = [];
        for ($i = 0; $i < 2; $i++) {
            $customers[] = DB::table('customers')->insertGetId(['customer_number' => 'DC-'.bin2hex(random_bytes(8)), 'name' => $marker, 'status' => 'ACTIVE']);
        }
        app(PaymentService::class)->recordAndAllocate(Customer::query()->findOrFail($customers[0]), null, '1000.00', 'CASH', CarbonImmutable::parse('2026-11-12'), User::query()->findOrFail($actor));
        $code = 'DC'.strtoupper(bin2hex(random_bytes(4)));
        $receipt = app(MpesaPayments::class)->receiveNotification(['TransID' => $code, 'TransAmount' => '1000.00', 'TransTime' => '20261112100000'])->id;

        return compact('marker', 'actor', 'customers', 'code', 'receipt');
    }

    private function start(array $fixture, string $mode, int $index): stdClass
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/DiscoveryMoneyWorker.php')], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to spawn independent discovery worker.');
        }
        foreach ([1, 2] as $channel) {
            stream_set_blocking($pipes[$channel], false);
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        fwrite($pipes[0], json_encode($fixture + ['connection' => $this->configuration, 'mode' => $mode, 'index' => $index], JSON_THROW_ON_ERROR)."\n");
        fflush($pipes[0]);

        return $worker;
    }

    private function event(stdClass $worker, string $wanted): array
    {
        $deadline = microtime(true) + 22;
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
        throw new RuntimeException('Worker timeout before '.$wanted.': '.$worker->stderr);
    }

    private function release(stdClass $worker): void
    {
        fwrite($worker->pipes[0], "release\n");
        fflush($worker->pipes[0]);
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

    private function cleanup(array $fixture): void
    {
        self::assertSame($fixture['marker'], DB::table('users')->where('id', $fixture['actor'])->value('name'));
        foreach ($fixture['customers'] as $customer) {
            self::assertSame($fixture['marker'], DB::table('customers')->where('id', $customer)->value('name'));
        }
        DB::transaction(function () use ($fixture): void {
            DB::table('cash_deposits')->where('recorded_by', $fixture['actor'])->delete();
            DB::table('mpesa_transactions')->where('id', $fixture['receipt'])->delete();
            DB::table('payments')->whereIn('customer_id', $fixture['customers'])->delete();
            DB::table('customers')->whereIn('id', $fixture['customers'])->delete();
            DB::table('users')->where('id', $fixture['actor'])->delete();
        });
    }
}
