<?php

namespace Tests\Unit;

use App\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** PostgreSQL functions outlive RefreshDatabase's table-only rebuild. */
final class CustomerIdentityMigrationReplayTest extends TestCase
{
    use DatabaseTransactions;

    private const FUNCTIONS = [
        'customer_identity_item_ids_valid', 'customer_identity_report_valid',
        'customer_identity_evidence_json', 'customer_identity_evidence_hash',
        'customer_identity_selection_hash', 'customer_identity_source_failed',
        'customer_identity_verified_bindings', 'customer_identity_pilot_proven',
        'customer_identity_passed_pilot', 'customer_identity_local_grant_allowed',
        'enforce_customer_identity_permit_evidence', 'enforce_customer_identity_reconciliation_evidence',
    ];

    private const TABLES = [
        'customers', 'customer_import_batches', 'customer_import_rows',
        'customer_import_runs', 'customer_import_run_items', 'customer_import_events',
        'customer_identity_bindings', 'customer_identity_approvals', 'customer_identity_outcomes',
        'customer_identity_local_authorizations', 'customer_identity_permits', 'customer_identity_reconciliations',
    ];

    #[DataProvider('definitionGroups')]
    public function test_replaying_surviving_function_definitions_preserves_oids_proofs_and_data(string $method, array $triggers): void
    {
        self::assertTrue(app()->environment('testing'));
        self::assertSame('belbur_aqua_test', DB::selectOne('SELECT current_database() AS name')->name);
        $native = Customer::query()->create(['name' => 'Synthetic migration replay customer', 'status' => 'ACTIVE'])->fresh();
        self::assertFalse($native->fresh()->migration_hold);
        $rows = $this->rows();
        $functions = $this->functions();
        $proofs = $this->triggers();
        self::assertCount(count(self::FUNCTIONS), $functions);
        $migration = require database_path('migrations/2026_10_20_000000_authorize_local_customer_identity_import.php');

        for ($attempt = 0; $attempt < 2; $attempt++) {
            // Table-owned triggers disappear in a table rebuild, unlike these functions.
            // Reproduce only that distinction; never wipe tables or discard audit rows.
            foreach ($triggers as [$table, $trigger]) {
                DB::statement('DROP TRIGGER "'.$trigger.'" ON "'.$table.'"');
            }
            (new ReflectionMethod($migration, $method))->invoke($migration);
            self::assertSame($functions, $this->functions());
            self::assertSame($proofs, $this->triggers());
            self::assertSame($rows, $this->rows());
        }

        self::assertSame($native->getRawOriginal(), $native->fresh()->getRawOriginal());
        self::assertFalse($native->fresh()->migration_hold);
    }

    public static function definitionGroups(): iterable
    {
        yield 'scalar and report validators' => ['createEvidenceValidators', []];
        yield 'binding and reconciliation proofs' => ['createEvidenceProofs', [
            ['customer_identity_permits', 'customer_identity_permits_insert_proof'],
            ['customer_identity_reconciliations', 'customer_identity_reconciliations_insert_proof'],
        ]];
    }

    private function functions(): array
    {
        return DB::table('pg_catalog.pg_proc as procedure')
            ->join('pg_catalog.pg_namespace as namespace', 'namespace.oid', '=', 'procedure.pronamespace')
            ->where('namespace.nspname', 'public')->whereIn('procedure.proname', self::FUNCTIONS)
            ->orderBy('procedure.proname')->selectRaw('procedure.oid::text AS oid, procedure.proname, pg_get_functiondef(procedure.oid) AS definition')
            ->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function triggers(): array
    {
        return DB::table('pg_catalog.pg_trigger as trigger')
            ->join('pg_catalog.pg_class as relation', 'relation.oid', '=', 'trigger.tgrelid')
            ->join('pg_catalog.pg_namespace as namespace', 'namespace.oid', '=', 'relation.relnamespace')
            ->where('namespace.nspname', 'public')->where('trigger.tgisinternal', false)
            ->whereIn('relation.relname', self::TABLES)->orderBy('relation.relname')->orderBy('trigger.tgname')
            ->selectRaw('relation.relname, trigger.tgname, trigger.tgenabled, pg_get_triggerdef(trigger.oid) AS definition')
            ->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function rows(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }
}
