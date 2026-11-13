<?php

namespace Tests\Unit;

use App\Models\Connection;
use App\Queries\CollectionsWorklist;
use App\Services\BillingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccountSnapshotTestCase;

class DiscoveryArchitectureTest extends AccountSnapshotTestCase
{
    private ?string $discoveryOwnedPeriod = null;

    protected function tearDown(): void
    {
        try {
            if (isset($this->fixture)) {
                DB::table('tariff_brackets')->where('tariff_schedule_id', $this->fixture->tariff)->delete();
            }
            if ($this->discoveryOwnedPeriod !== null) {
                DB::table('billing_periods')->where('period', $this->discoveryOwnedPeriod)->delete();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_independent_customers_can_bill_without_waiting_on_one_shared_tariff(): void
    {
        $this->discoveryIndependentBilling(true);
    }

    public function test_first_month_initialization_does_not_block_a_different_customers_bill(): void
    {
        $this->discoveryIndependentBilling(false);
    }

    private function discoveryIndependentBilling(bool $prepared): void
    {
        $period = CarbonImmutable::parse(DB::table('tariff_schedules')->where('id', $this->fixture->tariff)->value('effective_from'))->startOfMonth();
        $this->discoveryOwnedPeriod = $period->toDateString();
        self::assertFalse(DB::table('billing_periods')->where('period', $this->discoveryOwnedPeriod)->exists());
        if ($prepared) {
            DB::table('billing_periods')->insert(['period' => $this->discoveryOwnedPeriod, 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('tariff_schedules')->where('id', $this->fixture->tariff)->update([
            'effective_from' => $period->toDateString(), 'effective_to' => $period->endOfMonth()->toDateString(),
        ]);
        DB::table('tariff_brackets')->insert(['tariff_schedule_id' => $this->fixture->tariff,
            'min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
        $connections = [$this->fixture->connection($this->fixture->customer), $this->fixture->connection($this->fixture->createCustomer())];
        DB::table('meter_installations')->whereIn('connection_id', $connections)->update(['installed_at' => $period->toDateString()]);
        $installations = DB::table('meter_installations')->whereIn('connection_id', $connections)->orderBy('id')->pluck('id')->all();
        $workers = [];
        try {
            $workers[] = $first = $this->discoveryStart($installations[0], $period->toDateString(), true);
            $this->discoveryEvent($first, 'starting');
            $holding = $this->discoveryEvent($first, 'holding');
            $workers[] = $second = $this->discoveryStart($installations[1], $period->toDateString(), false);
            $starting = $this->discoveryEvent($second, 'starting');
            self::assertNotSame($holding['pid'], $starting['pid']);
            $blocked = null;
            $deadline = microtime(true) + 2;
            do {
                $blocked = DB::selectOne("SELECT query, wait_event FROM pg_stat_activity WHERE pid = ? AND ? = ANY(pg_blocking_pids(pid)) AND wait_event_type = 'Lock'", [$starting['pid'], $holding['pid']]);
                if ($blocked !== null || ! proc_get_status($second->process)['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            fwrite(STDOUT, "\nDISCOVERY shared billing prepared_period=".(int) $prepared.': holder='.$holding['pid'].' waiter='.$starting['pid'].' blocking_query='.($blocked->query ?? 'none')."\n");
            fwrite($first->pipes[0], "release\n");
            fflush($first->pipes[0]);
            $this->discoveryEvent($first, 'done');
            $this->discoveryEvent($second, 'done');
            if ($blocked !== null) {
                self::assertStringContainsString($prepared ? 'tariff_schedules' : 'billing_periods', $blocked->query);
            }
            self::assertNull($blocked, 'Different customers blocked on shared billing metadata; adding billing workers cannot parallelize this critical section.');
        } finally {
            foreach ($workers as $worker) {
                $this->discoveryStop($worker);
            }
        }
    }

    public function test_status_history_query_count_stays_bounded_as_the_billing_gap_grows(): void
    {
        $connection = $this->fixture->connection($this->fixture->customer);
        $this->fixture->bill($connection, '2024-01-01', '100', '2024-02-02 09:00:00');
        $model = Connection::findOrFail($connection);
        [$short, $shortQueries] = $this->capture(fn () => app(BillingService::class)->monthsCovered($model, CarbonImmutable::parse('2024-03-01')));
        [$long, $longQueries] = $this->capture(fn () => app(BillingService::class)->monthsCovered($model, CarbonImmutable::parse('2026-01-01')));
        fwrite(STDOUT, "\nDISCOVERY billing gap: 2 months=".count($shortQueries).' queries; 24 months='.count($longQueries)." queries\n");
        self::assertSame(2, $short);
        self::assertSame(24, $long);
        self::assertLessThanOrEqual(count($shortQueries) + 1, count($longQueries), 'Status history should be loaded once, not once per absent month.');
    }

    public function test_one_account_collection_decision_does_not_materialize_other_overdue_accounts(): void
    {
        $target = $this->fixture->customer;
        // Forty overdue accounts with a year of bills: asking about one should scope the base query.
        for ($account = 0; $account < 40; $account++) {
            $customer = $account === 0 ? $target : $this->fixture->createCustomer();
            $connection = $this->fixture->connection($customer);
            for ($month = 1; $month <= 12; $month++) {
                $period = sprintf('2024-%02d-01', $month);
                $this->fixture->bill($connection, $period, '100', $period.' 09:00:00');
            }
        }
        config(['billing.collections.disconnect_min_arrears' => '1000', 'billing.collections.disconnect_after_days' => 30]);
        [$due, $queries] = $this->capture(fn () => app(CollectionsWorklist::class)->isDue($target->id));
        self::assertTrue($due);
        $candidates = DB::select($queries[0]['query'], $queries[0]['bindings']);
        fwrite(STDOUT, "\nDISCOVERY one account collections: candidate rows=".count($candidates).'; SQL statements='.count($queries).'; requested customer='.$target->id."\n");
        self::assertCount(1, $candidates, 'A one-account collections decision queried every overdue account before applying its outer customer predicate.');
    }

    private function discoveryStart(int $installation, string $period, bool $hold): object
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/DiscoveryArchitectureWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new \RuntimeException('Cannot spawn discovery worker.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        fwrite($pipes[0], json_encode(['configuration' => $this->configuration, 'installation' => $installation,
            'period' => $period, 'hold' => $hold, 'actor' => $this->fixture->actor, 'marker' => $this->fixture->marker], JSON_THROW_ON_ERROR)."\n");
        fflush($pipes[0]);

        return (object) ['process' => $process, 'pipes' => $pipes, 'buffer' => '', 'error' => ''];
    }

    private function discoveryEvent(object $worker, string $wanted): array
    {
        $deadline = microtime(true) + 10;
        do {
            $worker->buffer .= stream_get_contents($worker->pipes[1]);
            $worker->error .= stream_get_contents($worker->pipes[2]);
            while (($newline = strpos($worker->buffer, "\n")) !== false) {
                $line = substr($worker->buffer, 0, $newline);
                $worker->buffer = substr($worker->buffer, $newline + 1);
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($event['event'] ?? '') === $wanted) {
                    return $event;
                }
            }
            if (feof($worker->pipes[1])) {
                throw new \RuntimeException('Discovery worker exited awaiting '.$wanted.': '.$worker->error);
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new \RuntimeException('Discovery worker timeout '.$wanted.': '.$worker->error);
    }

    private function discoveryStop(object $worker): void
    {
        if (proc_get_status($worker->process)['running']) {
            proc_terminate($worker->process, 9);
        }
        foreach ($worker->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($worker->process);
    }
}
