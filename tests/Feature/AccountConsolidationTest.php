<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReconnectionRequest;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\DataHealthService;
use App\Services\PaymentService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ReferenceAccountService;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::factory()->create(['customer_number' => 'CONSOLIDATED', 'name' => 'Consolidated Customer']);
    $this->connection = Connection::factory()->create(['customer_id' => $this->customer->id]);
    $this->accounts = app(ReferenceAccountService::class);
    $this->fee = fn (string $number = 'CONSOLIDATED-FEE', ?int $connectionId = null) => ReconnectionRequest::create([
        'request_number' => $number, 'customer_id' => $this->customer->id,
        'connection_id' => $connectionId ?? $this->connection->id, 'fee_amount' => '1000.00',
        'assessed_at' => '2026-02-01', 'requested_by' => $this->admin->id, 'status' => 'PENDING',
        'operation_key' => (string) Str::uuid(), 'request_payload_hash' => hash('sha256', $number),
    ]);
    $this->adjustment = fn (string $type, string $amount) => AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'type' => $type, 'amount' => $amount,
        'adjustment_date' => '2026-01-01', 'reason' => 'Consolidation test', 'created_by' => $this->admin->id,
    ]);
});

it('keeps water metrics distinct while summary batch directory and statement include targeted fees', function () {
    $tariff = TariffSchedule::create([
        'name' => 'Consolidation tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $meter = Meter::create(['meter_number' => 'CONSOLIDATED-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id, 'billing_period' => '2026-01-01',
        'reading_date' => '2026-01-01', 'reading_value' => '100.0000', 'recorded_by' => $this->admin->id,
    ]);
    Bill::create([
        'bill_number' => 'CONSOLIDATED-BILL', 'connection_id' => $this->connection->id,
        'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
        'billing_period' => '2026-01-01', 'previous_reading' => '0.0000', 'current_reading' => '100.0000',
        'consumption' => '100.0000', 'rate_per_m3' => '1.00', 'consumption_charge' => '100.00',
        'standing_fee' => '0.00', 'total_charges' => '100.00', 'due_date' => '2026-01-15', 'status' => 'UNPAID',
    ]);
    ($this->adjustment)('OPENING_BALANCE', '200.00');
    ($this->adjustment)('CREDIT_ADJUSTMENT', '25.00');
    $fee = ($this->fee)();
    app(PaymentService::class)->recordAndAllocate(
        $this->customer, null, '400.00', 'CASH', Carbon::parse('2026-03-01'), $this->admin,
        reconnectionRequest: $fee, allocationReason: 'Target reconnection fee',
    );

    expect($this->accounts->summary($this->customer))->toBe([
        'total_billed' => '100.00', 'total_payments_received' => '400.00',
        'total_allocated' => '400.00', 'unallocated_credit' => '0.00',
        'total_outstanding' => '100.00', 'service_fee_outstanding' => '0.00', 'account_balance' => '875.00',
    ])->and($this->accounts->reconnectionTotals($this->customer))->toBe([
        'charged' => '1000.00', 'paid' => '400.00', 'outstanding' => '600.00',
    ])->and($this->accounts->waterArrears($this->customer))->toBe('275.00')
        ->and($this->accounts->accountBalances([$this->customer->id])->get($this->customer->id))->toBe('875.00');

    Livewire::test('admin.customers.manage-customers')
        ->assertViewHas('customers', fn ($rows) => (string) $rows->first()->account_balance === '875.00')
        ->assertViewHas('stats', fn ($stats) => (float) $stats['total_outstanding'] === 875.0)
        ->set('balanceFilter', 'OWING')
        ->assertViewHas('customers', fn ($rows) => $rows->total() === 1);

    $full = $this->accounts->ledger($this->customer);
    expect($full->where('type', 'RECONNECTION_FEE'))->toHaveCount(1)
        ->and($full->last()['balance'])->toBe('875.00');
    LengthAwarePaginator::currentPageResolver(fn () => 2);
    try {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page = $this->accounts->paginatedLedger($this->customer, 3);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        LengthAwarePaginator::currentPageResolver(fn () => 1);
    }
    $expected = $full->slice(3)->map(fn ($row) => [...$row, 'date' => $row['date']->toDateString()])->values()->all();
    expect($queries)->toHaveCount(1)->and($page->total())->toBe(5)
        ->and($page->items())->toBe($expected);
});

it('scopes fee ownership to its snapshot and uses constant aggregate query counts', function () {
    ($this->fee)();
    $other = Customer::factory()->create(['customer_number' => 'NEW-OWNER']);
    $this->connection->update(['customer_id' => $other->id]);
    foreach (range(1, 20) as $i) {
        $connection = $this->customer->connections()->create([
            'connection_number' => 'CONSOLIDATED-'.$i, 'status' => 'DISCONNECTED',
        ]);
        ($this->fee)('CONSOLIDATED-FEE-'.$i, $connection->id);
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $summary = $this->accounts->summary($this->customer);
        $fees = $this->accounts->reconnectionTotals($this->customer);
        $arrears = $this->accounts->waterArrears($this->customer);
        $balances = $this->accounts->accountBalances([$this->customer->id, $other->id]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }
    expect($queries)->toHaveCount(4)
        ->and($summary['account_balance'])->toBe('21000.00')
        ->and($fees['charged'])->toBe('21000.00')
        ->and($arrears)->toBe('0.00')
        ->and($balances->get($other->id))->toBe('0.00')
        ->and($this->accounts->ledger($this->customer))->toHaveCount(21)
        ->and($this->accounts->ledger($other))->toBeEmpty();
});

it('applies existing receipt credit to new positive adjustments but never to accounting credits or retries', function () {
    $payment = Payment::create([
        'payment_number' => 'CONSOLIDATED-CREDIT', 'customer_id' => $this->customer->id,
        'amount' => '100.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    $service = app(AccountAdjustmentService::class);
    $record = fn (string $type, string $key) => $service->record(
        $this->customer, $type, '60.00', Carbon::parse('2026-01-01'), $this->admin,
        'Consolidation credit application', operationKey: $key,
    );
    $credit = $record('CREDIT_ADJUSTMENT', 'consolidation-credit');
    expect($payment->allocations()->count())->toBe(0);
    $opening = $record('OPENING_BALANCE', 'consolidation-opening');
    $debit = $record('DEBIT_ADJUSTMENT', 'consolidation-debit');
    expect($opening->paymentAllocations()->sole()->amount)->toBe('60.00')
        ->and($debit->paymentAllocations()->sole()->amount)->toBe('40.00')
        ->and($credit->paymentAllocations()->count())->toBe(0)
        ->and($record('OPENING_BALANCE', 'consolidation-opening')->id)->toBe($opening->id)
        ->and($payment->allocations()->count())->toBe(2)
        ->and(app(DataHealthService::class)->summary()['adjustment_overallocated'])->toBe(0);
});

it('reports fee and adjustment ownership and invalid target totals without per allocation queries', function () {
    $fee = ($this->fee)();
    $credit = ($this->adjustment)('CREDIT_ADJUSTMENT', '20.00');
    $debit = ($this->adjustment)('DEBIT_ADJUSTMENT', '10.00');
    $other = Customer::factory()->create(['customer_number' => 'HEALTH-OTHER']);
    $payment = Payment::create([
        'payment_number' => 'CONSOLIDATED-HEALTH', 'customer_id' => $other->id,
        'amount' => '2000.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    foreach ([
        ['reconnection_request_id' => $fee->id, 'amount' => '1000.01'],
        ['account_adjustment_id' => $credit->id, 'amount' => '1.00'],
        ['account_adjustment_id' => $debit->id, 'amount' => '10.01'],
    ] as $target) {
        PaymentAllocation::create(['payment_id' => $payment->id, ...$target]);
    }
    // The fee belongs to the assessment customer even after connection transfer.
    $this->connection->update(['customer_id' => $other->id]);
    $health = app(DataHealthService::class);
    expect($health->findings('allocation_customer_mismatch')->total())->toBe(3)
        ->and($health->findings('reconnection_overallocated')->total())->toBe(1)
        ->and($health->findings('adjustment_overallocated')->total())->toBe(2);
    foreach ($health->findings('allocation_customer_mismatch') as $finding) {
        expect($finding->customer_id)->toBe($this->customer->id);
    }
});
