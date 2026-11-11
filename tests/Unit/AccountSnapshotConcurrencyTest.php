<?php

namespace Tests\Unit;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\AccountSnapshotTestCase;

final class AccountSnapshotConcurrencyTest extends AccountSnapshotTestCase
{
    public static function snapshotReads(): array
    {
        return array_map(fn ($kind) => [$kind], ['summary', 'balance', 'batch', 'first-page', 'later-page', 'empty-page']);
    }

    #[DataProvider('snapshotReads')]
    public function test_a_committed_writer_between_the_first_read_and_return_cannot_mix_snapshots(string $kind): void
    {
        // @phpstan-ignore notIdentical.alwaysFalse (Process functions may be disabled by PHP configuration at runtime.)
        if (count(array_filter(['proc_open', 'proc_terminate'], 'is_callable')) !== 2 || ! is_executable(PHP_BINARY)) {
            $this->markTestSkipped('Requires PHP process spawning with proc_open/proc_terminate.');
        }
        $customer = $this->fixture->customer;
        $connectionId = $this->fixture->connection($customer);
        $time = '2026-01-01 10:00:00';
        $bill = $this->fixture->bill($connectionId, '2026-01-01', '10.00', $time);
        $payment = $this->fixture->payment($customer, $connectionId, '2.00', $time);
        $allocation = $this->fixture->allocate($payment, $bill, '1.00');
        $this->fixture->adjustment($customer, 'OPENING_BALANCE', '1.00', '2026-01-01', $time);
        $this->fixture->adjustment($customer, 'CREDIT_ADJUSTMENT', '0.50', '2026-01-01', $time);
        $empty = $this->fixture->createCustomer();
        $read = fn () => match ($kind) {
            'summary' => $this->service->summary($customer),
            'balance' => $this->service->accountBalance($customer),
            'batch' => $this->service->accountBalances([$empty->id, $customer->id, $customer->id])->all(),
            default => (function () use ($kind, $customer): array {
                $page = $this->page($customer, match ($kind) {
                    'first-page' => 1, 'later-page' => 2, default => 9,
                }, 3);

                return ['total' => $page->total(), 'rows' => $page->items()];
            })(),
        };
        self::assertSame('read committed', DB::selectOne('SHOW transaction_isolation')->transaction_isolation);
        self::assertSame(0, DB::connection()->transactionLevel());
        $before = $read();
        $parentPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $writer = $this->startWriter(compact('bill', 'payment', 'allocation'));
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $fired = false;
        try {
            $ready = $this->event($writer, 'ready');
            self::assertNotSame($parentPid, $ready['pid'], 'Mutation must use an independent committed backend.');
            // Clone the dispatcher so the hook cannot leak into another test or cleanup.
            $localDispatcher = clone $dispatcher;
            $connection->setEventDispatcher($localDispatcher);
            $localDispatcher->listen(QueryExecuted::class, function (QueryExecuted $query) use ($writer, &$fired): void {
                if ($fired || ! preg_match('/^\s*select\b/i', $query->sql)) {
                    return;
                }
                $fired = true;
                // The old six-/four-/two-statement implementations continue reading
                // after this commit; a single statement has already read all values.
                fwrite($writer->pipes[0], "commit\n");
                fflush($writer->pipes[0]);
                $this->event($writer, 'committed');
            });
            [$observed, $queries] = $this->capture($read);
            $connection->setEventDispatcher($dispatcher);
            self::assertTrue($fired);
            self::assertCount(1, $queries, 'Each result must be a single-statement snapshot.');
            self::assertSame($before, $observed, 'Never combine pre-commit totals/counts with post-commit amounts/rows.');
            $after = $read();
            self::assertNotSame($before, $after, 'A subsequent snapshot must see the committed changes.');
            self::assertSame([
                'total_billed' => '30.00', 'total_payments_received' => '7.00', 'total_allocated' => '5.00',
                'unallocated_credit' => '2.00', 'total_outstanding' => '25.00', 'service_fee_outstanding' => '0.00', 'account_balance' => '24.50',
            ], $this->service->summary($customer));
            self::assertSame($this->fixture->expectedLedger($customer), $this->fullLedger($customer));
            $this->finish($writer);
        } finally {
            $connection->setEventDispatcher($dispatcher);
            // Reap before fixture deletion, including failed assertions/timeouts.
            $this->stop($writer);
        }
    }

    private function startWriter(array $ids): stdClass
    {
        $request = json_encode($ids + [
            'configuration' => $this->configuration, 'customer' => $this->fixture->customer->id,
            'actor' => $this->fixture->actor, 'marker' => $this->fixture->marker,
        ], JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = proc_open([PHP_BINARY, dirname(__DIR__).'/Support/AccountSnapshotWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start the independent snapshot writer.');
        }
        $writer = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => ''];
        try {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            if (fwrite($pipes[0], $request) !== strlen($request) || ! fflush($pipes[0])) {
                throw new RuntimeException('Cannot send explicit DB configuration to snapshot writer.');
            }
        } catch (\Throwable $exception) {
            $this->stop($writer);
            throw $exception;
        }

        return $writer;
    }

    private function event(stdClass $writer, string $wanted): array
    {
        $deadline = microtime(true) + 12;
        do {
            $writer->stdout .= stream_get_contents($writer->pipes[1]);
            $writer->stderr .= stream_get_contents($writer->pipes[2]);
            while (($newline = strpos($writer->stdout, "\n")) !== false) {
                $line = substr($writer->stdout, 0, $newline);
                $writer->stdout = substr($writer->stdout, $newline + 1);
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($event['event'] === $wanted) {
                    return $event;
                }
            }
            if (feof($writer->pipes[1])) {
                throw new RuntimeException('Writer exited before '.$wanted.': '.$writer->stderr);
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Writer timed out waiting for '.$wanted.': '.$writer->stderr);
    }

    private function finish(stdClass $writer): void
    {
        $deadline = microtime(true) + 3;
        do {
            $status = proc_get_status($writer->process);
            if (! $status['running']) {
                $writer->stderr .= stream_get_contents($writer->pipes[2]);
                self::assertSame(0, $status['exitcode'], $writer->stderr);

                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('Snapshot writer did not exit within three seconds.');
    }

    private function stop(stdClass $writer): void
    {
        if (! is_resource($writer->process)) {
            return;
        }
        if (proc_get_status($writer->process)['running']) {
            proc_terminate($writer->process, 9);
        }
        foreach ($writer->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($writer->process);
    }
}
