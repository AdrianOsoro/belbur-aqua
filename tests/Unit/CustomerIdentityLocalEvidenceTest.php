<?php

namespace Tests\Unit;

use App\Imports\Customers\CustomerIdentityExecution;
use App\Imports\Customers\CustomerIdentityImportSnapshot;
use App\Imports\Customers\CustomerIdentityLocalImport;
use App\Imports\Customers\CustomerIdentityPlanning;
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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CustomerImportFixture;
use Tests\TestCase;

/** SQL proofs only, in the guarded test database; never creates or claims ownership of a dev database. */
final class CustomerIdentityLocalEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(app()->environment('testing'));
        self::assertSame('belbur_aqua_test', DB::selectOne('SELECT current_database() AS name')->name);
        $address = DB::selectOne('SELECT host(inet_server_addr()) AS address')->address;
        if (! in_array($address, ['127.0.0.1', '::1'], true)) {
            $this->markTestSkipped('Local authorization SQL proofs require a loopback PostgreSQL server; the required isolated CI step runs these without skips.');
        }
        config(['customer-imports.identity_execution_enabled' => true]);
        Storage::fake('customer-imports', config('filesystems.disks.customer-imports'));
        $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
        DB::selectOne("SELECT set_config('belbur.identity_environment', '', true)");
    }

    private function plan(array $overrides = []): CustomerImportRun
    {
        $prefix = 'SYN-EV-'.Str::uuid();
        $rows = [];
        for ($index = 1; $index <= 8; $index++) {
            $rows[] = array_replace(['CustomerID' => $prefix.'-'.$index, 'Name' => 'Synthetic evidence / joint '.$index, 'Phone' => sprintf('079%07d', $index)], $overrides[$index] ?? []);
        }
        $upload = CustomerImportFixture::csv($rows);
        try {
            $batch = app(CustomerImportPreview::class)->stage($upload, $this->admin);
        } finally {
            unlink($upload->getPathname());
        }

        return app(CustomerIdentityPlanning::class)->prepare($batch, $this->admin, 'ACTIVE');
    }

    private function replan(CustomerImportRun $plan, string $status = 'ACTIVE'): CustomerImportRun
    {
        return app(CustomerIdentityPlanning::class)->prepare(CustomerImportBatch::query()->findOrFail($plan->batch_id), $this->admin, $status);
    }

    private function ids(CustomerImportRun $plan): array
    {
        return $plan->items()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function approve(CustomerImportRun $plan): CustomerIdentityApproval
    {
        return app(CustomerIdentityExecution::class)->approve($plan, $this->admin, $plan->plan_hash, 'Synthetic SQL evidence approval; identity only.', true);
    }

    private function grant(CustomerImportRun $plan, array $ids, array $overrides = []): CustomerIdentityLocalAuthorization
    {
        $identity = DB::selectOne('SELECT host(inet_server_addr()) AS address, inet_server_port() AS port, '
            .'(SELECT oid::text FROM pg_catalog.pg_database WHERE datname = current_database()) AS oid');

        // Synthetic target metadata exercises SQL validation on belbur_aqua_test, not PHP's local-environment gate.
        return CustomerIdentityLocalAuthorization::query()->create(array_replace([
            'authorized_by' => $this->admin->id, 'environment' => 'local', 'database_name' => 'belbur_aqua_dev',
            'database_oid' => $identity->oid, 'server_address' => $identity->address, 'server_port' => (int) $identity->port,
            'enabled' => true, 'backup_manifest' => 'synthetic-evidence.manifest.json',
            'backup_sha256' => str_repeat('a', 64), 'verification_hash' => str_repeat('b', 64),
            'source_checksum' => $plan->source_checksum,
            'pilot_selection_hash' => app(CustomerIdentityLocalImport::class)->selectionHash($plan, $ids),
            'issued_at' => CarbonImmutable::now('UTC')->subSecond(), 'expires_at' => CarbonImmutable::now('UTC')->addHours(2),
        ], $overrides));
    }

    private function permitAttributes(CustomerImportRun $plan, CustomerIdentityApproval $approval, CustomerIdentityLocalAuthorization $grant, array $ids, string $purpose = 'PILOT', ?string $pilot = null): array
    {
        $selection = app(CustomerIdentityLocalImport::class)->selectionHash($plan, $ids, $purpose, $pilot);
        $baseline = ['policy_version' => CustomerIdentityLocalImport::POLICY_VERSION, 'plan_hash' => $plan->plan_hash,
            'source_checksum' => $plan->source_checksum, 'selection_hash' => $selection];

        return [
            'id' => (string) Str::uuid(), 'approval_id' => $approval->id, 'authorization_id' => $grant->id,
            'purpose' => $purpose, 'item_ids' => $ids, 'selection_hash' => $selection,
            // SQL cannot decrypt or certify this baseline; the application separately verifies its complete contents.
            'baseline' => $baseline, 'baseline_hash' => CustomerIdentityImportSnapshot::hash($baseline),
            'pilot_reconciliation_id' => $pilot, 'approved_by' => $this->admin->id,
            'approved_at' => CarbonImmutable::now('UTC'), 'expires_at' => $approval->expires_at,
        ];
    }

    private function fixture(): array
    {
        $plan = $this->plan();
        $ids = array_slice($this->ids($plan), 0, 5);
        $approval = $this->approve($plan);
        $grant = $this->grant($plan, $ids);
        $attributes = $this->permitAttributes($plan, $approval, $grant, $ids);

        return [$plan, $approval, $grant, $attributes];
    }

    private function rejected(callable $operation): void
    {
        try {
            DB::transaction($operation);
            self::fail('Invalid initial SQL evidence must be rejected.');
        } catch (QueryException $exception) {
            self::assertSame('23514', $exception->errorInfo[0]);
        }
    }

    private function localContext(CustomerIdentityPermit $permit, callable $operation): mixed
    {
        DB::selectOne("SELECT set_config('belbur.identity_environment', 'local', true)");
        DB::selectOne("SELECT set_config('belbur.identity_permit_id', ?, true)", [$permit->id]);
        DB::selectOne("SELECT set_config('belbur.identity_executor', ?, true)", [CustomerIdentityExecution::POLICY_VERSION]);
        try {
            return $operation();
        } finally {
            DB::selectOne("SELECT set_config('belbur.identity_environment', '', true)");
            DB::selectOne("SELECT set_config('belbur.identity_permit_id', '', true)");
        }
    }

    private function execute(CustomerIdentityPermit $permit, int $limit = 5): void
    {
        $this->localContext($permit, fn () => app(CustomerIdentityExecution::class)->execute(
            CustomerIdentityApproval::query()->findOrFail($permit->approval_id), $this->admin, $limit,
        ));
    }

    private function report(CustomerIdentityPermit $permit): array
    {
        $approval = CustomerIdentityApproval::query()->findOrFail($permit->approval_id);
        $plan = CustomerImportRun::query()->findOrFail($approval->run_id);
        $outcomes = CustomerIdentityOutcome::query()->where('approval_id', $approval->id)->whereIn('run_item_id', $permit->item_ids)->get();
        $verified = collect(DB::select('SELECT * FROM customer_identity_verified_bindings(?)', [$plan->id]));
        $bindingIds = $verified->pluck('binding_id')->unique()->sort(SORT_STRING)->values()->all();
        $total = $plan->items()->count();

        return ['counts' => [
            'source_total' => $total, 'selected_total' => count($permit->item_ids),
            'created' => $outcomes->where('outcome', 'CREATED')->count(),
            'identical_retry' => $outcomes->where('outcome', 'IDENTICAL_RETRY')->count(),
            'conflict' => $outcomes->where('outcome', 'CONFLICT')->count(), 'skipped' => $outcomes->where('outcome', 'SKIPPED')->count(),
            'pending' => count($permit->item_ids) - $outcomes->count(),
            'source_imported' => $verified->count(), 'source_pending' => $total - $verified->count(),
            'held' => $verified->whereIn('item_id', $permit->item_ids)->count(), 'customer_mismatches' => 0,
            'unexpected_domain_tables' => 0, 'unexpected_existing_customers' => 0,
        ], 'hashes' => [
            'baseline' => $permit->baseline_hash, 'selection' => $permit->selection_hash, 'source' => $plan->source_checksum,
            'native_customers_before' => str_repeat('c', 64), 'native_customers_after' => str_repeat('c', 64),
            'domains_before' => str_repeat('d', 64), 'domains_after' => str_repeat('d', 64),
            'source_bindings' => CustomerIdentityImportSnapshot::hash($bindingIds),
        ]];
    }

    private function reconcile(CustomerIdentityPermit $permit, string $status = 'PASSED', ?array $report = null, array $overrides = []): CustomerIdentityReconciliation
    {
        $report ??= $this->report($permit);

        return CustomerIdentityReconciliation::query()->create(array_replace([
            'permit_id' => $permit->id, 'actor_id' => $this->admin->id, 'status' => $status, 'report' => $report,
            'report_hash' => CustomerIdentityImportSnapshot::hash($report), 'recorded_at' => CarbonImmutable::now('UTC'),
        ], $overrides));
    }

    public function test_compact_sql_hashes_match_php_for_both_selection_purposes_and_canonical_reports(): void
    {
        [$plan, , , $attributes] = $this->fixture();
        $ids = $attributes['item_ids'];
        foreach ([['PILOT', null], ['REMAINDER', (string) Str::uuid()]] as [$purpose, $pilot]) {
            $expected = app(CustomerIdentityLocalImport::class)->selectionHash($plan, array_reverse($ids), $purpose, $pilot);
            $actual = DB::selectOne('SELECT customer_identity_selection_hash(?, ?, ?::jsonb, ?::uuid) AS hash',
                [$plan->plan_hash, $purpose, json_encode($ids, JSON_THROW_ON_ERROR), $pilot])->hash;
            self::assertSame($expected, $actual);
        }
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $report = $this->report($permit);
        $actual = DB::selectOne('SELECT customer_identity_evidence_hash(?::jsonb) AS hash', [json_encode($report, JSON_THROW_ON_ERROR)])->hash;
        self::assertSame(CustomerIdentityImportSnapshot::hash($report), $actual);
    }

    #[DataProvider('invalidItems')]
    public function test_initial_permits_reject_non_scalar_duplicate_unordered_and_wrong_length_ids(string $kind): void
    {
        [, , , $attributes] = $this->fixture();
        $ids = $attributes['item_ids'];
        $attributes['item_ids'] = match ($kind) {
            'empty' => [], 'nested empty' => [$ids[0], [], [], [], []],
            'nested numbers' => [[$ids[0]], [$ids[1]], [$ids[2]], [$ids[3]], [$ids[4]]],
            'string' => [...array_slice($ids, 0, 4), (string) $ids[4]],
            'boolean' => [...array_slice($ids, 0, 4), true], 'null' => [...array_slice($ids, 0, 4), null],
            'fraction' => [...array_slice($ids, 0, 4), $ids[4] + 0.5],
            'duplicate' => [...array_slice($ids, 0, 4), $ids[3]], 'unordered' => array_reverse($ids),
            'object' => array_combine(['a', 'b', 'c', 'd', 'e'], $ids),
            'four' => array_slice($ids, 0, 4), 'six' => [...$ids, $ids[4] + 1],
        };
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($attributes));
        self::assertSame(0, CustomerIdentityPermit::query()->where('approval_id', $attributes['approval_id'])->count());
    }

    public static function invalidItems(): iterable
    {
        foreach (['empty', 'nested empty', 'nested numbers', 'string', 'boolean', 'null', 'fraction', 'duplicate', 'unordered', 'object', 'four', 'six'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function test_copied_selection_hash_foreign_membership_and_bigint_overflow_cannot_authorize_other_ids(): void
    {
        [$plan, $approval, , $attributes] = $this->fixture();
        $changed = $attributes;
        $changed['item_ids'] = array_slice($this->ids($plan), 1, 5);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($changed));
        $foreign = [...array_slice($attributes['item_ids'], 0, 4), $this->ids($this->replan($plan))[4]];
        $grant = $this->grant($plan, $foreign, ['issued_at' => CarbonImmutable::now('UTC')]);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($plan, $approval, $grant, $foreign)));
        $raw = (new CustomerIdentityPermit($attributes))->getAttributes();
        $raw['item_ids'] = '[1,2,3,4,9223372036854775808]';
        $this->rejected(fn () => DB::table('customer_identity_permits')->insert($raw));
    }

    #[DataProvider('invalidAuthority')]
    public function test_initial_permits_require_exact_current_grant_approval_and_active_admin(string $kind): void
    {
        [$plan, , , $attributes] = $this->fixture();
        if ($kind === 'approver') {
            $attributes['approved_by'] = User::factory()->create(['role' => 'ADMIN', 'active' => true])->id;
        } elseif ($kind === 'inactive') {
            User::query()->whereKey($this->admin->id)->update(['active' => false]);
        } elseif ($kind === 'future') {
            $attributes['approved_at'] = CarbonImmutable::now('UTC')->addMinute();
        } elseif ($kind === 'expiry') {
            $attributes['expires_at'] = CarbonImmutable::now('UTC')->addHours(3);
        } elseif ($kind === 'source') {
            $grant = $this->grant($plan, $attributes['item_ids'], ['source_checksum' => str_repeat('f', 64), 'issued_at' => CarbonImmutable::now('UTC')]);
            $attributes['authorization_id'] = $grant->id;
        } else {
            $this->grant($plan, $attributes['item_ids'], ['enabled' => false, 'issued_at' => CarbonImmutable::now('UTC')]);
        }
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($attributes));
    }

    public static function invalidAuthority(): iterable
    {
        foreach (['approver', 'inactive', 'future', 'expiry', 'source', 'revocation'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function test_pilot_requires_five_ready_items_and_a_nonempty_opaque_baseline(): void
    {
        $plan = $this->plan([1 => ['Name' => '']]);
        $ids = array_slice($this->ids($plan), 0, 5);
        $approval = $this->approve($plan);
        $grant = $this->grant($plan, $ids);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($plan, $approval, $grant, $ids)));
        $raw = (new CustomerIdentityPermit($this->permitAttributes($plan, $approval, $grant, $ids)))->getAttributes();
        $raw['baseline'] = '';
        $this->rejected(fn () => DB::table('customer_identity_permits')->insert($raw));
    }

    public function test_pilot_cannot_authorize_existing_bound_identities_even_from_an_older_ready_plan(): void
    {
        [$plan, , , $attributes] = $this->fixture();
        $other = $this->replan($plan);
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $this->execute($permit);
        $ids = array_slice($this->ids($other), 0, 5);
        self::assertSame(5, $other->items()->whereIn('id', $ids)->where('identity_readiness', 'READY')->count());
        $approval = $this->approve($other);
        $grant = $this->grant($other, $ids, ['issued_at' => CarbonImmutable::now('UTC')]);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($other, $approval, $grant, $ids)));
    }

    #[DataProvider('invalidReports')]
    public function test_reconciliation_inserts_reject_empty_objects_arbitrary_keys_and_lax_scalar_shapes(string $kind): void
    {
        [, , , $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $report = $this->report($permit);
        if ($kind === 'empty') {
            $report = ['counts' => (object) [], 'hashes' => (object) []];
        } elseif ($kind === 'missing') {
            unset($report['counts']['pending']);
        } elseif ($kind === 'arbitrary count key') {
            $report['counts']['Synthetic private name'] = 0;
        } elseif ($kind === 'arbitrary hash key') {
            $report['hashes']['Synthetic private phone'] = str_repeat('a', 64);
        } elseif ($kind === 'count array') {
            $report['counts']['created'] = [];
        } elseif ($kind === 'hash array') {
            $report['hashes']['baseline'] = [];
        } elseif ($kind === 'count string') {
            $report['counts']['created'] = '0';
        } elseif ($kind === 'fraction') {
            $report['counts']['created'] = 0.5;
        } elseif ($kind === 'negative') {
            $report['counts']['created'] = -1;
        } else {
            $report['hashes']['baseline'] = 'not-a-digest';
        }
        $this->rejected(fn () => $this->reconcile($permit, 'INCOMPLETE', $report));
    }

    public static function invalidReports(): iterable
    {
        foreach (['empty', 'missing', 'arbitrary count key', 'arbitrary hash key', 'count array', 'hash array', 'count string', 'fraction', 'negative', 'bad hash'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public function test_fake_passed_status_counts_and_hashes_do_not_replace_five_real_created_receipts(): void
    {
        [, , , $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $this->rejected(fn () => $this->reconcile($permit));
        $forged = $this->report($permit);
        $forged['counts'] = array_replace($forged['counts'], ['created' => 5, 'pending' => 0, 'held' => 5, 'source_imported' => 5, 'source_pending' => 3]);
        $this->rejected(fn () => $this->reconcile($permit, 'PASSED', $forged));
        $this->execute($permit, 4);
        $this->rejected(fn () => $this->reconcile($permit));
        self::assertSame(0, CustomerIdentityReconciliation::query()->where('permit_id', $permit->id)->count());
    }

    public function test_valid_initial_evidence_accepts_incomplete_then_passed_and_remainder_with_the_same_five_payloads(): void
    {
        [$plan, , $grant, $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        self::assertSame('INCOMPLETE', $this->reconcile($permit, 'INCOMPLETE')->status);
        $this->execute($permit);
        $passed = $this->reconcile($permit);
        self::assertSame('PASSED', $passed->status);
        $remaining = $this->replan($plan);
        $approval = $this->approve($remaining);
        $ids = $this->ids($remaining);
        $remainder = CustomerIdentityPermit::query()->create($this->permitAttributes($remaining, $approval, $grant, $ids, 'REMAINDER', $passed->id));
        self::assertTrue(DB::selectOne('SELECT customer_identity_passed_pilot(?, ?, ?) AS allowed', [$passed->id, $remaining->id, $grant->pilot_selection_hash])->allowed);
        $wrongStatus = $this->replan($plan, 'INACTIVE');
        self::assertFalse(DB::selectOne('SELECT customer_identity_passed_pilot(?, ?, ?) AS allowed', [$passed->id, $wrongStatus->id, $grant->pilot_selection_hash])->allowed);
        self::assertFalse(DB::selectOne('SELECT customer_identity_passed_pilot(?, ?, ?) AS allowed', [$passed->id, $remaining->id, str_repeat('f', 64)])->allowed);
        $this->execute($remainder, 8);
        $final = $this->reconcile($remainder);
        self::assertSame(3, $final->report['counts']['created']);
        self::assertSame(5, $final->report['counts']['identical_retry']);
        self::assertSame('PASSED', $this->reconcile($permit)->status);
    }

    public function test_remainder_requires_a_passed_pilot_full_plan_scope_and_no_later_source_failure(): void
    {
        [$plan, , $grant, $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $incomplete = $this->reconcile($permit, 'INCOMPLETE');
        $remaining = $this->replan($plan);
        $approval = $this->approve($remaining);
        $ids = $this->ids($remaining);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($remaining, $approval, $grant, $ids, 'REMAINDER', $incomplete->id)));
        $this->execute($permit);
        $passed = $this->reconcile($permit);
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($remaining, $approval, $grant, array_slice($ids, 5), 'REMAINDER', $passed->id)));
        $this->reconcile($permit, 'FAILED');
        $this->rejected(fn () => CustomerIdentityPermit::query()->create($this->permitAttributes($remaining, $approval, $grant, $ids, 'REMAINDER', $passed->id)));
        $this->localContext($permit, function () use ($permit): void {
            self::assertFalse(DB::selectOne('SELECT customer_identity_execution_context_allowed(?, ?, ?) AS allowed',
                [$permit->approval_id, $permit->item_ids[0], $this->admin->id])->allowed);
        });
    }

    public function test_passed_reports_bind_the_exact_hash_counts_and_current_generated_customer_numbers(): void
    {
        [, , , $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $this->execute($permit);
        $report = $this->report($permit);
        $this->rejected(fn () => $this->reconcile($permit, 'PASSED', $report, ['report_hash' => str_repeat('f', 64)]));
        foreach ([['hashes', 'baseline'], ['hashes', 'source_bindings'], ['hashes', 'native_customers_after'], ['counts', 'created']] as [$section, $key]) {
            $changed = $report;
            $changed[$section][$key] = $section === 'counts' ? 4 : str_repeat('f', 64);
            $this->rejected(fn () => $this->reconcile($permit, 'PASSED', $changed));
        }
        $passed = $this->reconcile($permit);
        $binding = CustomerIdentityBinding::query()->where('approval_id', $permit->approval_id)->firstOrFail();
        DB::table('customers')->where('id', $binding->customer_id)->update(['customer_number' => 'CUS-DRIFT123']);
        $this->rejected(fn () => $this->reconcile($permit, 'PASSED', $report));
        self::assertFalse(DB::selectOne('SELECT customer_identity_pilot_proven(?) AS allowed', [$permit->id])->allowed);
        self::assertFalse(DB::selectOne('SELECT customer_identity_passed_pilot(?, ?, ?) AS allowed',
            [$passed->id, CustomerIdentityApproval::query()->findOrFail($permit->approval_id)->run_id, $permit->selection_hash])->allowed);
    }

    public function test_local_binding_requires_the_actual_generated_number_but_legacy_test_context_still_allows_null(): void
    {
        [$plan, $approval, , $attributes] = $this->fixture();
        $permit = CustomerIdentityPermit::query()->create($attributes);
        $item = $plan->items()->whereKey($permit->item_ids[0])->firstOrFail();
        $customer = new Customer(['legacy_customer_id' => $item->legacy_customer_id, 'name' => $item->identity_payload['Name'],
            'phone' => $item->identity_payload['Phone'], 'status' => 'ACTIVE']);
        $customer->forceFill(['migration_hold' => true])->save();
        $binding = ['source_system' => $plan->source_system, 'legacy_customer_id' => $item->legacy_customer_id,
            'operation_key' => $item->operation_key, 'identity_fingerprint' => $item->identity_fingerprint,
            'payload_hash' => $item->payload_hash, 'customer_id' => $customer->id, 'run_item_id' => $item->id,
            'run_id' => $plan->id, 'approval_id' => $approval->id, 'created_by' => $this->admin->id, 'applied_at' => now()];
        $this->localContext($permit, function () use ($binding, $customer, $permit): void {
            foreach ([null, 'CUS-WRONG123'] as $number) {
                $this->rejected(fn () => CustomerIdentityBinding::query()->create($binding + ['customer_number' => $number]));
            }
            $saved = CustomerIdentityBinding::query()->create($binding + ['customer_number' => $customer->customer_number]);
            self::assertSame($customer->customer_number, $saved->customer_number);
            self::assertFalse(DB::selectOne('SELECT customer_identity_execution_context_allowed(?, ?, ?) AS allowed',
                [$permit->approval_id, $permit->item_ids[4] + 1, $this->admin->id])->allowed);
        });
        $other = $plan->items()->whereKey($permit->item_ids[1])->firstOrFail();
        $legacy = new Customer(['legacy_customer_id' => $other->legacy_customer_id, 'name' => $other->identity_payload['Name'], 'status' => 'ACTIVE']);
        $legacy->forceFill(['migration_hold' => true])->save();
        $saved = CustomerIdentityBinding::query()->create(array_replace($binding, [
            'legacy_customer_id' => $other->legacy_customer_id, 'operation_key' => $other->operation_key,
            'identity_fingerprint' => $other->identity_fingerprint, 'payload_hash' => $other->payload_hash,
            'customer_id' => $legacy->id, 'run_item_id' => $other->id, 'customer_number' => null,
        ]));
        self::assertNull($saved->customer_number);
    }
}
