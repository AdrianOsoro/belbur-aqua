<?php

use App\Models\Bill;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingService;
use App\Services\DataHealthService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->health = app(DataHealthService::class);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->tariff = TariffSchedule::create([
        'name' => 'Exact decimal tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.20', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $this->tariff->brackets()->createMany([
        ['min_consumption' => '0.0000', 'max_consumption' => '0.9999', 'rate_per_m3' => '0.10'],
        ['min_consumption' => '1.0000', 'max_consumption' => null, 'rate_per_m3' => '0.25'],
    ]);
    $this->customer = Customer::create([
        'customer_number' => 'HEALTH-CUSTOMER', 'name' => 'Health Customer', 'status' => 'ACTIVE',
    ]);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'HEALTH-CONNECTION', 'status' => 'ACTIVE',
    ]);
    $this->meter = Meter::create(['meter_number' => 'HEALTH-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.3000', 'created_by' => $this->admin->id,
    ]);
    $this->reading = function (string $period = '2026-02-01', string $value = '0.4000', string $purpose = 'BILLING', ?MeterInstallation $installation = null): MeterReading {
        return MeterReading::create([
            'meter_installation_id' => ($installation ?? $this->installation)->id,
            'billing_period' => $period, 'reading_date' => $period, 'reading_value' => $value,
            'reading_purpose' => $purpose, 'recorded_by' => $this->admin->id,
        ]);
    };
    $this->bill = function (string $period = '2026-02-01', string $value = '0.4000', string $previous = '0.3000'): Bill {
        return app(BillingService::class)->createBill(($this->reading)($period, $value), $previous);
    };
    $this->payment = function (string $amount = '0.21', ?Customer $customer = null): Payment {
        return Payment::create([
            'payment_number' => 'P-'.Str::uuid(), 'customer_id' => ($customer ?? $this->customer)->id,
            'amount' => $amount, 'method' => 'CASH', 'paid_at' => '2026-02-02', 'recorded_by' => $this->admin->id,
        ]);
    };
});

it('provides metadata and zero counts for a clean dataset', function () {
    ($this->bill)();
    $checks = $this->health->checks();
    expect(array_keys($checks))->toBe([
        'billing_without_bill', 'monitoring_with_bill', 'bill_reading_mismatch', 'billing_baseline_mismatch',
        'bill_overallocated', 'payment_overallocated', 'reconnection_overallocated', 'adjustment_overallocated',
        'allocation_customer_mismatch', 'bill_status_mismatch',
        'active_installation_conflict', 'active_connection_without_meter',
    ])->and($this->health->summary())->toBe(array_fill_keys(array_keys($checks), 0));
    foreach ($checks as $key => $metadata) {
        expect(array_keys($metadata))->toBe(['label', 'description', 'severity'])
            ->and($metadata['label'])->toBeString()->not->toBeEmpty()
            ->and($metadata['description'])->toBeString()->not->toBeEmpty()
            ->and($metadata['severity'])->toBe($key === 'active_connection_without_meter' ? 'warning' : 'error')
            ->and($this->health->findings($key))->toBeInstanceOf(LengthAwarePaginator::class)
            ->and($this->health->findings($key)->total())->toBe(0);
    }
});

it('detects a billing reading without a bill with uniform customer-linked columns', function () {
    $reading = ($this->reading)();
    $page = $this->health->findings('billing_without_bill');
    $row = $page->items()[0];
    expect($this->health->summary()['billing_without_bill'])->toBe(1)
        ->and(array_keys((array) $row))->toBe(['record_id', 'reference', 'customer_id', 'customer_name', 'reading_id', 'details', 'expected', 'actual'])
        ->and($row->record_id)->toBe($reading->id)->and($row->reading_id)->toBe($reading->id)
        ->and($row->customer_id)->toBe($this->customer->id)->and($row->customer_name)->toBe('Health Customer')
        ->and($row->reference)->toContain('HEALTH-CONNECTION')->and($row->details)->toBeString()
        ->and($row->expected)->toBeString()->and($row->actual)->toBeNull();
});

it('detects a bill linked to monitoring', function () {
    $bill = ($this->bill)();
    $bill->meterReading->update(['reading_purpose' => 'MONITORING']);
    expect($this->health->summary()['monitoring_with_bill'])->toBe(1)
        ->and($this->health->findings('monitoring_with_bill')->items()[0]->reading_id)->toBe($bill->meter_reading_id)
        ->and($this->health->summary()['billing_baseline_mismatch'])->toBe(0);
});

it('detects each reading and bill arithmetic discrepancy', function (array $change) {
    $bill = ($this->bill)();
    $bill->update($change);
    expect($this->health->summary()['bill_reading_mismatch'])->toBe(1)
        ->and($this->health->findings('bill_reading_mismatch')->items()[0]->record_id)->toBe($bill->id);
})->with([
    'linked current reading' => [['current_reading' => '0.5000', 'consumption' => '0.2000', 'consumption_charge' => '0.02', 'total_charges' => '0.22']],
    'endpoint consumption' => [['consumption' => '0.2000']],
    'original bracket rate' => [['rate_per_m3' => '0.20', 'consumption_charge' => '0.02', 'total_charges' => '0.22']],
    'consumption charge' => [['consumption_charge' => '0.02']],
    'charge total' => [['total_charges' => '0.22']],
    'billing period' => [['billing_period' => '2026-03-01']],
]);

it('detects bill ownership mismatch and missing original tariff brackets', function () {
    $bill = ($this->bill)();
    $other = $this->customer->connections()->create(['connection_number' => 'OTHER', 'status' => 'PENDING']);
    $bill->update(['connection_id' => $other->id]);
    expect($this->health->summary()['bill_reading_mismatch'])->toBe(1);
    $bill->update(['connection_id' => $this->connection->id]);
    $this->tariff->brackets()->delete();
    expect($this->health->summary()['bill_reading_mismatch'])->toBe(1);
});

it('uses initial reading then the previous billing period, excluding monitoring and other installations', function () {
    $first = ($this->bill)();
    $first->update(['previous_reading' => '0.2000']);
    $row = $this->health->findings('billing_baseline_mismatch')->items()[0];
    expect($row->expected)->toBe('0.3000')->and($row->actual)->toBe('0.2000');
    $first->update(['previous_reading' => '0.3000']);
    ($this->reading)('2026-03-01', '9.0000', 'MONITORING');
    // Reading date does not override billing-period baseline ordering.
    $first->meterReading->update(['reading_date' => '2026-05-01']);
    $second = ($this->bill)('2026-04-01', '0.5000', '0.4000');
    $this->installation->update(['removed_at' => '2026-05-01']);
    $replacement = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $this->meter->id,
        'installed_at' => '2026-05-01', 'initial_reading' => '50.0000', 'created_by' => $this->admin->id,
    ]);
    $reading = ($this->reading)('2026-06-01', '50.1000', 'BILLING', $replacement);
    app(BillingService::class)->createBill($reading, '50.0000');
    expect($this->health->summary())->toBe(array_fill_keys(array_keys($this->health->checks()), 0));
    $second->update(['previous_reading' => '0.4500']);
    expect($this->health->summary()['billing_baseline_mismatch'])->toBe(1)
        ->and($this->health->findings('billing_baseline_mismatch')->items()[0]->expected)->toBe('0.4000');
});

it('detects exact one-cent overallocations aggregated across payments and bills', function () {
    $first = ($this->bill)();
    $second = ($this->bill)('2026-03-01', '0.5000', '0.4000');
    $payment = ($this->payment)('0.21');
    PaymentAllocation::create(['bill_id' => $first->id, 'payment_id' => $payment->id, 'amount' => '0.11']);
    PaymentAllocation::create(['bill_id' => $second->id, 'payment_id' => $payment->id, 'amount' => '0.11']);
    $another = ($this->payment)('0.11');
    PaymentAllocation::create(['bill_id' => $first->id, 'payment_id' => $another->id, 'amount' => '0.11']);
    $counts = $this->health->summary();
    expect($counts['bill_overallocated'])->toBe(1)->and($counts['payment_overallocated'])->toBe(1);
    foreach (['bill_overallocated', 'payment_overallocated'] as $check) {
        $row = $this->health->findings($check)->items()[0];
        expect($row->expected)->toBe('0.21')->and($row->actual)->toBe('0.22')
            ->and($row->customer_id)->toBe($this->customer->id);
    }
});

it('detects allocation ownership mismatch linking to the bill customer', function () {
    $bill = ($this->bill)();
    $other = Customer::create(['customer_number' => 'OTHER', 'name' => 'Other Customer']);
    $payment = ($this->payment)('0.21', $other);
    $allocation = PaymentAllocation::create(['bill_id' => $bill->id, 'payment_id' => $payment->id, 'amount' => '0.01']);
    $row = $this->health->findings('allocation_customer_mismatch')->items()[0];
    expect($this->health->summary()['allocation_customer_mismatch'])->toBe(1)
        ->and($row->record_id)->toBe($allocation->id)->and($row->reading_id)->toBe($bill->meter_reading_id)
        ->and($row->customer_id)->toBe($this->customer->id)->and($row->expected)->toBe((string) $this->customer->id)
        ->and($row->actual)->toBe((string) $other->id)->and($row->reference)->toContain($payment->payment_number, $bill->bill_number);
});

it('derives bill status exactly including zero totals, zero allocations and overallocations', function (string $total, ?string $allocation, string $expected) {
    $bill = ($this->bill)();
    $bill->update(['total_charges' => $total, 'status' => 'VOID']);
    if ($allocation !== null) {
        $payment = ($this->payment)('1.00');
        PaymentAllocation::create(['bill_id' => $bill->id, 'payment_id' => $payment->id, 'amount' => $allocation]);
    }
    $row = $this->health->findings('bill_status_mismatch')->items()[0];
    expect($row->expected)->toBe($expected)->and($row->actual)->toBe('VOID')
        ->and($this->health->summary()['bill_status_mismatch'])->toBe(1);
    $bill->update(['status' => $expected]);
    expect($this->health->summary()['bill_status_mismatch'])->toBe(0);
})->with([
    'zero total without allocations' => ['0.00', null, 'PAID'],
    'zero total with zero allocation' => ['0.00', '0.00', 'PAID'],
    'unallocated' => ['0.21', null, 'UNPAID'],
    'zero allocation' => ['0.21', '0.00', 'UNPAID'],
    'partial' => ['0.21', '0.20', 'PARTIALLY_PAID'],
    'exact' => ['0.21', '0.21', 'PAID'],
    'overallocated' => ['0.21', '0.22', 'PAID'],
]);

it('consolidates connection and meter conflicts per active installation, ignoring removed history', function () {
    // RefreshDatabase rolls back this DDL and all fixtures in the test database.
    DB::statement('DROP INDEX meter_installations_one_active_per_connection');
    DB::statement('DROP INDEX meter_installations_one_active_per_meter');
    $otherConnection = $this->customer->connections()->create(['connection_number' => 'CONFLICT', 'status' => 'ACTIVE']);
    $otherMeter = Meter::create(['meter_number' => 'CONFLICT-METER']);
    $create = fn ($connection, $meter, $removed = null) => MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => $meter->id, 'installed_at' => '2026-02-01',
        'initial_reading' => '0.0000', 'created_by' => $this->admin->id, 'removed_at' => $removed,
    ]);
    $connectionConflict = $create($this->connection, $otherMeter);
    $meterConflict = $create($otherConnection, $this->meter);
    $create($this->connection, $this->meter, '2026-03-01');
    $page = $this->health->findings('active_installation_conflict', 2);
    expect($page->total())->toBe(3)->and($page->lastPage())->toBe(2)
        ->and($this->health->summary()['active_installation_conflict'])->toBe(3)
        ->and(array_column($page->items(), 'record_id'))->toBe([$this->installation->id, $connectionConflict->id]);
    $all = $this->health->findings('active_installation_conflict')->items();
    expect(array_column($all, 'record_id'))->toContain($meterConflict->id)
        ->and($all[0]->actual)->toBe('connection=2; meter=2')->and($all[0]->reading_id)->toBeNull();
});

it('warns only for active connections without an active installation', function () {
    foreach (['ACTIVE', 'PENDING', 'DISCONNECTED', 'CLOSED'] as $status) {
        $this->customer->connections()->create(['connection_number' => 'NO-METER-'.$status, 'status' => $status]);
    }
    $this->installation->update(['removed_at' => '2026-02-01']);
    expect($this->health->summary()['active_connection_without_meter'])->toBe(2)
        ->and($this->health->findings('active_connection_without_meter')->items()[0]->reading_id)->toBeNull();
});

it('has no false positives for valid billing, monitoring, tariff history, rounding and payments', function () {
    $readingService = app(ReadingService::class);
    $record = fn ($month, $value, $purpose = 'BILLING') => $readingService->record(
        $this->installation, Carbon::parse($month), Carbon::parse($month), $value, $this->admin, readingPurpose: $purpose,
    );
    $first = $record('2026-02-01', '0.4500'); // 0.15 * 0.10 = 0.015 -> 0.02
    $record('2026-03-01', '9.0000', 'MONITORING');
    $second = $record('2026-04-01', '1.4500'); // whole-consumption second bracket
    $third = $record('2026-05-01', '1.5500');
    $payment = ($this->payment)('1.00'); // unallocated credit is valid
    app(PaymentService::class)->allocate($payment, $first, '0.22', actor: $this->admin);
    app(PaymentService::class)->allocate($payment, $second, '0.10', actor: $this->admin);
    // A changed schedule standing fee must not invalidate bills' stored standing fees.
    $this->tariff->update(['effective_to' => '2026-05-31', 'standing_fee' => '9.00']);
    $newTariff = TariffSchedule::create([
        'name' => 'New tariff', 'effective_from' => '2026-06-01', 'standing_fee' => '0.00',
        'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $newTariff->brackets()->create(['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '0.00']);
    $zero = $record('2026-06-01', '1.5500');
    $zeroAllocationPayment = ($this->payment)('0.01');
    PaymentAllocation::create(['bill_id' => $third->id, 'payment_id' => $zeroAllocationPayment->id, 'amount' => '0.00']);
    expect($zero->status)->toBe('PAID')->and($this->health->summary())->toBe(array_fill_keys(array_keys($this->health->checks()), 0));
});

it('paginates in SQL with stable order, bounded page sizes and consistent counts', function () {
    foreach (range(1, 7) as $month) {
        ($this->reading)(sprintf('2026-%02d-01', $month));
    }
    request()->merge(['page' => 2]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });
    $page = $this->health->findings('billing_without_bill', 3);
    expect($page->total())->toBe(7)->and($page->currentPage())->toBe(2)->and($page->lastPage())->toBe(3)
        ->and(count($page->items()))->toBe(3)->and($page->items()[0]->reference)->toContain('2026-04-01')
        ->and(count($queries))->toBe(2)->and($queries[0])->toContain('count(*)')
        ->and($queries[1])->toContain('limit 3 offset 3');
    expect($this->health->summary()['billing_without_bill'])->toBe($page->total())
        ->and($this->health->findings('billing_without_bill', 10000)->perPage())->toBe(100)
        ->and($this->health->findings('billing_without_bill', 0)->perPage())->toBe(1)
        ->and($this->health->findings('billing_without_bill', -1)->perPage())->toBe(1);
});

it('rejects unknown checks before issuing SQL', function (string $check) {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = $query->sql;
    });
    expect(fn () => $this->health->findings($check))->toThrow(InvalidArgumentException::class)
        ->and($queries)->toBe([]);
})->with(['', 'unknown', 'BILLING_WITHOUT_BILL', 'billing_without_bill; DELETE FROM bills']);

it('runs metadata, summaries and every findings query read-only without loading datasets for counts', function () {
    ($this->bill)();
    ($this->reading)('2026-03-01');
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = strtolower(ltrim($query->sql));
    });
    $checks = $this->health->checks();
    expect($queries)->toBe([]);
    $counts = $this->health->summary();
    expect(count($queries))->toBe(count($checks));
    foreach ($queries as $query) {
        expect($query)->toStartWith('select count(*)');
    }
    foreach (array_keys($checks) as $check) {
        expect($this->health->findings($check)->total())->toBe($counts[$check]);
    }
    foreach ($queries as $query) {
        expect($query)->toStartWith('select')->not->toMatch('/\b(insert|update|delete)\b/');
    }
});
