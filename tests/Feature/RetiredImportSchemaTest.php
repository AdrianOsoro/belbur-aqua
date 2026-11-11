<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('has removed the retired staged import from the schema', function () {
    $retired = DB::table('pg_tables')->where('schemaname', 'public')
        ->where(fn ($query) => $query->where('tablename', 'like', 'customer_identity_%')
            ->orWhere('tablename', 'like', 'customer_service_import_%')
            ->orWhere('tablename', 'like', 'historical_%')
            ->orWhereIn('tablename', ['customer_import_runs', 'customer_import_run_items', 'customer_import_events', 'customer_import_financial_rows', 'customer_import_financial_row_revisions']))
        ->pluck('tablename');
    $functions = DB::table('pg_proc')->join('pg_namespace', 'pg_namespace.oid', '=', 'pg_proc.pronamespace')
        ->where('nspname', 'public')->where('proname', '~', '(customer_identity|customer_service_import|historical_financial|migration_hold)')
        ->pluck('proname');

    expect($retired)->toBeEmpty()
        ->and($functions)->toBeEmpty()
        ->and(Schema::hasColumn('customers', 'migration_hold'))->toBeFalse()
        ->and(Schema::hasColumns('customer_import_batches', ['financial_manifest_hash']))->toBeFalse()
        ->and(collect(Schema::getIndexes('customers'))->pluck('name'))->toContain('customers_phone_idx');
});

it('keeps the live customer import tables', function () {
    expect(Schema::hasTable('customer_import_batches'))->toBeTrue()
        ->and(Schema::hasTable('customer_import_rows'))->toBeTrue()
        ->and(Schema::hasTable('customer_import_results'))->toBeTrue()
        ->and(Schema::hasTable('customer_import_tasks'))->toBeTrue();
});
