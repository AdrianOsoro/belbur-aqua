<?php

use Illuminate\Support\Facades\Schema;

it('provides bill-leading and service-fee history lookup indexes', function (string $table, string $name, array $columns) {
    $index = collect(Schema::getIndexes($table))->firstWhere('name', $name);

    expect($index)->not->toBeNull()
        ->and($index['columns'])->toBe($columns)
        ->and($index['unique'])->toBeFalse();
})->with([
    ['payment_allocations', 'payment_allocations_bill_id_idx', ['bill_id']],
    ['service_fee_payments', 'service_fee_payments_fee_date_id_idx', ['service_fee_id', 'payment_date', 'id']],
]);

it('rolls back only the new lookup indexes and can recreate them', function () {
    $tables = ['payment_allocations', 'service_fee_payments'];
    $names = ['payment_allocations_bill_id_idx', 'service_fee_payments_fee_date_id_idx'];
    $before = collect($tables)->mapWithKeys(fn ($table) => [$table => Schema::getIndexes($table)]);
    $migration = require database_path('migrations/2026_10_12_000000_add_financial_lookup_indexes.php');

    $migration->down();
    try {
        foreach ($tables as $table) {
            $expected = collect($before[$table])->reject(fn ($index) => in_array($index['name'], $names, true))->values()->all();
            expect(Schema::getIndexes($table))->toBe($expected);
        }
    } finally {
        $migration->up();
    }

    foreach ($tables as $table) {
        expect(Schema::getIndexes($table))->toBe($before[$table]);
    }
});
