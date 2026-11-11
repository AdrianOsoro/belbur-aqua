<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function indexNames(string $table): array
{
    return collect(Schema::getIndexes($table))->pluck('name')->all();
}

it('indexes the read paths that grow with history', function (string $table, string $name) {
    expect(indexNames($table))->toContain($name);
})->with([
    ['payment_allocations', 'payment_allocations_service_fee_id_idx'],
    ['bills', 'bills_billing_period_idx'],
    ['bills', 'bills_unpaid_due_date_idx'],
    ['customers', 'customers_name_trgm_idx'],
    ['customers', 'customers_customer_number_trgm_idx'],
    ['customers', 'customers_phone_trgm_idx'],
    ['connections', 'connections_connection_number_trgm_idx'],
    ['connections', 'connections_zone_trgm_idx'],
    ['connections', 'connections_address_trgm_idx'],
    ['meters', 'meters_meter_number_trgm_idx'],
]);

it('keeps one index per column list', function () {
    expect(indexNames('connections'))->toContain('connections_customer_status_idx')->not->toContain('connections_customer_id_status_index')
        ->and(indexNames('payments'))->toContain('payments_customer_paid_at_id_idx')->not->toContain('payments_customer_id_idx');
});

it('limits the unpaid due-date index to bills that still owe money', function () {
    $definition = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'bills_unpaid_due_date_idx'")->indexdef;

    expect($definition)->toContain("'UNPAID'")->toContain("'PARTIALLY_PAID'")->not->toContain("'PAID'::");
});

it('rolls back and reapplies cleanly', function () {
    $tables = ['payment_allocations', 'bills', 'customers', 'connections', 'meters', 'payments'];
    $before = collect($tables)->mapWithKeys(fn ($table) => [$table => collect(Schema::getIndexes($table))->sortBy('name')->values()->all()]);
    $migration = require database_path('migrations/2026_11_14_000000_tune_read_path_indexes.php');

    $migration->down();
    try {
        expect(indexNames('payment_allocations'))->not->toContain('payment_allocations_service_fee_id_idx')
            ->and(indexNames('payments'))->toContain('payments_customer_id_idx');
    } finally {
        $migration->up();
    }

    foreach ($tables as $table) {
        expect(collect(Schema::getIndexes($table))->sortBy('name')->values()->all())->toBe($before[$table]);
    }
});
