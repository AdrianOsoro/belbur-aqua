<?php

namespace Tests\Feature;

use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerIdentityReadiness;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportEvent;
use App\Models\CustomerImportRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

final class CustomerIdentityPlanningTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_AUDIT_TABLES = ['customer_import_runs', 'customer_import_run_items', 'customer_import_events'];

    private const PHASE_ONE_TABLES = ['customer_import_batches', 'customer_import_rows'];

    private User $admin;

    /** @var list<string> */
    private array $temporaryPaths = [];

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
            'name' => 'Synthetic identity planning administrator',
            'email' => 'synthetic-identity-planning@example.test',
            'role' => 'ADMIN',
            'active' => true,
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

    public function test_planning_saves_only_a_disabled_identity_audit_despite_duplicate_meter_service_conflicts(): void
    {
        $this->seedDomainHistory();
        $batch = $this->stage([
            $this->identity('SYNTHETIC-PLAN-001', [
                'MeterNo' => 'SYNTHETIC-SHARED-METER', 'OpeningReading' => '41.4256',
                'OpeningArrears' => '-20.00', 'Status' => 'ACTIVE',
            ]),
            $this->identity('SYNTHETIC-PLAN-002', ['MeterNo' => 'SYNTHETIC-SHARED-METER', 'Status' => 'DISCONNECTED']),
        ]);
        $sourceRows = $batch->rows()->orderBy('source_row')->get();
        self::assertSame(['CONFLICT', 'CONFLICT'], $sourceRows->pluck('category')->all());
        self::assertSame(2, $batch->summary['conflict']);
        $domainBefore = $this->domainSnapshot();
        $evidenceBefore = $this->phaseOneSnapshot();
        $filesBefore = $this->privateFiles();

        [$run, $queries] = $this->captureQueries(fn () => $this->prepare($batch, 'INACTIVE'));
        $run = $run->fresh();

        self::assertInstanceOf(CustomerImportRun::class, $run);
        self::assertTrue(Str::isUuid($run->id));
        self::assertSame(CustomerIdentityReadiness::POLICY_VERSION, CustomerIdentityPlanning::POLICY_VERSION);
        self::assertSame($batch->id, $run->batch_id);
        self::assertSame($this->admin->id, $run->created_by);
        self::assertSame('IDENTITY', $run->stage);
        self::assertSame('PLANNED', $run->status);
        self::assertFalse($run->execution_enabled);
        self::assertTrue($run->database_checked);
        self::assertSame(CustomerIdentityReadiness::SOURCE_SYSTEM, $run->source_system);
        self::assertSame(CustomerIdentityPlanning::POLICY_VERSION, $run->policy_version);
        self::assertSame($batch->source_checksum, $run->source_checksum);
        self::assertSame($batch->manifest_hash, $run->source_manifest_hash);
        self::assertSame('INACTIVE', $run->proposed_customer_status);
        $this->assertHash($run->plan_hash);
        $this->assertSummary($run, ready: 2, sourceReady: 2);
        self::assertTrue($run->created_at->equalTo(now()));

        $items = $run->items()->orderBy('source_row')->get();
        self::assertCount(2, $items);
        foreach ($items as $index => $item) {
            $source = $sourceRows[$index];
            self::assertSame($run->id, $item->run_id);
            self::assertSame($batch->id, $item->batch_id);
            self::assertSame($source->id, $item->source_row_id);
            self::assertSame($source->source_row, $item->source_row);
            self::assertSame($source->legacy_customer_id, $item->legacy_customer_id);
            self::assertSame('READY', $item->identity_readiness);
            self::assertSame('CONFLICT', $item->service_category);
            self::assertSame('NOT_ENABLED', $item->execution_state);
            self::assertNotEmpty($item->operation_key);
            $this->assertHash($item->identity_fingerprint);
            $this->assertHash($item->payload_hash);
            self::assertSame([
                'CustomerID' => $source->normalized_values['CustomerID'],
                'Name' => $source->normalized_values['Name'],
                'Phone' => $source->normalized_values['Phone'],
                'customer_status' => 'INACTIVE',
                'migration_hold' => true,
            ], $item->identity_payload);
            self::assertSame([], $item->issues);
            self::assertSame('text', Schema::getColumnType($item->getTable(), 'identity_payload'));
            $ciphertext = DB::table($item->getTable())->where('id', $item->id)->value('identity_payload');
            self::assertIsString($ciphertext);
            self::assertStringNotContainsString($item->identity_payload['Name'], $ciphertext);
            self::assertStringNotContainsString($item->identity_payload['Phone'], $ciphertext);
            self::assertSame($item->identity_payload, json_decode(Crypt::decryptString($ciphertext), true, flags: JSON_THROW_ON_ERROR));
            self::assertEquals($item->issues, json_decode(DB::table($item->getTable())->where('id', $item->id)->value('issues'), true, flags: JSON_THROW_ON_ERROR));
        }

        $this->assertPlanningEvent($run, $batch, $sourceRows->pluck('source_values')->all());
        self::assertSame($domainBefore, $this->domainSnapshot());
        self::assertSame($evidenceBefore, $this->phaseOneSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
        $this->assertOnlyPlanningInserts($queries);
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public function test_service_field_errors_do_not_poison_identity_readiness_or_replace_original_diagnostics(): void
    {
        $batch = $this->stage([
            $this->identity('SYNTHETIC-BAD-OPENING', ['OpeningReading' => '-1', 'OpeningArrears' => 'not a decimal']),
            $this->identity('SYNTHETIC-BAD-DATE', ['ConnectionDate' => 'ambiguous date']),
            $this->identity('SYNTHETIC-BAD-STATUS', ['Status' => 'unknown status']),
        ]);
        $rows = $batch->rows()->orderBy('source_row')->get();
        self::assertSame(['CONFLICT', 'CONFLICT', 'CONFLICT'], $rows->pluck('category')->all());
        self::assertContains('INVALID_DECIMAL', array_column($rows[0]->issues, 'code'));
        self::assertContains('INVALID_DATE', array_column($rows[1]->issues, 'code'));
        self::assertContains('INVALID_STATUS', array_column($rows[2]->issues, 'code'));
        $before = $this->phaseOneSnapshot();

        $run = $this->prepare($batch);

        $this->assertSummary($run, ready: 3, sourceReady: 3);
        self::assertSame(['CONFLICT', 'CONFLICT', 'CONFLICT'], $run->items()->orderBy('source_row')->pluck('service_category')->all());
        foreach ($run->items()->get() as $item) {
            self::assertSame('READY', $item->identity_readiness);
            self::assertSame([], $item->issues);
        }
        self::assertSame($before, $this->phaseOneSnapshot());
    }

    public function test_repeated_plans_are_separate_immutable_audits_with_the_same_plan_content_and_no_domain_writes(): void
    {
        $batch = $this->stage([$this->identity()]);
        $first = $this->prepare($batch);
        $firstBefore = $first->fresh()->getRawOriginal();
        $itemsBefore = $this->tableSnapshot('customer_import_run_items');
        $eventsBefore = $this->tableSnapshot('customer_import_events');
        $domainBefore = $this->domainSnapshot();
        $evidenceBefore = $this->phaseOneSnapshot();
        $filesBefore = $this->privateFiles();
        $this->travelTo(now()->addMinute());

        $second = $this->prepare($batch);

        self::assertNotSame($first->id, $second->id);
        self::assertSame($first->plan_hash, $second->plan_hash);
        self::assertSame($first->items()->sole()->identity_fingerprint, $second->items()->sole()->identity_fingerprint);
        self::assertSame($first->items()->sole()->payload_hash, $second->items()->sole()->payload_hash);
        self::assertSame($first->items()->sole()->operation_key, $second->items()->sole()->operation_key);
        self::assertSame($firstBefore, $first->fresh()->getRawOriginal());
        self::assertSame($itemsBefore, $this->tableSnapshot('customer_import_run_items', ['run_id' => $first->id]));
        self::assertSame($eventsBefore, $this->tableSnapshot('customer_import_events', ['run_id' => $first->id]));
        self::assertSame(2, CustomerImportRun::query()->count());
        self::assertSame(2, DB::table('customer_import_run_items')->count());
        self::assertSame(2, DB::table('customer_import_events')->count());
        self::assertSame($domainBefore, $this->domainSnapshot());
        self::assertSame($evidenceBefore, $this->phaseOneSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
    }

    public function test_service_only_changes_do_not_change_identity_fingerprints_or_identity_payload_hashes(): void
    {
        $firstBatch = $this->stage([$this->identity('SYNTHETIC-SERVICE-COVARIANCE', [
            'MeterNo' => 'SYNTHETIC-METER-A', 'OpeningReading' => '1.0000', 'OpeningArrears' => '20.00', 'Status' => 'ACTIVE',
        ])]);
        $first = $this->prepare($firstBatch)->items()->sole();
        $secondBatch = $this->stage([$this->identity('SYNTHETIC-SERVICE-COVARIANCE', [
            'MeterNo' => 'SYNTHETIC-METER-B', 'OpeningReading' => '999.9999', 'OpeningArrears' => '-50.00',
            'Status' => 'DISCONNECTED', 'ConnectionDate' => 'invalid date', 'Address' => '0',
        ])]);
        $before = $this->phaseOneSnapshot();

        $second = $this->prepare($secondBatch)->items()->sole();

        self::assertNotSame($firstBatch->source_checksum, $secondBatch->source_checksum);
        self::assertSame($first->identity_fingerprint, $second->identity_fingerprint);
        self::assertSame($first->identity_payload, $second->identity_payload);
        self::assertSame($first->payload_hash, $second->payload_hash);
        self::assertSame($first->operation_key, $second->operation_key);
        self::assertSame('READY', $second->identity_readiness);
        self::assertSame($secondBatch->rows()->sole()->category, $second->service_category);
        self::assertSame($before, $this->phaseOneSnapshot());
    }

    public function test_a_new_identical_retry_preview_keeps_its_original_manifest_and_can_be_planned(): void
    {
        $inputs = [$this->identity('SYNTHETIC-STAGE-RETRY', ['MeterNo' => 'SYNTHETIC-UNVERIFIED-METER'])];
        $first = $this->prepare($this->stage($inputs));
        $retry = $this->stage($inputs);
        self::assertSame('IDENTICAL_RETRY', $retry->rows()->sole()->category);
        $before = $this->phaseOneSnapshot();
        $domainBefore = $this->domainSnapshot();

        $second = $this->prepare($retry);

        $this->assertSummary($second, ready: 1, sourceReady: 1);
        self::assertSame('IDENTICAL_RETRY', $second->items()->sole()->service_category);
        self::assertSame($first->items()->sole()->identity_fingerprint, $second->items()->sole()->identity_fingerprint);
        self::assertSame($first->items()->sole()->operation_key, $second->items()->sole()->operation_key);
        self::assertSame($before, $this->phaseOneSnapshot());
        self::assertSame($domainBefore, $this->domainSnapshot());
    }

    public function test_a_future_service_date_becoming_past_does_not_reclassify_or_invalidate_the_original_snapshot(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-DATED-EVIDENCE', ['ConnectionDate' => '2030-06-16'])]);
        self::assertSame('CONFLICT', $batch->rows()->sole()->category);
        $before = $this->phaseOneSnapshot();
        $this->travelTo(now()->addDays(2));

        $run = $this->prepare($batch);

        $this->assertSummary($run, ready: 1, sourceReady: 1);
        self::assertSame('CONFLICT', $run->items()->sole()->service_category);
        self::assertSame($before, $this->phaseOneSnapshot());
    }

    #[DataProvider('unicodePairs')]
    public function test_target_lookup_uses_the_same_unicode_case_folding_as_the_identity_policy(string $sourceName, string $targetName): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-UNICODE-MATCH', ['Name' => $sourceName, 'Phone' => '0700000022'])]);
        $this->customer(['name' => $targetName, 'phone' => '0700000022']);

        $run = $this->prepare($batch);

        $this->assertSummary($run, reviewRequired: 1, sourceReady: 1);
        $this->assertIssue($run->items()->sole(), 'POSSIBLE_CUSTOMER_MATCH', 'warning');
    }

    public static function unicodePairs(): iterable
    {
        yield 'folded source' => ['Straße', 'STRASSE'];
        yield 'folded target' => ['STRASSE', 'Straße'];
        yield 'accented pair' => ['École Synthetic', 'ÉCOLE SYNTHETIC'];
    }

    public function test_explicit_target_status_changes_payload_and_plan_hashes_but_not_identity_fingerprints(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-EXPLICIT-STATUS', ['Status' => 'DISCONNECTED'])]);
        $before = $this->phaseOneSnapshot();
        $active = $this->prepare($batch, 'ACTIVE');
        $inactive = $this->prepare($batch, 'INACTIVE');
        $activeItem = $active->items()->sole();
        $inactiveItem = $inactive->items()->sole();

        self::assertSame('ACTIVE', $active->proposed_customer_status);
        self::assertSame('INACTIVE', $inactive->proposed_customer_status);
        self::assertSame('ACTIVE', $activeItem->identity_payload['customer_status']);
        self::assertSame('INACTIVE', $inactiveItem->identity_payload['customer_status']);
        self::assertTrue($activeItem->identity_payload['migration_hold']);
        self::assertTrue($inactiveItem->identity_payload['migration_hold']);
        self::assertSame($activeItem->identity_fingerprint, $inactiveItem->identity_fingerprint);
        self::assertNotSame($activeItem->payload_hash, $inactiveItem->payload_hash);
        self::assertNotSame($active->plan_hash, $inactive->plan_hash);
        self::assertSame('DISCONNECTED', $batch->rows()->sole()->source_values['Status']);
        self::assertSame($before, $this->phaseOneSnapshot());
        $this->assertSummary($active, ready: 1, sourceReady: 1);
        $this->assertSummary($inactive, ready: 1, sourceReady: 1);
        self::assertSame(0, Customer::query()->count());
    }

    #[DataProvider('unsupportedStatuses')]
    public function test_missing_or_unsupported_proposed_status_is_an_identity_plan_validation_error_without_audit_writes(string $status): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-REQUIRES-STATUS', ['Status' => 'DISCONNECTED'])]);
        $before = $this->persistenceSnapshot();
        $filesBefore = $this->privateFiles();

        $this->assertPlanRejected(fn () => $this->prepare($batch, $status));

        self::assertSame($before, $this->persistenceSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
    }

    public static function unsupportedStatuses(): iterable
    {
        foreach (['', 'active', 'inactive', ' ACTIVE ', 'DISCONNECTED', 'PENDING', 'CLOSED', "ACTIVE' OR 1=1 --"] as $status) {
            yield $status === '' ? 'missing selection' : $status => [$status];
        }
    }

    public function test_target_context_is_read_fresh_after_staging_and_phone_alone_never_adopts_or_blocks(): void
    {
        $batch = $this->stage([
            $this->identity('SYNTHETIC-EXISTING', ['Name' => 'Synthetic existing identity', 'Phone' => '0700000001']),
            $this->identity('SYNTHETIC-POSSIBLE', ['Name' => 'Synthetic possible identity', 'Phone' => '0700000002']),
            $this->identity('SYNTHETIC-SHARED-PHONE', ['Name' => 'Synthetic different identity', 'Phone' => '0700000003']),
        ]);
        self::assertSame(3, $batch->summary['ready']);
        $existing = $this->customer(['legacy_customer_id' => 'SYNTHETIC-EXISTING', 'name' => 'Synthetic existing identity', 'phone' => '0700000001']);
        $this->customer(['legacy_customer_id' => 'SYNTHETIC-ANOTHER', 'name' => 'SYNTHETIC POSSIBLE IDENTITY', 'phone' => '0700000002']);
        $held = $this->customer(['name' => 'Synthetic unrelated held identity', 'phone' => '0700000003']);
        $held->forceFill(['migration_hold' => true])->save();
        self::assertFalse($existing->fresh()->migration_hold);
        $domainBefore = $this->domainSnapshot();
        $evidenceBefore = $this->phaseOneSnapshot();

        $run = $this->prepare($batch);
        $items = $run->items()->orderBy('source_row')->get();

        self::assertSame(['BLOCKED', 'REVIEW_REQUIRED', 'READY'], $items->pluck('identity_readiness')->all());
        $this->assertIssue($items[0], 'EXISTING_CUSTOMER_ID', 'error');
        $this->assertIssue($items[1], 'POSSIBLE_CUSTOMER_MATCH', 'warning');
        self::assertSame([], $items[2]->issues);
        $this->assertSummary($run, ready: 1, reviewRequired: 1, blocked: 1, sourceReady: 3);
        self::assertSame(['READY', 'READY', 'READY'], $items->pluck('service_category')->all());
        self::assertSame($domainBefore, $this->domainSnapshot());
        self::assertSame($evidenceBefore, $this->phaseOneSnapshot());
        self::assertTrue($held->fresh()->migration_hold);
        self::assertFalse($existing->fresh()->migration_hold);
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
    }

    public function test_raw_numeric_identity_warnings_remain_ready_while_identity_errors_are_retained_as_blocked_items(): void
    {
        $batch = $this->stage([
            $this->identity('1234567890123', ['CustomerID' => 1234567890123, 'Phone' => '612345678']),
            $this->identity('SYNTHETIC-NO-NAME', ['Name' => null]),
        ], 'xlsx');
        self::assertSame('number', $batch->rows()->orderBy('source_row')->first()->source_types['CustomerID']);

        $run = $this->prepare($batch);
        $items = $run->items()->orderBy('source_row')->get();

        self::assertSame(['READY', 'BLOCKED'], $items->pluck('identity_readiness')->all());
        self::assertSame('1234567890123', $items[0]->identity_payload['CustomerID']);
        self::assertSame('612345678', $items[0]->identity_payload['Phone']);
        $this->assertIssue($items[0], 'NUMERIC_IDENTIFIER_CONVERTED', 'warning');
        $this->assertIssue($items[0], 'PHONE_FORMAT', 'warning');
        $this->assertIssue($items[1], 'REQUIRED', 'error');
        $this->assertSummary($run, ready: 1, blocked: 1, sourceReady: 1);
    }

    public function test_every_duplicate_identity_is_kept_blocked_after_numeric_canonicalization_and_invalid_ids_have_no_operation_key(): void
    {
        $batch = $this->stage([
            $this->identity('7', ['CustomerID' => 7]),
            $this->identity('7', ['Name' => 'Synthetic other duplicate']),
            $this->identity('0007'),
            $this->identity('SYNTHETIC-MISSING-ID', ['CustomerID' => null]),
        ], 'xlsx');
        $before = $this->phaseOneSnapshot();

        $run = $this->prepare($batch);
        $items = $run->items()->orderBy('source_row')->get();

        self::assertCount(4, $items);
        self::assertSame(['BLOCKED', 'BLOCKED', 'READY', 'BLOCKED'], $items->pluck('identity_readiness')->all());
        self::assertSame(['7', '7', '0007', null], $items->pluck('legacy_customer_id')->all());
        $this->assertIssue($items[0], 'DUPLICATE_CUSTOMER_ID', 'error');
        $this->assertIssue($items[1], 'DUPLICATE_CUSTOMER_ID', 'error');
        self::assertNotEmpty($items[0]->operation_key);
        self::assertSame($items[0]->operation_key, $items[1]->operation_key);
        self::assertNull($items[3]->operation_key);
        $this->assertSummary($run, ready: 1, blocked: 3, sourceReady: 1);
        self::assertSame($before, $this->phaseOneSnapshot());
    }

    #[DataProvider('unauthorizedActors')]
    public function test_fresh_active_administrator_authorization_precedes_status_and_evidence_validation(string $role, bool $active): void
    {
        $batch = $this->stage([$this->identity()]);
        $actor = User::factory()->create(['role' => $role, 'active' => $active]);
        $actor->role = 'ADMIN';
        $actor->active = true;
        $before = $this->persistenceSnapshot();
        $filesBefore = $this->privateFiles();

        $this->assertForbidden(fn () => $this->prepare($batch, '', $actor));

        self::assertSame($before, $this->persistenceSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
    }

    public static function unauthorizedActors(): iterable
    {
        yield 'active meter agent' => ['METER_AGENT', true];
        yield 'inactive administrator' => ['ADMIN', false];
        yield 'inactive meter agent' => ['METER_AGENT', false];
    }

    public function test_a_deleted_actor_cannot_plan_using_a_stale_administrator_object(): void
    {
        $batch = $this->stage([$this->identity()]);
        $actor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $actor->delete();
        $before = $this->persistenceSnapshot();

        $this->assertForbidden(fn () => $this->prepare($batch, 'ACTIVE', $actor));

        self::assertSame($before, $this->persistenceSnapshot());
    }

    public function test_fresh_stored_privileges_are_authoritative_over_restricted_in_memory_actor_attributes(): void
    {
        $batch = $this->stage([$this->identity()]);
        $this->admin->role = 'METER_AGENT';
        $this->admin->active = false;

        $run = $this->prepare($batch);

        self::assertSame($this->admin->id, $run->created_by);
        self::assertSame('ADMIN', $this->admin->fresh()->role);
        self::assertTrue($this->admin->fresh()->active);
        $this->assertSummary($run, ready: 1, sourceReady: 1);
    }

    #[DataProvider('authorizationRevocations')]
    public function test_revocation_after_the_first_fresh_read_is_rechecked_before_any_plan_is_persisted(array $revocation): void
    {
        $batch = $this->stage([$this->identity()]);
        $baseLevel = DB::connection()->transactionLevel();
        $evidenceBefore = $this->phaseOneSnapshot();
        $auditBefore = $this->newAuditSnapshot();
        $filesBefore = $this->privateFiles();
        $armed = true;
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$armed, &$revoked, $baseLevel, $revocation): void {
            if ($armed && ! $revoked && $this->readsTable($query->sql, 'users')
                && $query->connection->transactionLevel() === $baseLevel) {
                $revoked = true;
                User::query()->whereKey($this->admin->id)->update($revocation);
            }
        });

        try {
            $this->assertForbidden(fn () => $this->prepare($batch));
        } finally {
            $armed = false;
        }

        self::assertTrue($revoked, 'Planning must perform an initial fresh authorization check before its persistence transaction.');
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        self::assertSame($auditBefore, $this->newAuditSnapshot());
        self::assertSame($evidenceBefore, $this->phaseOneSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        foreach ($revocation as $field => $value) {
            self::assertSame($value, $this->admin->fresh()->{$field});
        }
    }

    public static function authorizationRevocations(): iterable
    {
        yield 'role revoked' => [['role' => 'METER_AGENT']];
        yield 'administrator deactivated' => [['active' => false]];
    }

    public function test_the_final_actor_share_lock_and_all_new_audit_inserts_are_in_the_same_transaction(): void
    {
        $batch = $this->stage([$this->identity()]);
        $baseLevel = DB::connection()->transactionLevel();
        [, $queries] = $this->captureQueries(fn () => $this->prepare($batch));
        $firstWrite = null;
        $shareLocks = [];
        $writtenTables = [];
        foreach ($queries as $index => $query) {
            if ($this->readsTable($query['sql'], 'users') && str_contains(strtolower($query['sql']), 'for share')) {
                $shareLocks[$index] = $query;
            }
            if ($this->isMutation($query['sql'])) {
                $firstWrite ??= $index;
                self::assertGreaterThan($baseLevel, $query['level']);
                foreach (self::NEW_AUDIT_TABLES as $table) {
                    if ($this->touchesTable($query['sql'], $table)) {
                        $writtenTables[$table] = true;
                    }
                }
            }
        }

        self::assertNotNull($firstWrite);
        self::assertNotEmpty($shareLocks, 'The final fresh ADMIN check must hold FOR SHARE while the audit is persisted.');
        $lastShare = array_key_last($shareLocks);
        self::assertLessThan($firstWrite, $lastShare);
        self::assertGreaterThan($baseLevel, $shareLocks[$lastShare]['level']);
        self::assertEqualsCanonicalizing(self::NEW_AUDIT_TABLES, array_keys($writtenTables));
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        $this->assertOnlyPlanningInserts($queries);
    }

    #[DataProvider('damagedEvidence')]
    public function test_invalid_saved_phase_one_evidence_is_rejected_without_repairing_it_or_deleting_the_frozen_source(string $damage): void
    {
        $batch = $this->stage($damage === 'failed_batch' ? [] : [$this->identity()]);
        $row = $batch->rows()->first();
        $disk = Storage::disk('customer-imports');
        switch ($damage) {
            case 'checksum':
                $disk->put($batch->storage_path, $disk->get($batch->storage_path)."\nSynthetic changed source\n");
                break;
            case 'missing_file':
                $disk->delete($batch->storage_path);
                break;
            case 'row_fingerprint':
                DB::table('customer_import_rows')->where('id', $row->id)->update(['fingerprint' => str_repeat('0', 64)]);
                break;
            case 'normalized_values':
                $row->forceFill(['normalized_values' => array_replace($row->normalized_values, ['Name' => 'Synthetic corrupt identity'])])->save();
                break;
            case 'unreadable_encrypted_row':
                DB::table('customer_import_rows')->where('id', $row->id)->update(['source_values' => 'synthetic-invalid-ciphertext']);
                break;
            case 'source_values':
                $row->forceFill(['source_values' => array_replace($row->source_values, ['Name' => 'Synthetic changed source evidence'])])->save();
                break;
            case 'source_types':
                $row->forceFill(['source_types' => array_replace($row->source_types, ['CustomerID' => 'number'])])->save();
                break;
            case 'summary_total':
                $summary = $batch->summary;
                $summary['total']++;
                $batch->forceFill(['summary' => $summary])->save();
                break;
            case 'summary_categories':
                $summary = $batch->summary;
                $summary['ready'] = 0;
                $summary['conflict'] = 1;
                $batch->forceFill(['summary' => $summary])->save();
                break;
            case 'manifest':
                $batch->forceFill(['manifest_hash' => str_repeat('0', 64)])->save();
                break;
            case 'unsupported_phase_one_policy':
                $batch->forceFill(['policy_version' => 'customer-preview-v0'])->save();
                break;
            case 'missing_row':
                DB::table('customer_import_rows')->where('id', $row->id)->delete();
                break;
            case 'failed_batch':
                self::assertSame('FAILED', $batch->status);
                break;
        }
        $before = $this->persistenceSnapshot();
        $filesBefore = $this->privateFiles();
        $baseLevel = DB::connection()->transactionLevel();

        $this->assertPlanRejected(fn () => $this->prepare($batch));

        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        self::assertSame($before, $this->persistenceSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
    }

    public static function damagedEvidence(): iterable
    {
        foreach ([
            'checksum', 'missing_file', 'row_fingerprint', 'normalized_values', 'unreadable_encrypted_row',
            'source_values', 'source_types', 'summary_total', 'summary_categories', 'manifest', 'unsupported_phase_one_policy', 'missing_row', 'failed_batch',
        ] as $damage) {
            yield $damage => [$damage];
        }
    }

    #[DataProvider('auditFailureStages')]
    public function test_persistence_failure_rolls_back_the_entire_new_plan_but_preserves_prior_audits_and_frozen_sources(string $table): void
    {
        $priorBatch = $this->stage([$this->identity('SYNTHETIC-PRIOR-PLAN')]);
        $this->prepare($priorBatch);
        $batch = $this->stage([$this->identity('SYNTHETIC-ROLLBACK-A'), $this->identity('SYNTHETIC-ROLLBACK-B')]);
        $before = $this->persistenceSnapshot();
        $filesBefore = $this->privateFiles();
        $baseLevel = DB::connection()->transactionLevel();
        $armed = true;
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$armed, &$injected, $table): void {
            if ($armed && ! $injected && preg_match('/\A\s*insert\s+into\b/i', $query->sql) === 1 && $this->touchesTable($query->sql, $table)) {
                $injected = true;
                throw new QueryException($query->connectionName, $query->sql, $query->bindings, new RuntimeException('Synthetic identity audit persistence failure'));
            }
        });

        try {
            try {
                $this->prepare($batch);
                self::fail('A partially persisted identity plan must never be reported as successful.');
            } catch (QueryException|ValidationException $exception) {
                self::assertTrue($injected);
                if ($exception instanceof ValidationException) {
                    self::assertArrayHasKey('identity_plan', $exception->errors());
                }
            }
        } finally {
            $armed = false;
        }

        self::assertTrue($injected);
        self::assertSame($baseLevel, DB::connection()->transactionLevel());
        self::assertSame($before, $this->persistenceSnapshot());
        self::assertSame($filesBefore, $this->privateFiles());
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
    }

    public static function auditFailureStages(): iterable
    {
        yield 'after real item insert' => ['customer_import_run_items'];
        yield 'after real event insert' => ['customer_import_events'];
    }

    public function test_customer_and_empty_binding_context_reads_remain_batched_at_five_hundred_source_rows(): void
    {
        config(['customer-imports.max_rows' => 1000]);
        $counts = [];
        foreach ([10, 500] as $size) {
            $inputs = [];
            foreach (range(1, $size) as $number) {
                $inputs[] = $this->identity('SYNTHETIC-SCALE-'.$size.'-'.$number, [
                    'Phone' => '07'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
                ]);
            }
            $batch = $this->stage($inputs);
            [$run, $queries] = $this->captureQueries(fn () => $this->prepare($batch));
            $this->assertSummary($run, ready: $size, sourceReady: $size);
            self::assertSame($size, $run->items()->count());
            $lookups = array_values(array_filter($queries, fn (array $query): bool => $this->readsTable($query['sql'], 'customers')
                || $this->readsTable($query['sql'], 'customer_identity_bindings')));
            $counts[$size] = count($lookups);
            foreach (['customers', 'customer_identity_bindings'] as $table) {
                self::assertNotEmpty(array_filter($lookups, fn (array $query): bool => $this->readsTable($query['sql'], $table)), 'Planning must freshly check '.$table.'.');
            }
            $this->assertOnlyPlanningInserts($queries);
        }

        self::assertLessThanOrEqual(16, $counts[500], 'Customer and binding context must be read in batches, not once per row.');
        self::assertLessThanOrEqual($counts[10] + 8, $counts[500]);
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
        self::assertSame(0, Customer::query()->count());
    }

    public function test_audit_models_reject_normal_updates_and_deletes_before_any_sql_mutation(): void
    {
        $batch = $this->stage([$this->identity()]);
        $run = $this->prepare($batch);
        $models = [$run, $run->items()->sole(), CustomerImportEvent::query()->where('run_id', $run->id)->sole()];
        $before = $this->newAuditSnapshot();

        foreach ($models as $saved) {
            foreach (['update', 'delete'] as $operation) {
                [, $queries] = $this->captureQueries(function () use ($saved, $operation): void {
                    $model = $saved->fresh();
                    try {
                        if ($operation === 'update') {
                            $model->forceFill(['created_at' => now()->subMinute()])->save();
                        } else {
                            $model->delete();
                        }
                        self::fail('Immutable audit models must reject normal '.$operation.' operations.');
                    } catch (LogicException $exception) {
                        self::assertNotSame('', $exception->getMessage());
                    }
                });
                self::assertSame([], array_values(array_filter($queries, fn (array $query): bool => $this->isMutation($query['sql']))));
            }
        }

        self::assertSame($before, $this->newAuditSnapshot());
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
    }

    public function test_raw_sql_cannot_update_or_delete_saved_audits_and_expected_trigger_failures_leave_the_test_transaction_usable(): void
    {
        $batch = $this->stage([$this->identity()]);
        $run = $this->prepare($batch);
        $models = [$run, $run->items()->sole(), CustomerImportEvent::query()->where('run_id', $run->id)->sole()];
        $before = $this->newAuditSnapshot();

        foreach ($models as $model) {
            $update = $this->assertDatabaseRejected(fn () => DB::table($model->getTable())->where('id', $model->id)->update(['id' => $model->id]));
            self::assertNotSame('23503', $update->errorInfo[0] ?? null, 'An immutable update must not merely fail because of a foreign key.');
            $delete = $this->assertDatabaseRejected(fn () => DB::table($model->getTable())->where('id', $model->id)->delete());
            self::assertNotSame('23503', $delete->errorInfo[0] ?? null, 'Deletion must be rejected by audit immutability, not just existing children.');
        }

        self::assertSame($before, $this->newAuditSnapshot());
    }

    public function test_audit_evidence_cannot_be_truncated_even_with_cascade(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-NO-TRUNCATE')]);
        $this->prepare($batch);
        $before = $this->persistenceSnapshot();

        foreach ([...self::NEW_AUDIT_TABLES, 'customer_identity_bindings'] as $table) {
            if (getenv('BELBUR_ISOLATED_ROOT') === base_path()) {
                // No-reset rehearsals reject the statement before it reaches PostgreSQL.
                try {
                    DB::statement('TRUNCATE TABLE '.$table.' CASCADE');
                    self::fail('The isolated SQL guard must prevent truncation.');
                } catch (RuntimeException $exception) {
                    self::assertSame('Database resets are forbidden in the isolated regression run.', $exception->getMessage());
                }
            } else {
                $this->assertDatabaseRejected(fn () => DB::statement('TRUNCATE TABLE '.$table.' CASCADE'), '55000');
            }
        }

        self::assertSame($before, $this->persistenceSnapshot());
    }

    public function test_bindings_cannot_claim_execution_while_the_stage_is_planning_only(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-DISABLED-BINDING')]);
        $run = $this->prepare($batch);
        $item = $run->items()->sole();
        $customer = $this->customer();

        $this->assertDatabaseRejected(fn () => DB::table('customer_identity_bindings')->insert([
            'id' => (string) Str::uuid(), 'source_system' => $run->source_system,
            'legacy_customer_id' => $item->legacy_customer_id, 'customer_id' => $customer->id,
            'run_item_id' => $item->id, 'created_by' => $this->admin->id, 'applied_at' => now(),
            'identity_fingerprint' => $item->identity_fingerprint, 'payload_hash' => $item->payload_hash,
            'operation_key' => $item->operation_key,
        ]), '23514');

        self::assertSame(0, DB::table('customer_identity_bindings')->count());
    }

    public function test_all_four_new_tables_have_enabled_immutability_triggers_and_only_restricted_foreign_keys(): void
    {
        foreach ([...self::NEW_AUDIT_TABLES, 'customer_identity_bindings'] as $table) {
            $triggers = DB::select(<<<'SQL'
                SELECT tgtype::integer AS trigger_type, pg_get_functiondef(tgfoid) AS function_definition
                FROM pg_trigger
                WHERE tgrelid = CAST(? AS regclass) AND NOT tgisinternal AND tgenabled <> 'D'
                SQL, [$table]);
            foreach ([16 => 'UPDATE', 8 => 'DELETE', 32 => 'TRUNCATE'] as $bit => $operation) {
                $guards = array_filter($triggers, static fn (object $trigger): bool => (((int) $trigger->trigger_type & $bit) !== 0)
                    && preg_match('/\bRAISE\b/i', $trigger->function_definition) === 1);
                self::assertNotEmpty($guards, $table.' must reject raw '.$operation.' using an enabled database trigger.');
            }
            $foreignKeys = Schema::getForeignKeys($table);
            self::assertNotEmpty($foreignKeys, $table.' must retain restricted references to its audit parents.');
            foreach ($foreignKeys as $foreignKey) {
                self::assertSame('restrict', strtolower($foreignKey['on_delete']), $table.' must not cascade away audit evidence.');
            }
        }
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
    }

    public function test_composite_item_foreign_keys_enforce_both_run_batch_and_source_row_batch_membership(): void
    {
        $firstBatch = $this->stage([$this->identity('SYNTHETIC-FK-A')]);
        $secondBatch = $this->stage([$this->identity('SYNTHETIC-FK-B')]);
        $firstRun = $this->prepare($firstBatch);
        $secondRun = $this->prepare($secondBatch);
        $firstItem = $firstRun->items()->sole();
        $secondItem = $secondRun->items()->sole();
        $firstEmptyRun = $this->copyRun($firstRun);
        $secondEmptyRun = $this->copyRun($secondRun);
        $foreignKeys = Schema::getForeignKeys('customer_import_run_items');
        foreach ([['run_id', 'customer_import_runs'], ['source_row_id', 'customer_import_rows']] as [$column, $parent]) {
            $matches = array_values(array_filter($foreignKeys, static fn (array $key): bool => $key['columns'] === [$column, 'batch_id']));
            self::assertCount(1, $matches);
            self::assertSame($parent, $matches[0]['foreign_table']);
            self::assertSame(['id', 'batch_id'], $matches[0]['foreign_columns']);
            self::assertSame('restrict', strtolower($matches[0]['on_delete']));
        }

        $this->assertDatabaseRejected(fn () => $this->copyItem($firstItem, ['run_id' => $secondEmptyRun->id]), '23503');
        $this->assertDatabaseRejected(fn () => $this->copyItem($firstItem, [
            'run_id' => $firstEmptyRun->id, 'source_row_id' => $secondItem->source_row_id,
        ]), '23503');
        self::assertSame(0, $firstEmptyRun->items()->count());
        self::assertSame(0, $secondEmptyRun->items()->count());
        $failure = $this->assertDatabaseRejected(fn () => DB::table('customer_import_rows')->where('id', $firstItem->source_row_id)->delete());
        // PostgreSQL versions distinguish RESTRICT violations from general FK violations.
        self::assertContains($failure->errorInfo[0] ?? null, ['23001', '23503']);
        self::assertStringContainsString('customer_import_run_items_source_row_id_batch_id_foreign', $failure->getMessage());
    }

    public function test_ready_operation_keys_are_unique_only_within_a_run_and_blocked_duplicates_remain_insertable(): void
    {
        $batch = $this->stage([$this->identity('SYNTHETIC-KEY-A'), $this->identity('SYNTHETIC-KEY-B')]);
        $seed = $this->prepare($batch);
        $items = $seed->items()->orderBy('source_row')->get();
        $readyRun = $this->copyRun($seed);
        $this->copyItem($items[0], ['run_id' => $readyRun->id]);

        $this->assertDatabaseRejected(fn () => $this->copyItem($items[1], [
            'run_id' => $readyRun->id, 'operation_key' => $items[0]->operation_key,
        ]), '23505');

        $blockedRun = $this->copyRun($seed);
        foreach ($items as $item) {
            $this->copyItem($item, [
                'run_id' => $blockedRun->id, 'identity_readiness' => 'BLOCKED',
                'operation_key' => $items[0]->operation_key,
                'issues' => [['code' => 'DUPLICATE_CUSTOMER_ID', 'field' => 'CustomerID', 'message' => 'Synthetic duplicate key constraint fixture.', 'severity' => 'error']],
            ]);
        }
        self::assertSame(2, $blockedRun->items()->where('identity_readiness', 'BLOCKED')->count());
        self::assertSame(1, $readyRun->items()->count());
        self::assertSame(2, $seed->items()->count());
        self::assertSame(0, DB::table('customer_identity_bindings')->count());
    }

    public function test_migration_hold_defaults_to_false_is_not_fillable_and_cannot_be_released_through_orm_or_sql(): void
    {
        $customer = $this->customer()->fresh();
        self::assertFalse($customer->migration_hold);
        self::assertFalse($customer->isFillable('migration_hold'));
        self::assertContains($customer->getCasts()['migration_hold'] ?? null, ['bool', 'boolean']);
        $customer->forceFill(['migration_hold' => true])->save();
        $before = $customer->fresh()->getRawOriginal();

        [, $queries] = $this->captureQueries(function () use ($customer): void {
            try {
                $customer->fresh()->forceFill(['migration_hold' => false])->save();
                self::fail('Normal model saves must not release a migration hold.');
            } catch (LogicException|ValidationException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        });
        self::assertSame([], array_values(array_filter($queries, fn (array $query): bool => $this->isMutation($query['sql']))));
        $this->assertDatabaseRejected(fn () => DB::table('customers')->where('id', $customer->id)->update(['migration_hold' => false]));
        self::assertTrue($customer->fresh()->migration_hold);
        self::assertSame($before, $customer->fresh()->getRawOriginal());
    }

    private function stage(array $rows, string $format = 'csv'): CustomerImportBatch
    {
        $file = match ($format) {
            'csv' => CustomerImportFixture::csv($rows),
            'xlsx' => CustomerImportFixture::xlsx($rows),
        };
        $this->temporaryPaths[] = $file->getPathname();

        return app(CustomerImportPreview::class)->stage($file, $this->admin);
    }

    private function prepare(CustomerImportBatch $batch, string $status = 'ACTIVE', ?User $actor = null): CustomerImportRun
    {
        return app(CustomerIdentityPlanning::class)->prepare($batch, $actor ?? $this->admin, $status);
    }

    private function identity(string $id = 'SYNTHETIC-IDENTITY-001', array $overrides = []): array
    {
        return array_replace(['CustomerID' => $id, 'Name' => 'Synthetic identity '.$id, 'Phone' => '0700000000'], $overrides);
    }

    private function customer(array $overrides = []): Customer
    {
        return Customer::query()->create(array_replace([
            'customer_number' => 'SYN-'.Str::upper(Str::random(12)), 'name' => 'Synthetic preexisting customer',
            'phone' => null, 'legacy_customer_id' => null, 'status' => 'ACTIVE',
        ], $overrides));
    }

    private function copyRun(CustomerImportRun $seed): CustomerImportRun
    {
        $copy = $seed->replicate();
        $copy->forceFill(['id' => (string) Str::uuid()])->save();

        return $copy;
    }

    private function copyItem(Model $seed, array $overrides): Model
    {
        $copy = $seed->replicate();
        $copy->forceFill($overrides)->save();

        return $copy;
    }

    private function assertSummary(CustomerImportRun $run, int $ready = 0, int $reviewRequired = 0, int $blocked = 0, int $sourceReady = 0): void
    {
        self::assertEquals([
            'total' => $ready + $reviewRequired + $blocked, 'ready' => $ready,
            'review_required' => $reviewRequired, 'blocked' => $blocked, 'source_ready' => $sourceReady,
        ], $run->fresh()->summary);
    }

    private function assertHash(string $hash): void
    {
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $hash);
    }

    private function assertIssue(Model $item, string $code, string $severity): void
    {
        self::assertNotEmpty(array_filter($item->issues, static fn (array $issue): bool => $issue['code'] === $code && $issue['severity'] === $severity), 'Expected '.$code.'.');
        foreach ($item->issues as $issue) {
            self::assertSame(['code', 'field', 'message', 'severity'], array_keys($issue));
            self::assertContains($issue['field'], ['CustomerID', 'Name', 'Phone']);
        }
    }

    private function assertPlanningEvent(CustomerImportRun $run, CustomerImportBatch $batch, array $sourceValues): void
    {
        $event = CustomerImportEvent::query()->where('run_id', $run->id)->sole();
        self::assertSame($batch->id, $event->batch_id);
        self::assertSame($this->admin->id, (int) $event->actor_id);
        self::assertTrue($event->created_at->equalTo(now()));
        self::assertIsArray($event->metadata);
        $metadata = json_encode($event->metadata, JSON_THROW_ON_ERROR);
        foreach ($sourceValues as $values) {
            foreach (['CustomerID', 'Name', 'Phone', 'DisconnectedNote'] as $field) {
                if (($values[$field] ?? '') !== '' && $values[$field] !== null) {
                    self::assertStringNotContainsString($values[$field], $metadata, 'Planning event metadata must not contain source PII.');
                }
            }
        }
        self::assertStringNotContainsString($batch->storage_path, $metadata);
        self::assertStringNotContainsString($batch->source_name, $metadata);
    }

    private function assertPlanRejected(Closure $action): void
    {
        try {
            $action();
            self::fail('Invalid identity planning input must be rejected without new audit persistence.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('identity_plan', $exception->errors());
        }
    }

    private function assertForbidden(Closure $action): void
    {
        try {
            $action();
            self::fail('Only a fresh active administrator may prepare an identity plan.');
        } catch (AuthorizationException $exception) {
            self::assertSame(403, $exception->status() ?? 403);
        }
    }

    private function assertDatabaseRejected(Closure $action, ?string $state = null): QueryException
    {
        $baseLevel = DB::connection()->transactionLevel();
        try {
            // Roll back the failed statement to a savepoint before inspecting any retained evidence.
            DB::transaction(fn () => $action());
            self::fail('The database must reject this mutation even when model guards are bypassed.');
        } catch (QueryException $exception) {
            self::assertSame($baseLevel, DB::connection()->transactionLevel());
            if ($state !== null) {
                self::assertSame($state, $exception->errorInfo[0] ?? null);
            }

            return $exception;
        }
    }

    private function tableSnapshot(string $table, array $where = []): array
    {
        return DB::table($table)->where($where)->get()->map(static fn (object $row): array => (array) $row)
            ->sortBy(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))->values()->all();
    }

    private function domainSnapshot(): array
    {
        $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), [
            ...self::NEW_AUDIT_TABLES, ...self::PHASE_ONE_TABLES, 'migrations', 'sessions', 'cache', 'cache_locks',
        ]));
        sort($tables);
        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table] = $this->tableSnapshot($table);
        }

        return $snapshot;
    }

    private function phaseOneSnapshot(): array
    {
        $snapshot = [];
        foreach (self::PHASE_ONE_TABLES as $table) {
            $snapshot[$table] = $this->tableSnapshot($table);
        }

        return $snapshot;
    }

    private function newAuditSnapshot(): array
    {
        $snapshot = [];
        foreach (self::NEW_AUDIT_TABLES as $table) {
            $snapshot[$table] = $this->tableSnapshot($table);
        }

        return $snapshot;
    }

    private function persistenceSnapshot(): array
    {
        return ['domain' => $this->domainSnapshot(), 'phase_one' => $this->phaseOneSnapshot(), 'plans' => $this->newAuditSnapshot()];
    }

    private function privateFiles(): array
    {
        $disk = Storage::disk('customer-imports');
        $paths = $disk->allFiles();
        sort($paths);
        $files = [];
        foreach ($paths as $path) {
            $files[$path] = ['contents' => $disk->get($path), 'visibility' => $disk->getVisibility($path)];
        }

        return $files;
    }

    /** @return array{mixed,list<array{sql:string,level:int}>} */
    private function captureQueries(Closure $action): array
    {
        $queries = [];
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$armed): void {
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

    private function readsTable(string $sql, string $table): bool
    {
        return preg_match('/\A\s*(?:select|with)\b/i', $sql) === 1 && $this->touchesTable($sql, $table);
    }

    private function touchesTable(string $sql, string $table): bool
    {
        $sql = str_replace(['"', '`'], '', strtolower($sql));

        return preg_match('/\b(?:from|join|into|update|truncate(?:\s+table)?)\s+(?:[a-z_][a-z0-9_]*\.)?'.preg_quote($table, '/').'\b/', $sql) === 1;
    }

    private function isMutation(string $sql): bool
    {
        return preg_match('/\b(?:insert\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+/i', $sql) === 1;
    }

    private function assertOnlyPlanningInserts(array $queries): void
    {
        foreach ($queries as $query) {
            if (! $this->isMutation($query['sql'])) {
                continue;
            }
            self::assertMatchesRegularExpression('/\A\s*insert\s+into\b/i', $query['sql'], 'Planning must never update or delete saved evidence or domain data.');
            self::assertNotEmpty(array_filter(self::NEW_AUDIT_TABLES, fn (string $table): bool => $this->touchesTable($query['sql'], $table)), 'Planning may insert only runs, run items, and events.');
        }
    }

    private function seedDomainHistory(): void
    {
        $customer = $this->customer(['legacy_customer_id' => 'SYNTHETIC-DOMAIN-HISTORY']);
        $customer->forceFill(['migration_hold' => true])->save();
        $customer->connections()->create([
            'connection_number' => 'SYNTHETIC-DOMAIN-CONNECTION', 'status' => 'PENDING',
        ]);
        $customer->accountAdjustments()->create([
            'type' => 'DEBIT_ADJUSTMENT', 'amount' => '2.00', 'adjustment_date' => '2020-03-01',
            'reason' => 'Synthetic existing ledger evidence', 'created_by' => $this->admin->id,
        ]);
    }
}
