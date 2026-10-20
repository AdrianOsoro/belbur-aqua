<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityImportSnapshot;
use App\Imports\Customers\CustomerIdentityLocalEnvironment;
use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerIdentityLocalAuthorization;
use App\Models\CustomerIdentityReconciliation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Tests\Support\AccountSnapshotFixture;
use Tests\Support\CustomerIdentityOwnedLocalDatabase;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

// Explicit isolated-runner selection only. All committed evidence survives until cluster removal.
// No RefreshDatabase, enclosing test transaction, fixture deletion or trigger disabling.
final class CustomerIdentityLocalPostgresTest extends TestCase
{
    private ?CustomerIdentityOwnedLocalDatabase $database = null;

    private array $workers = [];

    protected function setUp(): void
    {
        if (getenv('BELBUR_ISOLATED_ROOT') === false) {
            $this->markTestSkipped('Select CustomerIdentityLocalPostgresTest.php through test:isolated; never use an existing local database.');
        }
        CustomerIdentityOwnedLocalDatabase::assertRunner();
        parent::setUp();
        self::assertTrue(is_callable('proc_open') && is_callable('proc_terminate'));
        $this->database = CustomerIdentityOwnedLocalDatabase::open();
        app()->instance('env', 'local');
        config(['app.env' => 'local', 'customer-imports.identity_local_enabled' => true, 'customer-imports.identity_execution_enabled' => false]);
        // Real private source copies are retained in the owned checkout, not Storage::fake's reset directory.
        self::assertSame(base_path('storage/app/private/customer-imports'), config('filesystems.disks.customer-imports.root'));
        $this->assertAutocommit();
        self::assertNotSame(
            (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
            (int) $this->database->observer()->selectOne('SELECT pg_backend_pid() AS pid')->pid,
        );
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as $worker) {
                $this->stop($worker);
            }
        } finally {
            try {
                $this->database?->close();
                if (isset($this->app)) {
                    app()->instance('env', 'testing');
                    config(['app.env' => 'testing']);
                }
            } finally {
                parent::tearDown();
            }
        }
    }

    public function test_killing_the_second_in_flight_item_keeps_one_committed_identity_and_resumes_only_exact_selected_pending_items(): void
    {
        $fixture = $this->fixture();
        [$first, $second] = $fixture['selected'];
        $worker = $this->start($fixture, 'outcome', $second);
        $this->held($worker, $second, 'outcome', 2);

        // The worker sees two complete triples; this independent autocommit backend sees only one.
        $this->assertCreated($fixture, [$first]);
        $durable = $this->state($fixture);
        self::assertSame(array_slice($fixture['selected'], 1), $this->pending($fixture));
        self::assertSame(0, $this->receipts($fixture));
        $this->stop($worker);
        $this->backendExited($worker->pid);
        self::assertSame($durable, $this->state($fixture), 'The second customer, binding and outcome must all roll back together.');
        $this->assertCreated($fixture, [$first]);
        self::assertSame(0, $this->receipts($fixture));

        $resume = $this->start($fixture);
        $receipt = $this->completed($resume, 'PASSED');
        self::assertSame($fixture['items']->only(array_slice($fixture['selected'], 1))->pluck('legacy_customer_id')->values()->all(), $resume->customerAttempts);
        $this->assertPassed($fixture, $receipt);
        $this->assertCreated($fixture, $fixture['selected']);
        $after = $this->state($fixture);
        foreach (array_keys($durable) as $table) {
            self::assertContains($durable[$table][0], $after[$table], 'Resume must not replace or rewrite the first committed '.$table.' row.');
        }
        self::assertSame([], $this->pending($fixture));
        self::assertSame(1, $this->receipts($fixture));
        self::assertSame($fixture['before']['customers'] + 5, $this->database->observer()->table('customers')->count());
        $this->assertPreserved($fixture);
    }

    public function test_two_local_wrappers_visibly_wait_on_the_same_advisory_lock_and_create_only_five_identities(): void
    {
        $fixture = $this->fixture();
        $first = $this->start($fixture, 'outcome', $fixture['selected'][0]);
        $this->held($first, $fixture['selected'][0], 'outcome', 1);
        $this->assertCreated($fixture, []);
        $second = $this->start($fixture);
        self::assertNotSame($first->pid, $second->pid);
        $waiting = null;
        $deadline = microtime(true) + 6;
        do {
            $waiting = $this->database->observer()->selectOne(<<<'SQL'
                SELECT activity.query, activity.wait_event, activity.datname
                FROM pg_stat_activity AS activity
                WHERE activity.pid = ? AND ? = ANY(pg_blocking_pids(activity.pid))
                    AND activity.wait_event_type = 'Lock' AND lower(activity.wait_event) = 'advisory'
                    AND EXISTS (
                        SELECT 1 FROM pg_locks AS waiting
                        WHERE waiting.pid = activity.pid AND waiting.locktype = 'advisory' AND NOT waiting.granted
                    )
                SQL, [$second->pid, $first->pid]);
            if ($waiting !== null) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::assertNotNull($waiting, 'The second local wrapper must visibly block, not merely execute later.');
        self::assertSame('belbur_aqua_dev', $waiting->datname);
        self::assertStringContainsString('pg_advisory_lock(', $waiting->query);
        $this->assertCreated($fixture, []);
        self::assertSame(0, $this->receipts($fixture));

        $this->release($first);
        $winner = $this->completed($first, 'PASSED');
        $retry = $this->completed($second, 'PASSED');
        self::assertSame($fixture['items']->only($fixture['selected'])->pluck('legacy_customer_id')->values()->all(), $first->customerAttempts);
        self::assertSame([], $second->customerAttempts);
        self::assertNotSame($winner->id, $retry->id);
        $this->assertPassed($fixture, $winner);
        $this->assertPassed($fixture, $retry);
        $this->assertCreated($fixture, $fixture['selected']);
        self::assertSame([], $this->pending($fixture));
        self::assertSame(2, $this->receipts($fixture));
        foreach (['customers', 'customer_identity_bindings', 'customer_identity_outcomes'] as $table) {
            self::assertSame($fixture['before'][$table] + 5, $this->database->observer()->table($table)->count());
        }
        $this->assertPreserved($fixture);
    }

    public function test_native_legacy_id_winner_after_precheck_is_never_overwritten_and_local_wrapper_halts_with_failed_reconciliation(): void
    {
        $fixture = $this->fixture();
        [$first, $second] = $fixture['selected'];
        $worker = $this->start($fixture, 'checked', $second);
        $this->held($worker, $second, 'checked', 1);
        $this->assertCreated($fixture, [$first]);
        $durable = $this->state($fixture);
        $legacy = $fixture['items']->get($second)->legacy_customer_id;
        self::assertFalse($this->database->observer()->table('customers')->where('legacy_customer_id', $legacy)->exists());

        // Native writes use neither the import's session lock nor its per-identity advisory locks.
        $native = Customer::on(CustomerIdentityOwnedLocalDatabase::OBSERVER)->create([
            'legacy_customer_id' => $legacy, 'name' => $fixture['marker'].' native winner', 'phone' => null, 'status' => 'ACTIVE',
        ]);
        $nativeBefore = (array) $this->database->observer()->table('customers')->where('id', $native->id)->sole();
        self::assertFalse((bool) $nativeBefore['migration_hold']);
        $this->release($worker);
        $receipt = $this->completed($worker, 'FAILED');
        self::assertSame($fixture['items']->only([$first, $second])->pluck('legacy_customer_id')->values()->all(), $worker->customerAttempts);
        $counts = $receipt->report['counts'];
        self::assertSame(5, $counts['selected_total']);
        self::assertSame(1, $counts['created']);
        self::assertSame(1, $counts['conflict']);
        self::assertSame(3, $counts['pending']);
        self::assertSame(0, $counts['identical_retry']);
        self::assertSame(0, $counts['skipped']);
        self::assertSame(1, $counts['held']);
        self::assertSame(1, $counts['source_imported']);
        self::assertSame(11, $counts['source_pending']);
        self::assertGreaterThanOrEqual(1, $counts['customer_mismatches']);
        self::assertGreaterThanOrEqual(1, $counts['unexpected_existing_customers']);
        self::assertSame(0, $counts['unexpected_domain_tables']);
        self::assertSame(CustomerIdentityImportSnapshot::hash($receipt->report), $receipt->report_hash);
        self::assertNotSame($receipt->report['hashes']['native_customers_before'], $receipt->report['hashes']['native_customers_after']);
        self::assertSame($nativeBefore, (array) $this->database->observer()->table('customers')->where('id', $native->id)->sole());
        self::assertSame(1, $this->database->observer()->table('customers')->where('legacy_customer_id', $legacy)->count());

        $after = $this->state($fixture);
        self::assertCount(2, $after['customers']);
        self::assertSame($durable['customers'][0], $after['customers'][0]);
        self::assertSame($durable['bindings'], $after['bindings']);
        self::assertCount(2, $after['outcomes']);
        self::assertSame($durable['outcomes'][0], $after['outcomes'][0]);
        $conflict = $after['outcomes'][1];
        self::assertSame($second, (int) $conflict['run_item_id']);
        self::assertSame('CONFLICT', $conflict['outcome']);
        self::assertSame('EXISTING_CUSTOMER_ID', $conflict['code']);
        self::assertNull($conflict['binding_id']);
        self::assertNull($conflict['customer_id']);
        self::assertSame(array_slice($fixture['selected'], 2), $this->pending($fixture));
        self::assertSame(1, $this->receipts($fixture));
        self::assertSame($fixture['before']['customers'] + 2, $this->database->observer()->table('customers')->count());
        $this->assertPreserved($fixture);
    }

    private function fixture(): array
    {
        $marker = 'SYN-A2B-'.Str::upper((string) Str::uuid());
        $actor = User::factory()->create(['name' => $marker, 'email' => strtolower($marker).'@example.invalid', 'role' => 'ADMIN', 'active' => true]);
        $old = Customer::query()->create(['legacy_customer_id' => $marker.'-OLD', 'name' => $marker.' old native customer', 'phone' => null, 'status' => 'ACTIVE']);
        // Nonempty committed financial state must also survive every interruption and race.
        $financial = new AccountSnapshotFixture;
        $financial->marker = $marker.'-FIN';
        $financial->actor = $actor->id;
        $financial->customer = $old;
        $earliest = DB::table('tariff_schedules')->min('effective_from');
        $date = CarbonImmutable::parse($earliest ?? '1890-01-01', 'UTC')->subDay()->toDateString();
        $financial->tariff = DB::table('tariff_schedules')->insertGetId([
            'name' => $financial->marker, 'effective_from' => $date, 'effective_to' => $date,
            'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $actor->id,
        ]);
        $connection = $financial->connection($old);
        $bill = $financial->bill($connection, '1990-01-01', '10.00', '1990-01-01 10:00:00');
        $payment = $financial->payment($old, $connection, '2.00', '1990-01-01 11:00:00');
        $financial->allocate($payment, $bill, '2.00');
        $financial->adjustment($old, 'DEBIT_ADJUSTMENT', '1.00', '1990-01-01', '1990-01-01 12:00:00');
        $rows = [];
        for ($index = 1; $index <= 12; $index++) {
            $rows[] = ['CustomerID' => $marker.sprintf('-%02d', $index), 'Name' => $marker.' identity '.$index.' / joint name', 'Phone' => sprintf('070%07d', $index)];
        }
        $upload = CustomerImportFixture::csv($rows);
        $batch = app(CustomerImportPreview::class)->stage($upload, $actor);
        $plan = app(CustomerIdentityPlanning::class)->prepare($batch, $actor, 'ACTIVE');
        $items = $plan->items()->orderBy('id')->get()->keyBy('id');
        self::assertCount(12, $items);
        self::assertSame(['READY'], $items->pluck('identity_readiness')->unique()->values()->all());
        $all = $items->keys()->all();
        $selected = [$all[0], $all[2], $all[4], $all[7], $all[11]];
        $service = app(CustomerIdentityLocalImport::class);
        $identity = app(CustomerIdentityLocalEnvironment::class)->identity();
        // Synthetic, uniquely marked metadata only: never read a real backup, signature or operator grant.
        CustomerIdentityLocalAuthorization::query()->create([
            'authorized_by' => $actor->id, 'environment' => 'local', 'database_name' => $identity['database'],
            'database_oid' => $identity['database_oid'], 'server_address' => $identity['server_address'], 'server_port' => $identity['server_port'],
            'enabled' => true, 'backup_manifest' => $marker.'.manifest.json',
            'backup_sha256' => hash('sha256', $marker.' backup'), 'verification_hash' => hash('sha256', $marker.' verification'),
            'source_checksum' => $plan->source_checksum, 'pilot_selection_hash' => $service->selectionHash($plan, $selected),
            'issued_at' => CarbonImmutable::now('UTC'), 'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
        ]);
        $permit = $service->approvePilot($plan, $actor, $plan->plan_hash, $service->selectionHash($plan, $selected), $selected, $marker.' synthetic pilot warnings reviewed; identity only.', true);
        $before = [];
        foreach (['customers', 'customer_identity_bindings', 'customer_identity_outcomes'] as $table) {
            $before[$table] = $this->database->observer()->table($table)->count();
        }
        self::assertSame(12, $this->database->observer()->table('customer_import_run_items')->where('run_id', $plan->id)->count());
        self::assertTrue($this->database->observer()->table('customer_identity_permits')->where('id', $permit->id)->exists());
        $oldBefore = (array) $this->database->observer()->table('customers')->where('id', $old->id)->sole();
        $this->assertAutocommit();

        return compact('marker', 'actor', 'old', 'oldBefore', 'plan', 'items', 'selected', 'permit', 'before');
    }

    private function assertAutocommit(): void
    {
        foreach ([DB::connection(), $this->database->observer()] as $connection) {
            self::assertSame(0, $connection->transactionLevel());
            self::assertFalse($connection->getPdo()->inTransaction());
        }
    }

    private function state(array $fixture): array
    {
        $observer = $this->database->observer();
        $queries = [
            'customers' => $observer->table('customers')->whereIn('legacy_customer_id', $fixture['items']->pluck('legacy_customer_id')->all()),
            'bindings' => $observer->table('customer_identity_bindings')->where('run_id', $fixture['plan']->id),
            'outcomes' => $observer->table('customer_identity_outcomes')->where('approval_id', $fixture['permit']->approval_id),
        ];
        $state = [];
        foreach ($queries as $key => $query) {
            $state[$key] = $query->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all();
        }

        return $state;
    }

    private function pending(array $fixture): array
    {
        return $this->database->observer()->table('customer_import_run_items as item')->where('item.run_id', $fixture['plan']->id)
            ->whereIn('item.id', $fixture['selected'])->whereNotExists(function ($query) use ($fixture): void {
                $query->selectRaw('1')->from('customer_identity_outcomes')->whereColumn('run_item_id', 'item.id')
                    ->where('approval_id', $fixture['permit']->approval_id);
            })->orderBy('item.id')->pluck('item.id')->map(fn ($id): int => (int) $id)->all();
    }

    private function receipts(array $fixture): int
    {
        return $this->database->observer()->table('customer_identity_reconciliations')->where('permit_id', $fixture['permit']->id)->count();
    }

    private function assertCreated(array $fixture, array $expected): void
    {
        $state = $this->state($fixture);
        foreach ($state as $rows) {
            self::assertCount(count($expected), $rows);
        }
        $bindings = collect($state['bindings'])->keyBy('run_item_id');
        $outcomes = collect($state['outcomes'])->keyBy('run_item_id');
        $customers = collect($state['customers'])->keyBy('id');
        self::assertSame($expected, $bindings->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all());
        self::assertSame($expected, $outcomes->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all());
        foreach ($expected as $id) {
            $item = $fixture['items']->get($id);
            $binding = $bindings->get($id);
            $outcome = $outcomes->get($id);
            $customer = $customers->get($binding['customer_id']);
            self::assertNotNull($customer);
            self::assertSame($item->identity_payload['CustomerID'], $customer['legacy_customer_id']);
            self::assertSame($item->identity_payload['Name'], $customer['name']);
            self::assertSame($item->identity_payload['Phone'], $customer['phone']);
            self::assertSame('ACTIVE', $customer['status']);
            self::assertTrue((bool) $customer['migration_hold']);
            self::assertMatchesRegularExpression('/\ACUS-[A-Z0-9]{8}\z/', $customer['customer_number']);
            self::assertSame($fixture['permit']->approval_id, $binding['approval_id']);
            self::assertSame($item->operation_key, $binding['operation_key']);
            self::assertSame($item->identity_fingerprint, $binding['identity_fingerprint']);
            self::assertSame($item->payload_hash, $binding['payload_hash']);
            self::assertSame('CREATED', $outcome['outcome']);
            self::assertSame('CREATED', $outcome['code']);
            self::assertSame($binding['id'], $outcome['binding_id']);
            self::assertSame((int) $customer['id'], (int) $outcome['customer_id']);
        }
        $this->assertAutocommit();
    }

    private function assertPassed(array $fixture, CustomerIdentityReconciliation $receipt): void
    {
        self::assertSame('PASSED', $receipt->status);
        self::assertSame($fixture['permit']->id, $receipt->permit_id);
        foreach ([
            'source_total' => 12, 'selected_total' => 5, 'created' => 5, 'pending' => 0, 'held' => 5,
            'source_imported' => 5, 'source_pending' => 7, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0,
            'customer_mismatches' => 0, 'unexpected_domain_tables' => 0, 'unexpected_existing_customers' => 0,
        ] as $key => $expected) {
            self::assertSame($expected, $receipt->report['counts'][$key], $key);
        }
        self::assertSame(CustomerIdentityImportSnapshot::hash($receipt->report), $receipt->report_hash);
        self::assertSame($fixture['permit']->baseline_hash, $receipt->report['hashes']['baseline']);
        self::assertSame($fixture['permit']->selection_hash, $receipt->report['hashes']['selection']);
        self::assertSame($receipt->report['hashes']['native_customers_before'], $receipt->report['hashes']['native_customers_after']);
        self::assertSame($receipt->report['hashes']['domains_before'], $receipt->report['hashes']['domains_after']);
    }

    private function assertPreserved(array $fixture): void
    {
        self::assertSame($fixture['oldBefore'], (array) $this->database->observer()->table('customers')->where('id', $fixture['old']->id)->sole());
        $snapshot = app(CustomerIdentityImportSnapshot::class)->capture($fixture['plan'], $fixture['permit']->baseline);
        self::assertSame($fixture['permit']->baseline['domains'], $snapshot['domains']);
        $this->assertAutocommit();
    }

    private function start(array $fixture, string $pause = 'none', ?int $item = null): stdClass
    {
        $runner = CustomerIdentityOwnedLocalDatabase::assertRunner();
        $request = json_encode([
            'ownership' => $this->database->ownership, 'permit' => $fixture['permit']->id,
            'actor' => $fixture['actor']->id, 'marker' => $fixture['marker'], 'pause' => $pause,
            'pause_item' => $item ?? $fixture['selected'][0], 'limit' => 100,
        ], JSON_THROW_ON_ERROR)."\n";
        $pipes = [];
        $process = proc_open([$runner['php'], __DIR__.'/CustomerIdentityLocalWorker.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), ['APP_ENV' => 'testing']);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not spawn required local identity worker.');
        }
        $worker = (object) ['process' => $process, 'pipes' => $pipes, 'stdout' => '', 'stderr' => '', 'pid' => null];
        $this->workers[] = $worker;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        self::assertSame(strlen($request), fwrite($pipes[0], $request));
        self::assertTrue(fflush($pipes[0]));
        $attempting = $this->event($worker, 'attempting');
        self::assertSame('local', $attempting['environment']);
        self::assertSame(0, $attempting['level']);
        $worker->pid = $attempting['pid'];
        self::assertNotSame((int) $this->database->observer()->selectOne('SELECT pg_backend_pid() AS pid')->pid, $worker->pid);

        return $worker;
    }

    private function held(stdClass $worker, int $item, string $point, int $visible): void
    {
        $event = $this->event($worker, 'held');
        self::assertSame($worker->pid, $event['pid']);
        self::assertSame(1, $event['level']);
        self::assertSame($item, $event['item_id']);
        self::assertSame($point, $event['point']);
        self::assertSame(['customers' => $visible, 'bindings' => $visible, 'outcomes' => $visible], $event['visible']);
        $this->assertAutocommit();
    }

    private function release(stdClass $worker): void
    {
        self::assertSame(8, fwrite($worker->pipes[0], "release\n"));
        self::assertTrue(fflush($worker->pipes[0]));
    }

    private function completed(stdClass $worker, string $status): CustomerIdentityReconciliation
    {
        $event = $this->event($worker, 'done');
        self::assertSame($worker->pid, $event['pid']);
        self::assertSame(0, $event['level']);
        self::assertSame(1, $event['probe']);
        self::assertSame($status, $event['status']);
        $worker->customerAttempts = $event['customer_attempts'];
        $receipt = CustomerIdentityReconciliation::on(CustomerIdentityOwnedLocalDatabase::OBSERVER)->findOrFail($event['receipt_id']);
        self::assertSame($status, $receipt->status);
        $this->finish($worker);

        return $receipt;
    }

    private function event(stdClass $worker, string $wanted): array
    {
        $deadline = microtime(true) + 30;
        do {
            $worker->stdout .= stream_get_contents($worker->pipes[1]);
            $worker->stderr .= stream_get_contents($worker->pipes[2]);
            while (($newline = strpos($worker->stdout, "\n")) !== false) {
                $line = substr($worker->stdout, 0, $newline);
                $worker->stdout = substr($worker->stdout, $newline + 1);
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (($event['event'] ?? null) !== $wanted) {
                    throw new RuntimeException('Unexpected local worker event before '.$wanted.': '.$line);
                }

                return $event;
            }
            if (feof($worker->pipes[1])) {
                throw new RuntimeException('Local worker exited before '.$wanted.': '.$worker->stderr);
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Local worker timed out waiting for '.$wanted.': '.$worker->stderr);
    }

    private function finish(stdClass $worker): void
    {
        $deadline = microtime(true) + 5;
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
        self::fail('Local identity worker failed to exit.');
    }

    private function stop(stdClass $worker): void
    {
        if (! is_resource($worker->process)) {
            return;
        }
        if (proc_get_status($worker->process)['running']) {
            if (! proc_terminate($worker->process, 9)) {
                throw new RuntimeException('Could not terminate the owned local identity worker.');
            }
            $deadline = microtime(true) + 5;
            do {
                if (! proc_get_status($worker->process)['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if (proc_get_status($worker->process)['running']) {
                throw new RuntimeException('Owned local identity worker did not terminate.');
            }
        }
        foreach ($worker->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($worker->process);
        $worker->process = null;
    }

    private function backendExited(int $pid): void
    {
        $deadline = microtime(true) + 5;
        do {
            if ($this->database->observer()->selectOne('SELECT pid FROM pg_stat_activity WHERE pid = ?', [$pid]) === null) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::fail('The killed worker backend must exit and release its open transaction before resume.');
    }
}
