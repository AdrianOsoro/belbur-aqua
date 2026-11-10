<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityImportSnapshot;
use App\Imports\Customers\CustomerIdentityLocalEnvironment;
use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportBackupVerification;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerIdentityLocalAuthorization;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerIdentityPermit;
use App\Models\CustomerIdentityReconciliation;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AccountSnapshotFixture;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

/** Synthetic NONRESET tests: normal migrations on a new owned database, then manual transactions. */
final class CustomerIdentityLocalImportTest extends TestCase
{
    private static ?array $ownedDatabase = null;

    private ?string $originalDefault = null;

    private bool $privateTransaction = false;

    private User $admin;

    private AccountSnapshotFixture $financial;

    protected function setUp(): void
    {
        // The root guard must see testing/belbur_aqua_test BEFORE changing configuration.
        parent::setUp();
        if (getenv('BELBUR_ISOLATED_ROOT') !== base_path()) {
            $this->markTestSkipped('Local identity tests require the owned isolated runner; never use an existing dev database.');
        }
        $this->originalDefault = config('database.default');
        $root = DB::connection($this->originalDefault);
        $identity = $root->selectOne("SELECT current_database() AS name, current_setting('data_directory') AS directory, host(inet_server_addr()) AS address, inet_server_port() AS port");
        $directory = realpath(dirname(base_path()).'/pgdata');
        self::assertSame('testing', app()->environment());
        self::assertSame('belbur_aqua_test', $identity->name);
        self::assertNotFalse($directory);
        self::assertSame($directory, realpath($identity->directory));
        self::assertSame('127.0.0.1', $identity->address);
        self::assertNotSame(5432, (int) $identity->port);
        self::assertSame((int) $root->getConfig('port'), (int) $identity->port);
        self::assertSame(0, $root->transactionLevel());
        $owner = [$directory, (int) $identity->port];
        $existing = $root->selectOne("SELECT oid::text AS oid FROM pg_catalog.pg_database WHERE datname = 'belbur_aqua_dev'");
        if ($existing === null) {
            $root->statement('CREATE DATABASE belbur_aqua_dev');
        } elseif (self::$ownedDatabase !== [...$owner, $existing->oid]) {
            throw new RuntimeException('Refusing a pre-existing/unowned belbur_aqua_dev database.');
        }
        $configuration = config('database.connections.'.$this->originalDefault);
        unset($configuration['read'], $configuration['write']);
        $configuration['database'] = 'belbur_aqua_dev';
        $configuration['url'] = null;
        config(['database.connections.local_test' => $configuration]);
        DB::purge('local_test');
        if ($existing === null) {
            // Never migrate:fresh, refresh, truncate, disable triggers, or drop a database.
            self::assertSame(0, Artisan::call('migrate', ['--database' => 'local_test', '--force' => true, '--no-interaction' => true]), Artisan::output());
        }
        DB::setDefaultConnection('local_test');
        $private = DB::connection('local_test');
        $verified = $private->selectOne("SELECT current_database() AS name, current_setting('data_directory') AS directory, host(inet_server_addr()) AS address, inet_server_port() AS port, (SELECT oid::text FROM pg_catalog.pg_database WHERE datname = current_database()) AS oid");
        self::assertSame('belbur_aqua_dev', $verified->name);
        self::assertSame($directory, realpath($verified->directory));
        self::assertSame($identity->address, $verified->address);
        self::assertSame((int) $identity->port, (int) $verified->port);
        self::$ownedDatabase = [...$owner, $verified->oid];
        $private->beforeExecuting(static function (string $sql): void {
            if (preg_match('/\b(?:TRUNCATE|DROP\s+(?:TABLE|SCHEMA|DATABASE))\b/i', $sql) === 1) {
                throw new RuntimeException('Resets are forbidden for local identity fixtures.');
            }
        });
        // No transaction starts until the private schema is ready.
        $private->beginTransaction();
        $this->privateTransaction = true;
        app()->instance('env', 'local');
        config(['app.env' => 'local', 'customer-imports.identity_local_enabled' => true]);
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $this->financial = $this->financialFixture();
    }

    protected function tearDown(): void
    {
        try {
            $this->travelBack();
            if ($this->privateTransaction) {
                $private = DB::connection('local_test');
                while ($private->transactionLevel() > 0) {
                    $private->rollBack();
                }
                DB::disconnect('local_test');
            }
            if ($this->originalDefault !== null) {
                DB::setDefaultConnection($this->originalDefault);
            }
            if (isset($this->app)) {
                app()->instance('env', 'testing');
                config(['app.env' => 'testing']);
            }
        } finally {
            // The runner disposes the private cluster. No fixture deletes or schema cleanup.
            parent::tearDown();
        }
    }

    private function service(): CustomerIdentityLocalImport
    {
        return app(CustomerIdentityLocalImport::class);
    }

    private function plan(int $total = 112): CustomerImportRun
    {
        $rows = [];
        for ($i = 1; $i <= $total; $i++) {
            $rows[] = ['CustomerID' => sprintf('SYNTHETIC-LOCAL-%03d', $i), 'Name' => sprintf('Synthetic local identity %03d / joint name', $i), 'Phone' => sprintf('070%07d', $i)];
        }
        $upload = CustomerImportFixture::csv($rows);
        try {
            $batch = app(CustomerImportPreview::class)->stage($upload, $this->admin);
        } finally {
            unlink($upload->getPathname());
        }

        return app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'ACTIVE');
    }

    private function replan(CustomerImportRun $plan): CustomerImportRun
    {
        return app(CustomerIdentityPlanning::class)->prepare(CustomerImportBatch::query()->findOrFail($plan->batch_id), $this->admin, 'ACTIVE');
    }

    private function ids(CustomerImportRun $plan): array
    {
        return $plan->items()->orderBy('id')->pluck('id')->all();
    }

    private function grant(CustomerImportRun $plan, array $ids, array $overrides = []): CustomerIdentityLocalAuthorization
    {
        $identity = app(CustomerIdentityLocalEnvironment::class)->identity();

        // Synthetic metadata only. No backup files/signatures or operator grants are read.
        return CustomerIdentityLocalAuthorization::query()->create(array_replace([
            'authorized_by' => $this->admin->id, 'environment' => 'local', 'database_name' => $identity['database'],
            'database_oid' => $identity['database_oid'], 'server_address' => $identity['server_address'], 'server_port' => $identity['server_port'],
            'enabled' => true, 'backup_manifest' => 'synthetic-local.manifest.json',
            'backup_sha256' => str_repeat('a', 64), 'verification_hash' => str_repeat('b', 64),
            'source_checksum' => $plan->source_checksum, 'pilot_selection_hash' => $this->service()->selectionHash($plan, $ids),
            'issued_at' => CarbonImmutable::now('UTC')->subSecond(), 'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
        ], $overrides));
    }

    private function pilot(CustomerImportRun $plan, ?array $ids = null): CustomerIdentityPermit
    {
        $ids ??= array_slice($this->ids($plan), 0, 5);
        $this->grant($plan, $ids);

        return $this->service()->approvePilot($plan, $this->admin, $plan->plan_hash, $this->service()->selectionHash($plan, $ids), $ids, 'Synthetic pilot warnings reviewed; identity only.', true);
    }

    private function remainder(CustomerImportRun $plan, CustomerIdentityReconciliation $passed): CustomerIdentityPermit
    {
        return $this->service()->approveRemainder($plan, $this->admin, $plan->plan_hash,
            $this->service()->selectionHash($plan, $this->ids($plan), 'REMAINDER', $passed->id), $passed->id,
            'Separate synthetic remainder approval; identity only.', true);
    }

    private function financialFixture(): AccountSnapshotFixture
    {
        $fixture = new AccountSnapshotFixture;
        $fixture->marker = 'SYNTHETIC-LOCAL-FINANCE-'.Str::uuid();
        $fixture->actor = $this->admin->id;
        $fixture->tariff = DB::table('tariff_schedules')->insertGetId([
            'name' => $fixture->marker, 'effective_from' => '1890-01-01', 'effective_to' => '1890-01-01',
            'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $fixture->actor,
        ]);
        $fixture->customer = Customer::query()->create(['name' => $fixture->marker, 'status' => 'ACTIVE', 'legacy_customer_id' => 'SYNTHETIC-NATIVE']);
        $connection = $fixture->connection($fixture->customer);
        $bill = $fixture->bill($connection, '1990-01-01', '10.00', '1990-01-01 10:00:00');
        $payment = $fixture->payment($fixture->customer, $connection, '2.00', '1990-01-01 11:00:00');
        $fixture->allocate($payment, $bill, '2.00');
        $fixture->adjustment($fixture->customer, 'DEBIT_ADJUSTMENT', '1.00', '1990-01-01', '1990-01-01 12:00:00');

        return $fixture;
    }

    private function rejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('Stale, unscoped or unauthorized evidence must be rejected.');
        } catch (AuthorizationException|ValidationException) {
            // Expected fail-closed application error, not a database error.
        }
    }

    public function test_environment_authorization_validates_backup_target_and_fresh_administrator_even_while_flag_is_off(): void
    {
        $plan = $this->plan(8);
        $ids = array_slice($this->ids($plan), 0, 5);
        $selection = $this->service()->selectionHash($plan, $ids);
        $identity = app(CustomerIdentityLocalEnvironment::class)->identity();
        $this->mock(CustomerImportBackupVerification::class, function ($mock) use ($identity): void {
            $mock->shouldReceive('verify')->with('synthetic-authorize.manifest.json')->andReturn([
                'payload' => ['target_identity' => $identity, 'completed_utc' => CarbonImmutable::now('UTC')->toIso8601String()],
                'manifest_hash' => str_repeat('c', 64), 'archive_hash' => str_repeat('d', 64),
            ]);
        });
        config(['customer-imports.identity_local_enabled' => false]);
        $environment = app(CustomerIdentityLocalEnvironment::class);
        $grant = $environment->authorize($this->admin, 'synthetic-authorize.manifest.json', $plan->source_checksum, $selection);
        self::assertSame($this->admin->id, $grant->authorized_by);
        self::assertSame($selection, $grant->pilot_selection_hash);
        self::assertSame(str_repeat('c', 64), $grant->verification_hash);
        self::assertSame(str_repeat('d', 64), $grant->backup_sha256);
        self::assertFalse(CustomerIdentityExecutionGate::available());
        config(['customer-imports.identity_local_enabled' => true]);
        self::assertSame($grant->id, $environment->assertCurrent()->id);
        User::query()->whereKey($this->admin->id)->update(['active' => false]);
        $this->rejected(fn () => $environment->authorize($this->admin, 'synthetic-authorize.manifest.json', $plan->source_checksum, $selection));
        self::assertNull($environment->current());
        self::assertSame(1, CustomerIdentityLocalAuthorization::query()->count());
        self::assertSame(1, Customer::query()->count());
    }

    public function test_environment_authorization_rejects_a_signed_backup_for_a_different_actual_target(): void
    {
        $identity = app(CustomerIdentityLocalEnvironment::class)->identity();
        $identity['database_oid'] = '1';
        $this->mock(CustomerImportBackupVerification::class, function ($mock) use ($identity): void {
            $mock->shouldReceive('verify')->once()->andReturn([
                'payload' => ['target_identity' => $identity],
                'manifest_hash' => str_repeat('c', 64), 'archive_hash' => str_repeat('d', 64),
            ]);
        });
        $this->rejected(fn () => app(CustomerIdentityLocalEnvironment::class)->authorize(
            $this->admin, 'synthetic-other-target.manifest.json', str_repeat('a', 64), str_repeat('b', 64),
        ));
        self::assertSame(0, CustomerIdentityLocalAuthorization::query()->count());
        self::assertSame(0, CustomerIdentityApproval::query()->count());
    }

    public function test_operator_command_records_only_authorization_and_explicit_disable_revokes_it(): void
    {
        $identity = app(CustomerIdentityLocalEnvironment::class)->identity();
        $this->mock(CustomerImportBackupVerification::class, function ($mock) use ($identity): void {
            $mock->shouldReceive('verify')->once()->andReturn([
                'payload' => ['target_identity' => $identity, 'completed_utc' => CarbonImmutable::now('UTC')->toIso8601String()],
                'manifest_hash' => str_repeat('c', 64), 'archive_hash' => str_repeat('d', 64),
            ]);
        });
        $options = [
            '--actor' => (string) $this->admin->id, '--manifest' => 'synthetic-command.manifest.json',
            '--source-checksum' => str_repeat('a', 64), '--pilot-selection-hash' => str_repeat('b', 64),
        ];
        self::assertSame(1, Artisan::call('customer-import:authorize-local', $options));
        self::assertSame(0, CustomerIdentityLocalAuthorization::query()->count());
        self::assertSame(0, Artisan::call('customer-import:authorize-local', $options + ['--confirm-target' => 'belbur_aqua_dev']));
        self::assertNotNull(app(CustomerIdentityLocalEnvironment::class)->current());
        self::assertSame(0, CustomerIdentityApproval::query()->count());
        self::assertSame(0, CustomerIdentityPermit::query()->count());
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        self::assertSame(1, Customer::query()->count());
        $this->travel(1)->seconds();
        self::assertSame(0, Artisan::call('customer-import:authorize-local', ['--actor' => (string) $this->admin->id, '--disable' => true]));
        self::assertNull(app(CustomerIdentityLocalEnvironment::class)->current());
        self::assertSame(2, CustomerIdentityLocalAuthorization::query()->count());
    }

    public function test_draft_selection_hash_is_deterministic_and_has_no_authorization_or_database_dependency(): void
    {
        config(['customer-imports.identity_local_enabled' => false]);
        $draft = new CustomerImportRun(['plan_hash' => str_repeat('c', 64)]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $hash = $this->service()->selectionHash($draft, [5, 1, 4, 3, 2]);
            self::assertSame(hash('sha256', json_encode([CustomerIdentityLocalImport::POLICY_VERSION, $draft->plan_hash, 'PILOT', [1, 2, 3, 4, 5], null], JSON_THROW_ON_ERROR)), $hash);
            self::assertSame($hash, $this->service()->selectionHash($draft, [1, 2, 3, 4, 5]));
            self::assertNotSame($hash, $this->service()->selectionHash($draft, [1, 2, 3, 4, 6]));
            self::assertNotSame($hash, $this->service()->selectionHash($draft, [1, 2, 3, 4, 5], 'REMAINDER', (string) Str::uuid()));
            self::assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_positive_local_pilot_imports_exactly_five_not_twenty_five_and_preserves_all_financial_state(): void
    {
        $plan = $this->plan();
        $all = $this->ids($plan);
        $ids = [$all[3], $all[17], $all[40], $all[73], $all[111]];
        $before = app(CustomerIdentityImportSnapshot::class)->capture($plan);
        self::assertFalse(CustomerIdentityExecutionGate::available());
        $permit = $this->pilot($plan, $ids);
        self::assertTrue(CustomerIdentityExecutionGate::available());
        self::assertSame(5, $permit->baseline['expected_new']);
        self::assertSame(0, $permit->baseline['expected_identical']);
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        self::assertSame(1, Customer::query()->count());
        self::assertStringNotContainsString('domains', DB::table('customer_identity_permits')->where('id', $permit->id)->value('baseline'));
        $parent = CustomerIdentityApproval::query()->findOrFail($permit->approval_id);
        self::assertTrue($permit->expires_at->lessThanOrEqualTo($parent->expires_at));
        $result = $this->service()->execute($permit, $this->admin); // Default 25 cannot expand five IDs.
        self::assertSame('PASSED', $result->status);
        $counts = $result->report['counts'];
        self::assertSame(112, $counts['source_total']);
        self::assertSame(5, $counts['selected_total']);
        self::assertSame(5, $counts['created']);
        self::assertSame(5, $counts['source_imported']);
        self::assertSame(107, $counts['source_pending']);
        self::assertSame(5, $counts['held']);
        self::assertSame(0, $counts['unexpected_domain_tables']);
        self::assertSame(0, $counts['unexpected_existing_customers']);
        self::assertSame($ids, CustomerIdentityBinding::query()->orderBy('run_item_id')->pluck('run_item_id')->all());
        foreach ($plan->items()->whereIn('id', $ids)->get() as $item) {
            $binding = CustomerIdentityBinding::query()->where('run_item_id', $item->id)->sole();
            $customer = Customer::query()->findOrFail($binding->customer_id);
            self::assertSame($item->identity_payload['CustomerID'], $customer->legacy_customer_id);
            self::assertSame($item->identity_payload['Name'], $customer->name);
            self::assertSame($item->identity_payload['Phone'], $customer->phone);
            self::assertSame('ACTIVE', $customer->status);
            self::assertTrue($customer->migration_hold);
            self::assertMatchesRegularExpression('/\ACUS-[A-Z0-9]{8}\z/', $customer->customer_number);
        }
        self::assertSame($before['domains'], app(CustomerIdentityImportSnapshot::class)->capture($plan, $permit->baseline)['domains']);
        self::assertSame($before['customers']['hash'], $result->report['hashes']['native_customers_after']);
        self::assertSame(1, CustomerIdentityPermit::query()->count()); // Never auto-approve the remainder.
    }

    public function test_reselecting_saved_remainder_recovers_only_the_verified_pilot_scope(): void
    {
        $pilot = $this->plan(8);
        $permit = $this->pilot($pilot);
        $receipt = $this->service()->execute($permit, $this->admin);
        self::assertSame('PASSED', $receipt->status);
        $remainder = app(CustomerIdentityPlanning::class)->prepare(
            CustomerImportBatch::query()->findOrFail($pilot->batch_id), $this->admin, 'ACTIVE',
        );
        self::assertSame(5, $remainder->summary['review_required']);
        self::assertSame(3, $remainder->summary['ready']);
        $this->actingAs($this->admin);

        $this->get(route('admin.customers.import', [
            'batch' => $remainder->batch_id, 'plan' => $remainder->id, 'tab' => 'approval',
        ]))->assertOk()->assertSee('No checkbox selection is needed.');

        Livewire::test('admin.customers.import-customers-legacy')
            ->call('selectExistingBatch', $remainder->batch_id)
            ->call('selectIdentityPlan', $remainder->id)
            ->assertSet('executionPurpose', 'REMAINDER')
            ->assertSet('pilotReconciliationId', (string) $receipt->id)
            ->assertSeeText('No checkbox selection is needed.')
            ->assertSeeText('requiring review of their existing bindings')
            ->assertViewHas('identityLocalReview', fn (array $scope): bool => $scope['purpose'] === 'REMAINDER'
                && $scope['sourceTotal'] === 8 && $scope['outsideScope'] === 0
                && $scope['selectedCount'] === 8 && $scope['canApprove']);

        self::assertSame(1, CustomerIdentityApproval::query()->count());
        self::assertSame(1, CustomerIdentityPermit::query()->count());
        self::assertSame(5, CustomerIdentityBinding::query()->count());
    }

    public function test_report_is_pure_and_reconciliation_is_append_only_with_fresh_admin_authority(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        $this->service()->execute($permit, $this->admin);
        $beforeCustomers = DB::table('customers')->orderBy('id')->get()->toJson();
        $beforeReceipts = CustomerIdentityReconciliation::query()->count();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            self::assertSame('PASSED', $this->service()->report($permit)['status']);
            self::assertSame([], array_values(array_filter(DB::getQueryLog(), fn ($entry): bool => preg_match('/^\s*(?:insert|update|delete|truncate|alter|create)\b/i', $entry['query']) === 1)));
        } finally {
            DB::disableQueryLog();
        }
        $next = $this->service()->reconcile($permit, $this->admin);
        self::assertSame($beforeReceipts + 1, CustomerIdentityReconciliation::query()->count());
        self::assertSame(['counts', 'hashes'], array_keys($next->report));
        foreach ($next->report['counts'] as $value) {
            self::assertIsInt($value);
            self::assertGreaterThanOrEqual(0, $value);
        }
        foreach ($next->report['hashes'] as $value) {
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $value);
        }
        self::assertSame(CustomerIdentityImportSnapshot::hash($next->report), $next->report_hash);
        self::assertSame($beforeCustomers, DB::table('customers')->orderBy('id')->get()->toJson());
        try {
            $next->update(['status' => 'FAILED']);
            self::fail('Reconciliations must be immutable.');
        } catch (LogicException) {
            self::assertSame('PASSED', $next->fresh()->status);
        }
        User::query()->whereKey($this->admin->id)->update(['active' => false]);
        $this->rejected(fn () => $this->service()->reconcile($permit, $this->admin));
        self::assertSame($beforeReceipts + 1, CustomerIdentityReconciliation::query()->count());
    }

    public function test_chunks_resume_only_selected_pending_items_and_do_not_recreate_completed_customers(): void
    {
        $plan = $this->plan(30);
        $permit = $this->pilot($plan);
        $first = $this->service()->execute($permit, $this->admin, 2);
        self::assertSame('INCOMPLETE', $first->status);
        self::assertSame(2, $first->report['counts']['created']);
        self::assertSame(3, $first->report['counts']['pending']);
        $second = $this->service()->execute($permit, $this->admin, 100);
        self::assertSame('PASSED', $second->status);
        self::assertSame(5, $second->report['counts']['created']);
        self::assertSame(5, CustomerIdentityBinding::query()->count());
        self::assertSame(5, $this->service()->execute($permit, $this->admin)->report['counts']['created']);
        self::assertSame(5, CustomerIdentityOutcome::query()->count());
        self::assertSame(6, Customer::query()->count());
        self::assertSame(3, CustomerIdentityReconciliation::query()->count());
    }

    #[DataProvider('invalidSelections')]
    public function test_pilot_requires_five_distinct_ready_belonging_ids_exact_hashes_and_acknowledgment(string $case): void
    {
        $plan = $this->plan(8);
        $ids = array_slice($this->ids($plan), 0, 5);
        $this->grant($plan, $ids);
        $hash = $this->service()->selectionHash($plan, $ids);
        $expectedPlan = $plan->plan_hash;
        $ack = true;
        if ($case === 'four') {
            array_pop($ids);
            $hash = $this->service()->selectionHash($plan, $ids);
        } elseif ($case === 'six') {
            $ids = array_slice($this->ids($plan), 0, 6);
            $hash = $this->service()->selectionHash($plan, $ids);
        } elseif ($case === 'duplicate') {
            $ids[4] = $ids[0];
        } elseif ($case === 'foreign') {
            $other = $this->replan($plan);
            $ids[4] = $this->ids($other)[4];
            $hash = $this->service()->selectionHash($plan, $ids);
        } elseif ($case === 'scope hash') {
            $hash = str_repeat('f', 64);
        } elseif ($case === 'plan hash') {
            $expectedPlan = str_repeat('f', 64);
        } else {
            $ack = false;
        }
        $this->rejected(fn () => $this->service()->approvePilot($plan, $this->admin, $expectedPlan, $hash, $ids, 'Synthetic invalid selection.', $ack));
        self::assertSame(0, CustomerIdentityApproval::query()->count());
        self::assertSame(0, CustomerIdentityPermit::query()->count());
        self::assertSame(1, Customer::query()->count());
    }

    public static function invalidSelections(): array
    {
        return array_map(fn ($case): array => [$case], ['four', 'six', 'duplicate', 'foreign', 'scope hash', 'plan hash', 'acknowledgment']);
    }

    #[DataProvider('invalidGrants')]
    public function test_pilot_is_bound_to_the_current_grant_source_and_selection_and_actual_database(string $case): void
    {
        $plan = $this->plan(8);
        $ids = array_slice($this->ids($plan), 0, 5);
        $overrides = match ($case) {
            'source' => ['source_checksum' => str_repeat('d', 64)],
            'selection' => ['pilot_selection_hash' => str_repeat('d', 64)],
            'database oid' => ['database_oid' => '1'],
            'disabled' => ['enabled' => false],
            'expired' => ['issued_at' => CarbonImmutable::now('UTC')->subHours(2), 'expires_at' => CarbonImmutable::now('UTC')->subHour()],
            default => [],
        };
        $this->grant($plan, $ids, $overrides);
        if ($case === 'flag') {
            config(['customer-imports.identity_local_enabled' => false]);
        }
        $this->rejected(fn () => $this->service()->approvePilot($plan, $this->admin, $plan->plan_hash, $this->service()->selectionHash($plan, $ids), $ids, 'Synthetic mismatched grant.', true));
        self::assertSame(0, CustomerIdentityApproval::query()->count());
        self::assertSame(1, Customer::query()->count());
    }

    public static function invalidGrants(): array
    {
        return array_map(fn ($case): array => [$case], ['source', 'selection', 'database oid', 'disabled', 'expired', 'flag']);
    }

    public function test_local_legacy_execution_cannot_bypass_a_permit_and_caller_scope_tampering_is_ignored(): void
    {
        $plan = $this->plan(30);
        $permit = $this->pilot($plan);
        $parent = CustomerIdentityApproval::query()->findOrFail($permit->approval_id);
        $this->rejected(fn () => app(CustomerIdentityExecution::class)->execute($parent, $this->admin, 100));
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        $this->rejected(fn () => app(CustomerIdentityExecution::class)->execute($parent, $this->admin, 100, $permit));
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        $savedIds = $permit->item_ids;
        $permit->item_ids = $this->ids($plan);
        $permit->selection_hash = str_repeat('e', 64);
        $permit->authorization_id = (string) Str::uuid();
        $result = $this->service()->execute($permit, $this->admin, 100);
        self::assertSame('PASSED', $result->status);
        self::assertSame($savedIds, CustomerIdentityOutcome::query()->orderBy('run_item_id')->pluck('run_item_id')->all());
        $this->rejected(fn () => $this->service()->assertPermit($permit, $parent, $this->ids($plan)[10]));
        try {
            DB::transaction(fn () => DB::table('customer_identity_permits')->where('id', $permit->id)->update(['item_ids' => json_encode($this->ids($plan), JSON_THROW_ON_ERROR)]));
            self::fail('Saved scopes must be immutable in PostgreSQL too.');
        } catch (QueryException) {
            self::assertSame($savedIds, $permit->fresh()->item_ids);
        }
    }

    public function test_expiry_between_rows_preserves_prior_items_and_cannot_resume(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        $armed = true;
        Event::listen(TransactionCommitted::class, function () use (&$armed): void {
            if ($armed && CustomerIdentityOutcome::query()->exists()) {
                $armed = false;
                $this->travel(61)->minutes();
            }
        });
        try {
            $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
            self::assertFalse($armed);
            self::assertSame(1, CustomerIdentityOutcome::query()->count());
            self::assertSame(2, Customer::query()->count());
            $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
            self::assertSame(1, CustomerIdentityOutcome::query()->count());
            self::assertSame('INCOMPLETE', $this->service()->report($permit)['status']);
        } finally {
            $armed = false;
        }
    }

    public function test_latest_revocation_and_fresh_grant_authorizer_and_permit_approver_are_authoritative(): void
    {
        $plan = $this->plan(8);
        $ids = array_slice($this->ids($plan), 0, 5);
        $authorizer = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        $this->grant($plan, $ids, ['authorized_by' => $authorizer->id]);
        $permit = $this->service()->approvePilot($plan, $this->admin, $plan->plan_hash, $this->service()->selectionHash($plan, $ids), $ids, 'Synthetic separate authorizer.', true);
        $this->service()->execute($permit, $this->admin, 1);
        $executor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        User::query()->whereKey($authorizer->id)->update(['active' => false]);
        $this->rejected(fn () => $this->service()->execute($permit, $executor));
        User::query()->whereKey($authorizer->id)->update(['active' => true]);
        User::query()->whereKey($this->admin->id)->update(['role' => 'METER_AGENT']);
        $this->rejected(fn () => $this->service()->execute($permit, $executor));
        User::query()->whereKey($this->admin->id)->update(['role' => 'ADMIN']);
        $this->travel(2)->seconds();
        $replacement = $this->grant($plan, $permit->item_ids);
        self::assertSame($replacement->id, app(CustomerIdentityLocalEnvironment::class)->current()->id);
        $this->rejected(fn () => $this->service()->execute($permit, $executor));
        $this->travel(2)->seconds();
        $this->grant($plan, $permit->item_ids, ['enabled' => false]);
        self::assertNull(app(CustomerIdentityLocalEnvironment::class)->current());
        $this->rejected(fn () => $this->service()->execute($permit, $executor));
        self::assertSame(1, CustomerIdentityOutcome::query()->count());
    }

    public function test_remainder_needs_its_own_explicit_approval_and_derives_107_new_plus_five_identical_receipts(): void
    {
        $plan = $this->plan();
        $pilot = $this->pilot($plan);
        $passed = $this->service()->execute($pilot, $this->admin);
        self::assertSame('PASSED', $passed->status);
        self::assertSame(1, CustomerIdentityApproval::query()->count());
        self::assertSame(1, CustomerIdentityPermit::query()->count());
        $remainderPlan = $this->replan($plan);
        self::assertSame(5, $remainderPlan->summary['review_required']);
        self::assertSame(107, $remainderPlan->summary['ready']);
        $remainder = $this->remainder($remainderPlan, $passed);
        self::assertNotSame($pilot->approval_id, $remainder->approval_id);
        self::assertSame(107, $remainder->baseline['expected_new']);
        self::assertSame(5, $remainder->baseline['expected_identical']);
        self::assertCount(5, $remainder->baseline['source_binding_ids']);
        self::assertCount(6, $remainder->baseline['customer_ids']); // Native fixture plus existing pilot.
        self::assertSame(5, CustomerIdentityBinding::query()->count()); // Approval never executes.
        do {
            $receipt = $this->service()->execute($remainder, $this->admin, 25);
            self::assertNotSame('FAILED', $receipt->status);
        } while ($receipt->status === 'INCOMPLETE');
        self::assertSame('PASSED', $receipt->status);
        self::assertSame(107, $receipt->report['counts']['created']);
        self::assertSame(5, $receipt->report['counts']['identical_retry']);
        self::assertSame(112, $receipt->report['counts']['held']);
        self::assertSame(112, $receipt->report['counts']['source_imported']);
        self::assertSame(0, $receipt->report['counts']['source_pending']);
        self::assertSame(112, CustomerIdentityBinding::query()->count());
        self::assertSame('PASSED', $this->service()->report($pilot)['status']);
        self::assertSame(112, $this->service()->report($pilot)['report']['counts']['source_imported']);
    }

    public function test_a_bound_review_receipt_cannot_be_reapproved_as_a_new_pilot(): void
    {
        $plan = $this->plan(8);
        $pilot = $this->pilot($plan);
        $this->service()->execute($pilot, $this->admin);
        $retryPlan = $this->replan($plan);
        $ids = array_slice($this->ids($retryPlan), 0, 5);
        $this->travel(2)->seconds();
        $this->grant($retryPlan, $ids);
        $this->rejected(fn () => $this->service()->approvePilot($retryPlan, $this->admin, $retryPlan->plan_hash,
            $this->service()->selectionHash($retryPlan, $ids), $ids, 'Synthetic invalid retry pilot.', true));
        self::assertSame(1, CustomerIdentityApproval::query()->count());
        self::assertSame(1, CustomerIdentityPermit::query()->count());
    }

    public function test_direct_local_entry_cannot_skip_preflight_or_reconciliation_after_partial_completion(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        self::assertSame('INCOMPLETE', $this->service()->execute($permit, $this->admin, 2)->status);
        $binding = CustomerIdentityBinding::query()->orderBy('run_item_id')->firstOrFail();
        DB::table('customers')->where('id', $binding->customer_id)->update(['name' => 'Synthetic drift during interruption']);
        $parent = CustomerIdentityApproval::query()->findOrFail($permit->approval_id);
        $this->rejected(fn () => app(CustomerIdentityExecution::class)->execute($parent, $this->admin, 25, $permit));
        $receipt = app(CustomerIdentityExecution::class)->executeLocal($permit, $this->admin, 25);
        self::assertSame('FAILED', $receipt->status);
        self::assertSame(1, $receipt->report['counts']['customer_mismatches']);
        self::assertSame(2, CustomerIdentityOutcome::query()->count());
        self::assertSame(2, CustomerIdentityBinding::query()->count());
    }

    public function test_reconciliation_detects_a_changed_but_format_valid_generated_customer_number(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        self::assertSame('PASSED', $this->service()->execute($permit, $this->admin)->status);
        $binding = CustomerIdentityBinding::query()->orderBy('run_item_id')->firstOrFail();
        $customer = Customer::query()->findOrFail($binding->customer_id);
        self::assertSame($binding->customer_number, $customer->customer_number);
        $customer->update(['customer_number' => 'CUS-00000000']);
        $report = $this->service()->report($permit);
        self::assertSame('FAILED', $report['status']);
        self::assertSame(1, $report['report']['counts']['customer_mismatches']);
        self::assertSame(0, $report['report']['counts']['unexpected_existing_customers']);
    }

    public function test_remainder_rechecks_the_pilot_after_approval_before_any_remainder_customer_write(): void
    {
        $plan = $this->plan(8);
        $pilot = $this->pilot($plan);
        $passed = $this->service()->execute($pilot, $this->admin);
        $remaining = $this->remainder($this->replan($plan), $passed);
        $binding = CustomerIdentityBinding::query()->firstOrFail();
        DB::table('customers')->where('id', $binding->customer_id)->update(['name' => 'Synthetic drift after remainder approval']);
        $this->rejected(fn () => $this->service()->execute($remaining, $this->admin));
        self::assertSame(5, CustomerIdentityOutcome::query()->count());
        self::assertSame(5, CustomerIdentityBinding::query()->count());
    }

    public function test_fresh_pilot_drift_blocks_remainder_before_any_approval_write_even_without_a_failed_receipt(): void
    {
        $plan = $this->plan(8);
        $pilot = $this->pilot($plan);
        $passed = $this->service()->execute($pilot, $this->admin);
        $remainderPlan = $this->replan($plan);
        $binding = CustomerIdentityBinding::query()->orderBy('run_item_id')->firstOrFail();
        $original = Customer::query()->findOrFail($binding->customer_id)->name;
        DB::table('customers')->where('id', $binding->customer_id)->update(['name' => 'Synthetic changed after passing pilot']);
        $inspection = $this->service()->report($pilot);
        self::assertSame('FAILED', $inspection['status']);
        self::assertSame(5, $inspection['report']['counts']['held']);
        self::assertSame(1, $inspection['report']['counts']['customer_mismatches']);
        self::assertSame(0, CustomerIdentityReconciliation::query()->where('status', 'FAILED')->count());
        $this->rejected(fn () => $this->remainder($remainderPlan, $passed));
        self::assertSame(1, CustomerIdentityApproval::query()->count());
        $failed = $this->service()->reconcile($pilot, $this->admin);
        self::assertSame('FAILED', $failed->status);
        DB::table('customers')->where('id', $binding->customer_id)->update(['name' => $original]);
        self::assertSame('FAILED', $this->service()->report($pilot)['status']); // Failure is terminal.
        $this->rejected(fn () => $this->service()->execute($pilot, $this->admin));
        $this->rejected(fn () => $this->remainder($remainderPlan, $passed));
        self::assertSame(5, CustomerIdentityOutcome::query()->count());
    }

    #[DataProvider('externalDrift')]
    public function test_content_not_only_counts_of_global_domains_and_native_customers_is_reconciled(string $case): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        if ($case === 'financial content') {
            DB::table('tariff_schedules')->where('id', $this->financial->tariff)->update(['standing_fee' => '1.00']);
        } elseif ($case === 'native content') {
            DB::table('customers')->where('id', $this->financial->customer->id)->update(['name' => 'Synthetic native changed']);
        } else {
            Customer::query()->create(['name' => 'Synthetic unrelated native insertion', 'status' => 'ACTIVE']);
        }
        $receipt = $this->service()->execute($permit, $this->admin);
        self::assertSame('FAILED', $receipt->status);
        self::assertSame(0, $receipt->report['counts']['created']);
        self::assertSame($case === 'financial content' ? 1 : 0, $receipt->report['counts']['unexpected_domain_tables']);
        self::assertSame($case === 'financial content' ? 0 : 1, $receipt->report['counts']['unexpected_existing_customers']);
        $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
    }

    public static function externalDrift(): array
    {
        return [['financial content'], ['native content'], ['native insertion']];
    }

    public function test_scoped_conflict_stops_the_chunk_preserves_prior_commits_and_never_overwrites_native_customer(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        $second = $plan->items()->whereKey($permit->item_ids[1])->sole();
        $native = null;
        $armed = true;
        Event::listen(TransactionCommitted::class, function () use (&$armed, &$native, $second): void {
            if ($armed && CustomerIdentityOutcome::query()->exists()) {
                $armed = false;
                $native = Customer::query()->create(['legacy_customer_id' => $second->legacy_customer_id, 'name' => 'Synthetic native race winner', 'status' => 'INACTIVE']);
            }
        });
        try {
            $receipt = $this->service()->execute($permit, $this->admin, 25);
            self::assertSame('FAILED', $receipt->status);
            self::assertSame(1, $receipt->report['counts']['created']);
            self::assertSame(1, $receipt->report['counts']['conflict']);
            self::assertSame(3, $receipt->report['counts']['pending']);
            self::assertSame(2, CustomerIdentityOutcome::query()->count());
            self::assertNotNull($native);
            self::assertSame('Synthetic native race winner', $native->fresh()->name);
            self::assertSame('INACTIVE', $native->fresh()->status);
            self::assertFalse($native->fresh()->migration_hold);
            $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
            self::assertSame(2, CustomerIdentityOutcome::query()->count());
        } finally {
            $armed = false;
        }
    }

    public function test_tampered_selected_source_is_verified_again_before_customer_writes(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        $batch = CustomerImportBatch::query()->findOrFail($plan->batch_id);
        Storage::disk('customer-imports')->append($batch->storage_path, 'Synthetic tampering,not an authorized source row');
        $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        self::assertSame(1, Customer::query()->count());
    }

    public function test_snapshot_hashes_are_independent_of_session_timezone(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        DB::statement("SET LOCAL TIME ZONE 'Pacific/Auckland'");
        $first = $this->service()->report($permit);
        self::assertSame('Pacific/Auckland', DB::selectOne("SELECT current_setting('TimeZone') AS timezone")->timezone);
        DB::statement("SET LOCAL TIME ZONE 'America/Los_Angeles'");
        $second = $this->service()->report($permit);
        self::assertSame($first, $second);
        self::assertSame('America/Los_Angeles', DB::selectOne("SELECT current_setting('TimeZone') AS timezone")->timezone);
        self::assertSame('PASSED', $this->service()->execute($permit, $this->admin)->status);
    }

    public function test_production_is_denied_even_with_valid_metadata_flag_and_permit(): void
    {
        $plan = $this->plan(8);
        $permit = $this->pilot($plan);
        app()->instance('env', 'production');
        config(['app.env' => 'production', 'customer-imports.identity_execution_enabled' => true]);
        self::assertFalse(CustomerIdentityExecutionGate::available());
        self::assertNull(app(CustomerIdentityLocalEnvironment::class)->current());
        $this->rejected(fn () => $this->service()->execute($permit, $this->admin));
        $this->rejected(fn () => $this->service()->report($permit));
        $this->rejected(fn () => $this->service()->reconcile($permit, $this->admin));
        $this->rejected(fn () => app(CustomerIdentityExecution::class)->execute(CustomerIdentityApproval::query()->findOrFail($permit->approval_id), $this->admin, 25, $permit));
        self::assertSame(0, CustomerIdentityOutcome::query()->count());
        self::assertSame(1, Customer::query()->count());
    }
}
