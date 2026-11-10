<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityExecutionGate;
use App\Imports\Customers\CustomerIdentityPlanning;
use App\Imports\Customers\CustomerImportPreview;
use App\Models\Customer;
use App\Models\CustomerIdentityApproval;
use App\Models\CustomerIdentityBinding;
use App\Models\CustomerIdentityOutcome;
use App\Models\CustomerImportBatch;
use App\Models\CustomerImportRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

// The isolated runner applies normal migrations first; this class never resets a schema.
final class CustomerIdentityExecutionIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        config(['customer-imports.identity_execution_enabled' => true]);
    }

    private function plan(array $rows = [], string $status = 'ACTIVE'): CustomerImportRun
    {
        $rows = $rows ?: [['CustomerID' => '000-SYNTHETIC-A2A', 'Name' => 'Synthetic identity / joint name', 'Phone' => '0700000001']];
        $upload = CustomerImportFixture::csv($rows);
        try {
            $batch = app(CustomerImportPreview::class)->stage($upload, $this->admin);
        } finally {
            unlink($upload->getPathname());
        }

        return app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, $status)->fresh();
    }

    private function approve(CustomerImportRun $plan): CustomerIdentityApproval
    {
        return app(CustomerIdentityExecution::class)->approve($plan, $this->admin, $plan->plan_hash, 'Synthetic identity-only approval; warnings reviewed.', true);
    }

    private function execute(CustomerIdentityApproval $approval, int $limit = 25): array
    {
        return app(CustomerIdentityExecution::class)->execute($approval, $this->admin, $limit);
    }

    private function otherTables(): array
    {
        $state = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table === 'customers' || str_starts_with($table, 'customer_import_') || str_starts_with($table, 'customer_identity_')) {
                continue;
            }
            $state[$table] = DB::table($table)->orderByRaw('1')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $state;
    }

    public function test_creation_is_exact_held_and_identity_only_with_existing_number_generation(): void
    {
        $plan = $this->plan();
        $before = $this->otherTables();
        $approval = $this->approve($plan);
        self::assertSame(0, $plan->items()->join('customer_identity_outcomes', 'run_item_id', '=', 'customer_import_run_items.id')->count());
        $result = $this->execute($approval);
        self::assertSame(['total' => 1, 'created' => 1, 'identical_retry' => 0, 'conflict' => 0, 'skipped' => 0, 'pending' => 0], $result);
        $binding = CustomerIdentityBinding::query()->where('approval_id', $approval->id)->sole();
        $customer = Customer::query()->findOrFail($binding->customer_id);
        self::assertSame('000-SYNTHETIC-A2A', $customer->legacy_customer_id);
        self::assertSame('Synthetic identity / joint name', $customer->name);
        self::assertSame('0700000001', $customer->phone);
        self::assertSame('ACTIVE', $customer->status);
        self::assertTrue($customer->migration_hold);
        self::assertMatchesRegularExpression('/\ACUS-[A-Z0-9]{8}\z/', $customer->customer_number);
        self::assertSame($before, $this->otherTables());
        self::assertFalse($plan->fresh()->execution_enabled);
        self::assertSame('NOT_ENABLED', $plan->items()->sole()->execution_state);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            self::assertSame($result, $this->execute($approval));
            self::assertSame([], array_values(array_filter(DB::getQueryLog(), fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query']))));
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_identity_execution_preserves_110_service_deferrals_and_two_meter_conflicts(): void
    {
        $rows = [];
        foreach (range(1, 112) as $index) {
            $rows[] = ['CustomerID' => 'SYNTHETIC-112-'.$index, 'Name' => 'Synthetic workbook identity '.$index,
                'MeterNo' => $index <= 2 ? 'SYNTHETIC-DUPLICATE' : 'SYNTHETIC-METER-'.$index,
                'Status' => 'ACTIVE', 'OpeningReading' => '41.4256', 'OpeningArrears' => '-20.00'];
        }
        $plan = $this->plan($rows, 'INACTIVE');
        $batch = CustomerImportBatch::query()->findOrFail($plan->batch_id);
        self::assertSame(110, $batch->summary['deferred']);
        self::assertSame(2, $batch->summary['conflict']);
        $rowsBefore = $batch->rows()->orderBy('id')->get()->map->getRawOriginal()->all();
        $otherBefore = $this->otherTables();
        $approval = $this->approve($plan);
        do {
            $counts = $this->execute($approval, 25);
        } while ($counts['pending'] > 0);
        self::assertSame(112, $counts['created']);
        self::assertSame($rowsBefore, $batch->rows()->orderBy('id')->get()->map->getRawOriginal()->all());
        self::assertSame($otherBefore, $this->otherTables());
        self::assertSame(112, Customer::query()->whereIn('legacy_customer_id', array_column($rows, 'CustomerID'))->where('migration_hold', true)->where('status', 'INACTIVE')->count());
    }

    public function test_distinct_preapproved_plans_and_new_matching_binding_plans_are_read_only_identity_retries(): void
    {
        $first = $this->plan();
        $second = $this->plan();
        $a = $this->approve($first);
        $b = $this->approve($second);
        $this->execute($a);
        $before = Customer::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->sole()->getRawOriginal();
        self::assertSame(1, $this->execute($b)['identical_retry']);
        $third = $this->plan();
        self::assertSame('REVIEW_REQUIRED', $third->items()->sole()->identity_readiness);
        self::assertSame(1, $this->execute($this->approve($third))['identical_retry']);
        self::assertSame($before, Customer::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->sole()->getRawOriginal());
        self::assertSame(1, CustomerIdentityBinding::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->count());
    }

    #[DataProvider('conflicts')]
    public function test_fresh_conflicts_never_adopt_or_overwrite_customers(string $kind, string $code): void
    {
        $plan = $this->plan([['CustomerID' => 'SYNTHETIC-CONFLICT', 'Name' => 'Straße', 'Phone' => '0700000033']]);
        $approval = $this->approve($plan);
        $native = Customer::query()->create([
            'legacy_customer_id' => $kind === 'legacy' ? 'SYNTHETIC-CONFLICT' : null,
            'name' => $kind === 'legacy' ? 'Synthetic unrelated name' : 'STRASSE', 'phone' => '0700000033', 'status' => 'ACTIVE',
        ])->fresh();
        $before = $native->getRawOriginal();
        self::assertSame(1, $this->execute($approval)['conflict']);
        self::assertSame($code, CustomerIdentityOutcome::query()->where('run_id', $plan->id)->sole()->code);
        self::assertSame($before, $native->fresh()->getRawOriginal());
        self::assertSame(0, CustomerIdentityBinding::query()->where('approval_id', $approval->id)->count());
    }

    public static function conflicts(): array
    {
        return [['legacy', 'EXISTING_CUSTOMER_ID'], ['pair', 'POSSIBLE_CUSTOMER_MATCH']];
    }

    #[DataProvider('bindingChanges')]
    public function test_changed_payload_or_target_drift_is_not_an_identical_retry(string $kind, string $code): void
    {
        $first = $this->plan();
        $second = $this->plan($kind === 'payload' ? [['CustomerID' => '000-SYNTHETIC-A2A', 'Name' => 'Synthetic changed identity', 'Phone' => '0700000001']] : []);
        $a = $this->approve($first);
        $b = $this->approve($second);
        $this->execute($a);
        $customer = Customer::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->sole();
        if ($kind === 'drift') {
            $customer->update(['phone' => '0700000099']);
        }
        $before = $customer->fresh()->getRawOriginal();
        self::assertSame(1, $this->execute($b)['conflict']);
        self::assertSame($code, CustomerIdentityOutcome::query()->where('run_id', $second->id)->sole()->code);
        self::assertSame($before, $customer->fresh()->getRawOriginal());
    }

    public static function bindingChanges(): array
    {
        return [['payload', 'BINDING_CONFLICT'], ['drift', 'DRIFT_REVIEW']];
    }

    #[DataProvider('failureTables')]
    public function test_failed_customer_binding_outcome_or_event_insert_rolls_back_the_whole_item(string $table): void
    {
        $plan = $this->plan();
        $approval = $this->approve($plan);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $table): void {
            if ($armed && str_starts_with(strtolower($query->sql), 'insert into "'.$table.'"')) {
                $armed = false;
                throw new RuntimeException('Synthetic interruption after '.$table);
            }
        });
        try {
            $this->execute($approval);
            self::fail('Expected a synthetic interruption.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('Synthetic interruption', $exception->getMessage());
        } finally {
            $armed = false;
        }
        self::assertFalse(Customer::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->exists());
        self::assertSame(0, CustomerIdentityBinding::query()->where('approval_id', $approval->id)->count());
        self::assertSame(1, app(CustomerIdentityExecution::class)->summary($plan)['pending']);
        self::assertSame(1, $this->execute($approval)['created']);
    }

    public static function failureTables(): array
    {
        return array_map(fn ($table) => [$table], ['customers', 'customer_identity_bindings', 'customer_identity_outcomes', 'customer_import_events']);
    }

    public function test_partial_completion_resumes_only_pending_rows_and_rechecks_authority_between_rows(): void
    {
        $plan = $this->plan([
            ['CustomerID' => 'SYNTHETIC-PARTIAL-1', 'Name' => 'Synthetic partial one'],
            ['CustomerID' => 'SYNTHETIC-PARTIAL-2', 'Name' => 'Synthetic partial two'],
        ]);
        $approval = $this->approve($plan);
        self::assertSame(1, $this->execute($approval, 1)['pending']);
        User::query()->whereKey($this->admin->id)->update(['active' => false]);
        try {
            $this->execute($approval);
            self::fail('A stale administrator must not resume.');
        } catch (AuthorizationException) {
            self::assertSame(1, app(CustomerIdentityExecution::class)->summary($plan)['pending']);
        }
        User::query()->whereKey($this->admin->id)->update(['active' => true]);
        self::assertSame(2, $this->execute($approval)['created']);
    }

    public function test_administrator_revocation_between_committed_items_stops_the_same_chunk(): void
    {
        $plan = $this->plan([
            ['CustomerID' => 'SYNTHETIC-REVOKED-1', 'Name' => 'Synthetic revoked first'],
            ['CustomerID' => 'SYNTHETIC-REVOKED-2', 'Name' => 'Synthetic revoked second'],
        ]);
        $approval = $this->approve($plan);
        $armed = true;
        Event::listen(TransactionCommitted::class, function () use (&$armed, $plan): void {
            if ($armed && CustomerIdentityOutcome::query()->where('run_id', $plan->id)->exists()) {
                $armed = false;
                User::query()->whereKey($this->admin->id)->update(['active' => false]);
            }
        });
        try {
            $this->execute($approval, 25);
            self::fail('The second item must freshly reject revoked authority.');
        } catch (AuthorizationException) {
            self::assertFalse($armed);
            self::assertSame(1, app(CustomerIdentityExecution::class)->summary($plan)['created']);
            self::assertFalse(Customer::query()->where('legacy_customer_id', 'SYNTHETIC-REVOKED-2')->exists());
        } finally {
            $armed = false;
        }
    }

    public function test_blocked_source_identities_are_skipped_without_weakening_the_saved_plan(): void
    {
        $plan = $this->plan([
            ['CustomerID' => 'SYNTHETIC-NO-NAME', 'Name' => null],
            ['CustomerID' => 'SYNTHETIC-DUPLICATE-ID', 'Name' => 'Synthetic duplicate one'],
            ['CustomerID' => 'SYNTHETIC-DUPLICATE-ID', 'Name' => 'Synthetic duplicate two'],
            ['CustomerID' => 'SYNTHETIC-VALID-ID', 'Name' => 'Synthetic valid identity'],
        ]);
        self::assertSame(3, $plan->summary['blocked']);
        $result = $this->execute($this->approve($plan));
        self::assertSame(3, $result['skipped']);
        self::assertSame(1, $result['created']);
        self::assertFalse(Customer::query()->where('legacy_customer_id', 'SYNTHETIC-DUPLICATE-ID')->exists());
        self::assertFalse(Customer::query()->where('legacy_customer_id', 'SYNTHETIC-NO-NAME')->exists());
    }

    public function test_xlsx_exact_numeric_id_and_reviewed_nonstandard_phone_are_not_repaired(): void
    {
        $upload = CustomerImportFixture::xlsx([[
            'CustomerID' => 1234567890123, 'Name' => 'Synthetic Excel identity', 'Phone' => '712345678',
            'Status' => 'DISCONNECTED', 'OpeningReading' => '42.0000',
        ]]);
        try {
            $batch = app(CustomerImportPreview::class)->stage($upload, $this->admin);
        } finally {
            unlink($upload->getPathname());
        }
        $plan = app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'INACTIVE');
        self::assertSame('READY', $plan->items()->sole()->identity_readiness);
        self::assertSame(1, $this->execute($this->approve($plan))['created']);
        $customer = Customer::query()->where('legacy_customer_id', '1234567890123')->sole();
        self::assertSame('712345678', $customer->phone);
        self::assertSame('INACTIVE', $customer->status);
        self::assertTrue($customer->migration_hold);
        self::assertFalse($customer->connections()->exists());
    }

    public function test_source_changes_approval_expiry_and_approver_revocation_reject_without_customer_writes(): void
    {
        $plan = $this->plan();
        $approval = $this->approve($plan);
        $executor = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        User::query()->whereKey($this->admin->id)->update(['role' => 'METER_AGENT']);
        try {
            app(CustomerIdentityExecution::class)->execute($approval, $executor);
            self::fail('A revoked approver cannot authorize execution.');
        } catch (AuthorizationException) {
            self::assertSame(1, app(CustomerIdentityExecution::class)->summary($plan)['pending']);
        }
        User::query()->whereKey($this->admin->id)->update(['role' => 'ADMIN']);
        $this->travelTo($approval->expires_at);
        try {
            $this->execute($approval);
            self::fail('Expired approval must reject.');
        } catch (ValidationException) {
            self::assertFalse(Customer::query()->where('legacy_customer_id', '000-SYNTHETIC-A2A')->exists());
        }
        $this->travelBack();
        $batch = CustomerImportBatch::query()->findOrFail($plan->batch_id);
        Storage::disk('customer-imports')->put($batch->storage_path, "Synthetic changed source\n");
        $this->expectException(ValidationException::class);
        $this->execute($approval);
    }

    #[DataProvider('databaseTimezones')]
    public function test_approval_expiry_and_binding_instants_do_not_depend_on_database_session_timezone(string $timezone): void
    {
        DB::select("SELECT set_config('TimeZone', ?, true)", [$timezone]);
        $plan = $this->plan();
        $approval = $this->approve($plan)->fresh();
        self::assertLessThan(2, abs($approval->approved_at->diffInSeconds(now())));
        self::assertEquals(60, $approval->approved_at->diffInMinutes($approval->expires_at));
        self::assertSame(1, $this->execute($approval)['created']);
        $binding = CustomerIdentityBinding::query()->where('approval_id', $approval->id)->sole();
        self::assertLessThan(2, abs($binding->applied_at->diffInSeconds(now())));
        $this->actingAs($this->admin);
        Livewire::test('admin.customers.import-customers-legacy')->call('selectExistingBatch', $plan->batch_id)
            ->call('selectIdentityPlan', $plan->id)
            ->assertViewHas('identityApproval', fn ($saved) => $saved?->id === $approval->id);
    }

    public static function databaseTimezones(): array
    {
        return [['Pacific/Kiritimati'], ['America/Los_Angeles']];
    }

    public function test_approval_gate_exact_hash_acknowledgment_and_no_automatic_execution(): void
    {
        $plan = $this->plan();
        foreach ([['hash' => str_repeat('0', 64), 'ack' => true], ['hash' => $plan->plan_hash, 'ack' => false]] as $input) {
            try {
                app(CustomerIdentityExecution::class)->approve($plan, $this->admin, $input['hash'], 'Synthetic reason', $input['ack']);
                self::fail('Invalid approval must reject.');
            } catch (ValidationException) {
                self::assertSame(0, CustomerIdentityApproval::query()->where('run_id', $plan->id)->count());
            }
        }
        config(['customer-imports.identity_execution_enabled' => false]);
        self::assertFalse(CustomerIdentityExecutionGate::available());
        $this->expectException(AuthorizationException::class);
        $this->approve($plan);
    }

    public function test_approvals_and_outcomes_are_immutable_and_binding_insertion_is_fail_closed(): void
    {
        $plan = $this->plan();
        $approval = $this->approve($plan);
        $this->execute($approval);
        $outcome = CustomerIdentityOutcome::query()->where('run_id', $plan->id)->sole();
        foreach ([$approval, $outcome] as $model) {
            try {
                $model->delete();
                self::fail('Audit evidence must be immutable.');
            } catch (\LogicException) {
                self::assertNotNull($model->fresh());
            }
            try {
                DB::transaction(fn () => DB::table($model->getTable())->where('id', $model->id)->update(['created_at' => now()->subMinute()]));
                self::fail('Raw audit edits must reject.');
            } catch (QueryException $exception) {
                self::assertSame('55000', $exception->errorInfo[0]);
            }
        }
        DB::select("SELECT set_config('belbur.identity_executor', '', true)");
        $binding = CustomerIdentityBinding::query()->where('approval_id', $approval->id)->sole();
        try {
            DB::transaction(fn () => $binding->replicate()->save());
            self::fail('Raw binding creation without the executor context must reject.');
        } catch (QueryException $exception) {
            self::assertSame('23514', $exception->errorInfo[0]);
        }
    }
}
