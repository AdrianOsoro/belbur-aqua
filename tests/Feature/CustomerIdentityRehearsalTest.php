<?php

namespace Tests\Feature;

use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerIdentityReadiness;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerIdentityRehearsalTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM_FIELDS = [
        'batch_id', 'source_row_id', 'source_row', 'legacy_customer_id', 'identity_readiness',
        'identity_fingerprint', 'payload_hash', 'operation_key', 'identity_payload', 'issues',
        'service_category', 'execution_state',
    ];

    private User $admin;

    /** @var list<string> */
    private array $temporaryPaths = [];

    protected function afterRefreshingDatabase(): void
    {
        // Set isolation before fixture reads, without committing any synthetic test data.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        Storage::fake('local');
        Storage::fake('public');
        Bus::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2030-06-15 12:00:00', 'UTC'));
        $this->admin = User::factory()->create([
            'name' => 'Synthetic rehearsal administrator',
            'email' => 'synthetic-rehearsal@example.test',
            'role' => 'ADMIN', 'active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->temporaryPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $this->travelBack();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('formatsAndStatuses')]
    public function test_draft_matches_persisted_prepare_payloads_and_the_original_hash_format(string $format, string $status): void
    {
        $batch = $this->stage([
            $this->identity('SYNTHETIC-DRAFT-A', ['MeterNo' => 'SYNTHETIC-SHARED', 'Status' => 'DISCONNECTED']),
            $this->identity('SYNTHETIC-DRAFT-B', ['MeterNo' => 'SYNTHETIC-SHARED', 'OpeningReading' => '-1']),
            $this->identity('7', ['CustomerID' => 7]),
            $this->identity('7', ['Name' => 'Synthetic other duplicate']),
            $this->identity('0007'),
            $this->identity('SYNTHETIC-MISSING-ID', ['CustomerID' => null]),
            $this->identity('SYNTHETIC-MISSING-NAME', ['Name' => null]),
        ], $format);
        $before = $this->databaseSnapshot();
        $filesBefore = $this->privateFiles();
        $sequencesBefore = $this->sequenceSnapshot();
        $level = DB::connection()->transactionLevel();
        $planning = app(CustomerIdentityPlanning::class);
        // A caller's stale or modified model is not authoritative evidence.
        $supplied = clone $batch;
        $supplied->forceFill(['status' => 'FAILED', 'source_checksum' => str_repeat('0', 64), 'manifest_hash' => str_repeat('0', 64)]);

        [$draft, $queries] = $this->captureQueries(fn () => $planning->draft($supplied, $status));

        self::assertNotSame($supplied, $draft['batch']);
        self::assertSame($batch->id, $draft['batch']->id);
        self::assertSame('PREVIEWED', $draft['batch']->status);
        self::assertSame($batch->source_checksum, $draft['source_checksum']);
        self::assertSame($batch->manifest_hash, $draft['source_manifest_hash']);
        self::assertSame($batch->fresh()->getRawOriginal(), $draft['batch']->getRawOriginal());
        self::assertSame($status, $draft['proposed_status']);
        self::assertSame(['total' => 7, 'ready' => 3, 'review_required' => 0, 'blocked' => 4, 'source_ready' => 3], $draft['summary']);
        self::assertSame(['READY', 'READY', 'BLOCKED', 'BLOCKED', 'READY', 'BLOCKED', 'BLOCKED'], array_column($draft['items'], 'identity_readiness'));
        self::assertNull($draft['items'][5]['operation_key']);
        self::assertSame($draft['items'][2]['operation_key'], $draft['items'][3]['operation_key']);
        $this->assertHashFormat($batch, $draft);
        $this->assertReadQueries($queries, $level);
        self::assertSame($before, $this->databaseSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        self::assertSame($sequencesBefore, $this->sequenceSnapshot());

        $run = $planning->prepare($batch, $this->admin, $status)->fresh();

        self::assertSame($draft['plan_hash'], $run->plan_hash);
        self::assertEquals($draft['summary'], $run->summary);
        self::assertSame($draft['proposed_status'], $run->proposed_customer_status);
        self::assertSame($draft['source_checksum'], $run->source_checksum);
        self::assertSame($draft['source_manifest_hash'], $run->source_manifest_hash);
        self::assertFalse($run->execution_enabled);
        self::assertTrue($run->database_checked);
        $items = $run->items()->orderBy('source_row')->orderBy('id')->get();
        self::assertCount(count($draft['items']), $items);
        foreach ($draft['items'] as $index => $item) {
            self::assertEquals($item, $items[$index]->only(self::ITEM_FIELDS));
            self::assertSame($item['identity_payload'], $items[$index]->identity_payload);
        }
        $after = $planning->draft($batch, $status);
        self::assertSame($draft['plan_hash'], $after['plan_hash']);
        self::assertSame($draft['items'], $after['items']);
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public static function formatsAndStatuses(): iterable
    {
        foreach (['csv', 'xlsx'] as $format) {
            foreach (['ACTIVE', 'INACTIVE'] as $status) {
                yield $format.' '.$status => [$format, $status];
            }
        }
    }

    public function test_each_draft_checks_fresh_target_context_deterministically_without_adopting_phone_only_matches(): void
    {
        $batch = $this->stage([
            $this->identity('SYNTHETIC-NEW'),
            $this->identity('SYNTHETIC-EXISTING', ['Phone' => '0700000001']),
            $this->identity('SYNTHETIC-PAIR', ['Name' => 'Straße', 'Phone' => '0700000002']),
            $this->identity('SYNTHETIC-PHONE-ONLY', ['Phone' => '0700000003']),
        ]);
        $planning = app(CustomerIdentityPlanning::class);
        $first = $planning->draft($batch, 'ACTIVE');
        self::assertSame(4, $first['summary']['ready']);
        $this->customer(['legacy_customer_id' => 'SYNTHETIC-EXISTING', 'phone' => '0700000001']);
        $this->customer(['legacy_customer_id' => 'SYNTHETIC-OTHER', 'name' => 'STRASSE', 'phone' => '0700000002']);
        $this->customer(['name' => 'Synthetic unrelated identity', 'phone' => '0700000003']);
        $before = $this->databaseSnapshot();
        $level = DB::connection()->transactionLevel();

        [$second, $queries] = $this->captureQueries(fn () => $planning->draft($batch, 'ACTIVE'));
        $third = $planning->draft($batch, 'ACTIVE');

        self::assertSame(['total' => 4, 'ready' => 2, 'review_required' => 1, 'blocked' => 1, 'source_ready' => 4], $second['summary']);
        self::assertSame(['READY', 'BLOCKED', 'REVIEW_REQUIRED', 'READY'], array_column($second['items'], 'identity_readiness'));
        self::assertContains('EXISTING_CUSTOMER_ID', array_column($second['items'][1]['issues'], 'code'));
        self::assertContains('POSSIBLE_CUSTOMER_MATCH', array_column($second['items'][2]['issues'], 'code'));
        self::assertSame([], $second['items'][3]['issues']);
        self::assertSame(['READY', 'READY', 'READY', 'READY'], array_column($second['items'], 'service_category'));
        self::assertNotSame($first['plan_hash'], $second['plan_hash']);
        foreach (['identity_fingerprint', 'payload_hash', 'operation_key'] as $field) {
            self::assertSame(array_column($first['items'], $field), array_column($second['items'], $field));
        }
        self::assertSame($second['plan_hash'], $third['plan_hash']);
        self::assertSame($second['summary'], $third['summary']);
        self::assertSame($second['items'], $third['items']);
        $this->assertReadQueries($queries, $level);
        foreach (['customers', 'customer_identity_bindings'] as $table) {
            self::assertNotEmpty(array_filter($queries, static fn (array $query): bool => str_contains($query['sql'], '"'.$table.'"')));
        }
        self::assertSame($before, $this->databaseSnapshot());
    }

    public function test_original_110_deferred_and_2_conflict_rows_remain_frozen_in_a_repeatable_read_read_only_rehearsal(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required to enforce REPEATABLE READ READ ONLY.');
        }
        $inputs = [];
        foreach (range(1, 112) as $number) {
            $inputs[] = $this->identity('SYNTHETIC-FROZEN-'.$number, [
                'MeterNo' => 'SYNTHETIC-METER-'.$number, 'OpeningReading' => '0', 'Status' => 'DISCONNECTED',
                'ConnectionDate' => $number > 110 ? '2030-06-16' : '2020-01-01',
            ]);
        }
        $batch = $this->stage($inputs, 'xlsx');
        self::assertEquals(['total' => 112, 'ready' => 0, 'deferred' => 110, 'conflict' => 2, 'identical_retry' => 0], $batch->summary);
        $sourceRows = $batch->rows()->orderBy('source_row')->orderBy('id')->get();
        $before = $this->databaseSnapshot();
        $filesBefore = $this->privateFiles();
        $sequencesBefore = $this->sequenceSnapshot();
        self::assertNotEmpty($sequencesBefore);
        $this->travelTo(now()->addDays(2));
        $level = DB::connection()->transactionLevel();
        self::assertSame(1, $level);
        // Fixtures stay uncommitted; make the existing repeatable-read transaction read-only.
        DB::statement('SET TRANSACTION READ ONLY');
        $mode = DB::selectOne("SELECT current_setting('transaction_isolation') AS isolation, current_setting('transaction_read_only') AS read_only");
        self::assertSame('repeatable read', $mode->isolation);
        self::assertSame('on', $mode->read_only);

        [$draft, $queries] = $this->captureQueries(fn () => app(CustomerIdentityPlanning::class)->draft($batch, 'INACTIVE'));
        $again = app(CustomerIdentityPlanning::class)->draft($batch, 'INACTIVE');

        self::assertSame(['total' => 112, 'ready' => 112, 'review_required' => 0, 'blocked' => 0, 'source_ready' => 112], $draft['summary']);
        self::assertSame($sourceRows->pluck('id')->all(), array_column($draft['items'], 'source_row_id'));
        self::assertSame($sourceRows->pluck('source_row')->all(), array_column($draft['items'], 'source_row'));
        self::assertSame($sourceRows->pluck('category')->all(), array_column($draft['items'], 'service_category'));
        self::assertEquals($batch->summary, $draft['batch']->summary);
        self::assertSame($batch->manifest_hash, $draft['source_manifest_hash']);
        self::assertSame($batch->source_checksum, $draft['source_checksum']);
        self::assertSame($draft['plan_hash'], $again['plan_hash']);
        self::assertSame($draft['items'], $again['items']);
        $this->assertReadQueries($queries, $level);
        self::assertSame($level, DB::connection()->transactionLevel());
        self::assertSame('on', DB::selectOne("SELECT current_setting('transaction_read_only') AS mode")->mode);
        self::assertSame($before, $this->databaseSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        self::assertSame($sequencesBefore, $this->sequenceSnapshot());
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public function test_status_must_be_explicit_and_only_changes_payload_and_plan_hashes_not_source_identity(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-STATUS', ['Status' => 'DISCONNECTED'])]);
        $planning = app(CustomerIdentityPlanning::class);
        $active = $planning->draft($batch, 'ACTIVE');
        $inactive = $planning->draft($batch, 'INACTIVE');

        self::assertSame(2, (new ReflectionMethod(CustomerIdentityPlanning::class, 'draft'))->getNumberOfRequiredParameters());
        self::assertSame('ACTIVE', $active['proposed_status']);
        self::assertSame('INACTIVE', $inactive['proposed_status']);
        self::assertSame('ACTIVE', $active['items'][0]['identity_payload']['customer_status']);
        self::assertSame('INACTIVE', $inactive['items'][0]['identity_payload']['customer_status']);
        self::assertTrue($active['items'][0]['identity_payload']['migration_hold']);
        self::assertTrue($inactive['items'][0]['identity_payload']['migration_hold']);
        self::assertSame($active['items'][0]['identity_fingerprint'], $inactive['items'][0]['identity_fingerprint']);
        self::assertSame($active['items'][0]['operation_key'], $inactive['items'][0]['operation_key']);
        self::assertNotSame($active['items'][0]['payload_hash'], $inactive['items'][0]['payload_hash']);
        self::assertNotSame($active['plan_hash'], $inactive['plan_hash']);
        self::assertSame('DISCONNECTED', $batch->rows()->sole()->source_values['Status']);
    }

    #[DataProvider('unsupportedStatuses')]
    public function test_missing_or_unsupported_status_is_rejected_before_any_database_query(string $status): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-REQUIRES-STATUS')]);

        [, $queries] = $this->captureQueries(fn () => $this->assertDraftRejected($batch, $status));

        self::assertSame([], $queries);
    }

    public static function unsupportedStatuses(): iterable
    {
        foreach (['', 'active', 'inactive', ' ACTIVE ', 'DISCONNECTED', 'PENDING', 'CLOSED', "ACTIVE' OR 1=1 --"] as $status) {
            yield $status === '' ? 'missing selection' : $status => [$status];
        }
    }

    #[DataProvider('damagedEvidence')]
    public function test_stale_private_source_or_saved_evidence_fails_without_repair_writes_or_sequence_consumption(string $damage): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-STALE-SOURCE')]);
        $row = $batch->rows()->sole();
        $disk = Storage::disk('customer-imports');
        switch ($damage) {
            case 'checksum':
                $disk->put($batch->storage_path, $disk->get($batch->storage_path)."\nSynthetic changed source\n");
                break;
            case 'missing_source':
                $disk->delete($batch->storage_path);
                break;
            case 'manifest':
                $batch->forceFill(['manifest_hash' => str_repeat('0', 64)])->save();
                break;
            case 'source_values':
                $row->forceFill(['source_values' => array_replace($row->source_values, ['Name' => 'Synthetic changed evidence'])])->save();
                break;
            case 'source_types':
                $row->forceFill(['source_types' => array_replace($row->source_types, ['CustomerID' => 'number'])])->save();
                break;
            case 'fingerprint':
                $row->forceFill(['fingerprint' => str_repeat('0', 64)])->save();
                break;
            case 'summary':
                $batch->forceFill(['summary' => array_replace($batch->summary, ['total' => 2])])->save();
                break;
        }
        $before = $this->databaseSnapshot();
        $filesBefore = $this->privateFiles();
        $sequencesBefore = $this->sequenceSnapshot();
        $level = DB::connection()->transactionLevel();

        [, $queries] = $this->captureQueries(fn () => $this->assertDraftRejected($batch, 'ACTIVE'));

        $this->assertReadQueries($queries, $level);
        self::assertSame($level, DB::connection()->transactionLevel());
        self::assertSame($before, $this->databaseSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        self::assertSame($sequencesBefore, $this->sequenceSnapshot());
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public static function damagedEvidence(): iterable
    {
        foreach (['checksum', 'missing_source', 'manifest', 'source_values', 'source_types', 'fingerprint', 'summary'] as $damage) {
            yield $damage => [$damage];
        }
    }

    private function stage(array $rows, string $format = 'csv'): CustomerImportBatch
    {
        $file = $format === 'xlsx' ? CustomerImportFixture::xlsx($rows) : CustomerImportFixture::csv($rows);
        $this->temporaryPaths[] = $file->getPathname();

        return app(CustomerImportPreview::class)->stage($file, $this->admin);
    }

    private function identity(string $id, array $overrides = []): array
    {
        return array_replace(['CustomerID' => $id, 'Name' => 'Synthetic identity '.$id, 'Phone' => '0700000000'], $overrides);
    }

    private function customer(array $overrides): Customer
    {
        return Customer::query()->create(array_replace([
            'customer_number' => 'SYN-'.Str::upper(Str::random(12)), 'name' => 'Synthetic preexisting customer',
            'phone' => null, 'legacy_customer_id' => null, 'status' => 'ACTIVE',
        ], $overrides));
    }

    private function assertHashFormat(CustomerImportBatch $batch, array $draft): void
    {
        $manifest = json_encode([
            CustomerIdentityPlanning::POLICY_VERSION, CustomerIdentityReadiness::SOURCE_SYSTEM,
            $batch->source_checksum, $batch->manifest_hash, $draft['proposed_status'],
        ], JSON_THROW_ON_ERROR);
        foreach ($draft['items'] as $item) {
            self::assertSame(self::ITEM_FIELDS, array_keys($item));
            $payload = $item['identity_payload'];
            self::assertSame(['CustomerID', 'Name', 'Phone', 'customer_status', 'migration_hold'], array_keys($payload));
            self::assertSame($draft['proposed_status'], $payload['customer_status']);
            self::assertTrue($payload['migration_hold']);
            $identity = array_intersect_key($payload, array_flip(['CustomerID', 'Name', 'Phone']));
            self::assertSame(hash('sha256', json_encode([CustomerIdentityPlanning::POLICY_VERSION, CustomerIdentityReadiness::SOURCE_SYSTEM, $identity], JSON_THROW_ON_ERROR)), $item['identity_fingerprint']);
            self::assertSame(hash('sha256', json_encode([CustomerIdentityPlanning::POLICY_VERSION, $payload], JSON_THROW_ON_ERROR)), $item['payload_hash']);
            self::assertSame($item['legacy_customer_id'] === null ? null : hash('sha256', json_encode([CustomerIdentityReadiness::SOURCE_SYSTEM, $item['legacy_customer_id']], JSON_THROW_ON_ERROR)), $item['operation_key']);
            self::assertSame('NOT_ENABLED', $item['execution_state']);
            $manifest .= json_encode($item, JSON_THROW_ON_ERROR);
        }
        self::assertSame(hash('sha256', $manifest), $draft['plan_hash']);
    }

    private function assertDraftRejected(CustomerImportBatch $batch, string $status): void
    {
        try {
            app(CustomerIdentityPlanning::class)->draft($batch, $status);
            self::fail('Invalid rehearsal input must be rejected without persistence or repair.');
        } catch (ValidationException $exception) {
            self::assertSame(['identity_plan'], array_keys($exception->errors()));
        }
    }

    private function databaseSnapshot(): array
    {
        $tables = Schema::getTableListing(schemaQualified: false);
        sort($tables);
        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table] = DB::table($table)->get()->map(static fn (object $row): array => (array) $row)
                ->sortBy(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))->values()->all();
        }

        return $snapshot;
    }

    private function sequenceSnapshot(): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return [];
        }
        $snapshot = [];
        foreach (DB::select('SELECT schemaname, sequencename FROM pg_sequences WHERE schemaname = current_schema() ORDER BY sequencename') as $sequence) {
            $name = $sequence->schemaname.'.'.$sequence->sequencename;
            $snapshot[$name] = (array) DB::table($name)->select(['last_value', 'is_called'])->first();
        }

        return $snapshot;
    }

    private function privateFiles(): array
    {
        $disk = Storage::disk('customer-imports');
        $paths = $disk->allFiles();
        sort($paths);
        $files = [];
        foreach ($paths as $path) {
            $files[$path] = [$disk->get($path), $disk->getVisibility($path), $disk->lastModified($path)];
        }

        return $files;
    }

    /** @return array{mixed,list<array{sql:string,level:int}>} */
    private function captureQueries(Closure $action): array
    {
        $queries = [];
        $armed = true;
        DB::listen(static function (QueryExecuted $query) use (&$queries, &$armed): void {
            if ($armed) {
                $queries[] = ['sql' => $query->sql, 'level' => $query->connection->transactionLevel()];
            }
        });

        try {
            $result = $action();
        } finally {
            $armed = false;
        }

        return [$result, $queries];
    }

    private function assertReadQueries(array $queries, int $level): void
    {
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/\A\s*select\b/i', $query['sql'], 'A draft must issue only SELECT queries, not transaction or persistence statements.');
            self::assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|merge|truncate|into|nextval|setval|pg_(?:try_)?advisory_[a-z_]+)\b|\bfor\s+(?:key\s+)?share\b/i', $query['sql']);
            self::assertStringNotContainsString('"users"', $query['sql'], 'The internal rehearsal must not fetch or lock an actor.');
            self::assertSame($level, $query['level']);
        }
    }
}
