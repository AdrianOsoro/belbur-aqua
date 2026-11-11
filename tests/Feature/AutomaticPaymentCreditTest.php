<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\BillingService;
use App\Services\DataHealthService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\ReferenceAccountService;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11')->startOfDay());
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create([
        'customer_number' => 'AUTO-CUSTOMER', 'name' => 'Automatic credit customer', 'status' => 'ACTIVE',
    ]);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'AUTO-CONNECTION', 'status' => 'ACTIVE',
    ]);
    $meter = Meter::create(['meter_number' => 'AUTO-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'Automatic credit flat tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create([
        'min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '100.00',
    ]);

    $this->record = function (string $period, string $value, string $purpose = 'BILLING', ?MeterInstallation $installation = null): ?Bill {
        return app(ReadingService::class)->record(
            $installation ?? $this->installation, Carbon::parse($period), Carbon::parse($period)->addDays(2),
            $value, $this->admin, readingPurpose: $purpose,
        );
    };
    $this->payment = function (string $amount, string $paidAt = '2026-09-04', ?Connection $connection = null, ?Customer $customer = null): Payment {
        return Payment::create([
            'payment_number' => 'PAY-'.Str::uuid(), 'customer_id' => ($customer ?? $this->customer)->id,
            'connection_id' => ($connection ?? $this->connection)->id, 'amount' => $amount,
            'method' => 'CASH', 'paid_at' => $paidAt, 'recorded_by' => $this->admin->id,
        ]);
    };
    $this->credit = fn (): string => app(ReferenceAccountService::class)->unallocatedCredit(
        Payment::where('customer_id', $this->customer->id)->with('allocations')->get(),
    );
    $this->charges = fn (Bill $bill): array => Arr::except($bill->fresh()->getAttributes(), ['status', 'updated_at']);
    $this->assertAutomaticOperations = function (Bill $bill, int $count): void {
        $operations = DB::table('payment_allocation_operations')
            ->whereIn('payment_allocation_id', $bill->paymentAllocations()->select('id'))->orderBy('id')->get();
        expect($operations)->toHaveCount($count)
            ->and($operations->pluck('operation_key')->unique())->toHaveCount($count);
        foreach ($operations as $operation) {
            expect(Str::isUuid($operation->operation_key))->toBeTrue();
            $allocation = $bill->paymentAllocations()->findOrFail($operation->payment_allocation_id);
            expect($operation->amount)->toBe($allocation->amount)
                ->and($operation->payload_hash)->toBe(hash('sha256', json_encode([
                    'payment' => $allocation->payment_id, 'bill' => $bill->id, 'amount' => $operation->amount,
                ], JSON_THROW_ON_ERROR)));
        }
    };
});

afterEach(function () {
    $this->travelBack();
    $health = app(DataHealthService::class);
    foreach ($health->summary() as $check => $count) {
        if ($health->checks()[$check]['audience'] === 'integrity') {
            expect($count, $check)->toBe(0);
        }
    }
});

it('applies credit when BillingService creates a bill directly inside its existing transaction', function () {
    ($this->payment)('500.00');
    $reading = MeterReading::create([
        'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-03', 'reading_value' => '108.0000',
        'reading_purpose' => 'BILLING', 'recorded_by' => $this->admin->id,
    ]);
    $level = DB::transactionLevel();
    $real = new PaymentService;
    $this->partialMock(PaymentService::class, function ($mock) use ($real, $level): void {
        $mock->shouldReceive('applyAvailableCredit')->once()->andReturnUsing(function (Bill $bill) use ($real, $level): string {
            expect(DB::transactionLevel())->toBeGreaterThan($level);

            return $real->applyAvailableCredit($bill);
        });
    });
    $bill = app(BillingService::class)->createBill($reading, '100.0000');
    expect($bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(app(PaymentService::class)->outstanding($bill))->toBe('300.00');
    ($this->assertAutomaticOperations)($bill, 1);
});

it('applies the KES 500 left from a KES 1500 payment on a KES 1000 bill to the next KES 800 bill', function () {
    $previous = ($this->record)('2026-09-01', '110.0000');
    $payment = app(PaymentService::class)->recordAndAllocate(
        $this->customer, $previous, '1500.00', 'CASH', Carbon::parse('2026-09-04'), $this->admin,
    );
    $paymentBefore = $payment->fresh()->getAttributes();
    $previousBefore = $previous->fresh()->getAttributes();
    expect($previous->fresh()->status)->toBe('PAID')->and(($this->credit)())->toBe('500.00');

    $next = ($this->record)('2026-10-01', '118.0000');

    expect($next->fresh())->consumption->toBe('8.0000')->rate_per_m3->toBe('100.00')
        ->consumption_charge->toBe('800.00')->standing_fee->toBe('0.00')
        ->total_charges->toBe('800.00')->status->toBe('PARTIALLY_PAID');
    expect($next->paymentAllocations()->sole()->amount)->toBe('500.00')
        ->and(app(PaymentService::class)->outstanding($next))->toBe('300.00')
        ->and(($this->credit)())->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('300.00')
        ->and($payment->fresh()->getAttributes())->toBe($paymentBefore)
        ->and($previous->fresh()->getAttributes())->toBe($previousBefore);
    ($this->assertAutomaticOperations)($next, 1);
});

it('fully pays a new bill and carries excess credit into the following month', function (string $amount, string $remaining, string $followingStatus, string $followingOutstanding) {
    $payment = ($this->payment)($amount);
    $before = $payment->fresh()->getAttributes();
    $bill = ($this->record)('2026-09-01', '108.0000');
    expect($bill->fresh()->status)->toBe('PAID')
        ->and($bill->paymentAllocations()->sole()->amount)->toBe('800.00')
        ->and(($this->credit)())->toBe($remaining);
    ($this->assertAutomaticOperations)($bill, 1);

    $following = ($this->record)('2026-10-01', '116.0000');
    expect($following->fresh()->status)->toBe($followingStatus)
        ->and(app(PaymentService::class)->outstanding($following))->toBe($followingOutstanding)
        ->and(($this->credit)())->toBe('0.00')
        ->and($payment->fresh()->getAttributes())->toBe($before);
    ($this->assertAutomaticOperations)($following, $remaining === '0.00' ? 0 : 1);
})->with([
    'exact full payment' => ['800.00', '0.00', 'UNPAID', '800.00'],
    'excess pays part of next month' => ['1100.00', '300.00', 'PARTIALLY_PAID', '500.00'],
    'excess pays all of next month' => ['1600.00', '800.00', 'PAID', '0.00'],
]);

it('splits credit FIFO by paid_at then id rather than insertion order alone', function () {
    $newest = ($this->payment)('500.00', '2026-09-06');
    $firstTie = ($this->payment)('200.00', '2026-09-04');
    $oldest = ($this->payment)('300.00', '2026-09-03');
    $secondTie = ($this->payment)('400.00', '2026-09-04');
    $before = Payment::orderBy('id')->get()->map->getAttributes()->all();

    $bill = ($this->record)('2026-09-01', '108.0000');

    expect($bill->paymentAllocations()->orderBy('id')->get()->map(fn ($allocation) => [
        $allocation->payment_id, $allocation->amount,
    ])->all())->toBe([
        [$oldest->id, '300.00'], [$firstTie->id, '200.00'], [$secondTie->id, '300.00'],
    ])->and($newest->allocations()->count())->toBe(0)
        ->and(($this->credit)())->toBe('600.00')->and($bill->fresh()->status)->toBe('PAID')
        ->and(Payment::orderBy('id')->get()->map->getAttributes()->all())->toBe($before);
    ($this->assertAutomaticOperations)($bill, 3);
});

it('uses credit from another connection of the same customer but excludes another customer and all prior allocations', function () {
    $otherConnection = $this->customer->connections()->create([
        'connection_number' => 'AUTO-SECOND-CONNECTION', 'status' => 'ACTIVE',
    ]);
    $meter = Meter::create(['meter_number' => 'AUTO-SECOND-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $otherConnection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $oldBill = ($this->record)('2026-09-01', '110.0000', installation: $installation);
    $otherConnection->update(['status' => 'DISCONNECTED']);
    $used = ($this->payment)('1000.00', '2026-09-02', $otherConnection);
    seedBillAllocation($used, $oldBill, '1000.00');
    $oldBillBefore = $oldBill->fresh()->getAttributes();
    $available = ($this->payment)('500.00', '2026-09-03', $otherConnection);
    $otherCustomer = Customer::create([
        'customer_number' => 'AUTO-OTHER-CUSTOMER', 'name' => 'Other customer', 'status' => 'ACTIVE',
    ]);
    $foreignConnection = $otherCustomer->connections()->create([
        'connection_number' => 'AUTO-FOREIGN-CONNECTION', 'status' => 'PENDING',
    ]);
    $foreign = ($this->payment)('2000.00', '2026-09-01', $foreignConnection, $otherCustomer);

    $bill = ($this->record)('2026-09-01', '108.0000');

    expect($bill->paymentAllocations()->sole()->payment_id)->toBe($available->id)
        ->and($bill->paymentAllocations()->sole()->amount)->toBe('500.00')
        ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(app(PaymentService::class)->outstanding($bill))->toBe('300.00')
        ->and($used->allocations()->sum('amount'))->toBe('1000.00')
        ->and($foreign->allocations()->count())->toBe(0)
        ->and($oldBill->fresh()->getAttributes())->toBe($oldBillBefore);
    ($this->assertAutomaticOperations)($bill, 1);
});

it('subtracts partially allocated money on another connection before spending the remainder', function () {
    $oldBill = ($this->record)('2026-09-01', '110.0000');
    $otherConnection = $this->customer->connections()->create([
        'connection_number' => 'AUTO-CREDIT-SOURCE', 'status' => 'PENDING',
    ]);
    $payment = ($this->payment)('1500.00', connection: $otherConnection);
    seedBillAllocation($payment, $oldBill, '1000.00');

    $bill = ($this->record)('2026-10-01', '118.0000');

    expect($bill->paymentAllocations()->sole()->amount)->toBe('500.00')
        ->and($payment->allocations()->sum('amount'))->toBe('1500.00')
        ->and(app(PaymentService::class)->outstanding($bill))->toBe('300.00');
    ($this->assertAutomaticOperations)($bill, 1);
});

it('leaves a bill without available payment credit completely unchanged on helper retries', function () {
    $bill = ($this->record)('2026-09-01', '108.0000');
    $before = $bill->fresh()->getAttributes();
    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('0.00')
        ->and($bill->fresh()->getAttributes())->toBe($before)->and($bill->status)->toBe('UNPAID');
    $this->assertDatabaseCount('payment_allocations', 0);
    $this->assertDatabaseCount('payment_allocation_operations', 0);
});

it('does not spend credit on zero charge bills or monitoring readings', function () {
    $payment = ($this->payment)('500.00');
    $before = $payment->fresh()->getAttributes();
    $zero = ($this->record)('2026-09-01', '100.0000');
    $zeroBefore = $zero->fresh()->getAttributes();
    expect($zero->status)->toBe('PAID')
        ->and(app(PaymentService::class)->applyAvailableCredit($zero))->toBe('0.00')
        ->and(($this->record)('2026-10-01', '108.0000', 'MONITORING'))->toBeNull()
        ->and($zero->fresh()->getAttributes())->toBe($zeroBefore)
        ->and($payment->fresh()->getAttributes())->toBe($before)
        ->and(($this->credit)())->toBe('500.00');
    $this->assertDatabaseCount('bills', 1);
    $this->assertDatabaseCount('payment_allocations', 0);
    $this->assertDatabaseCount('payment_allocation_operations', 0);
});

it('returns exact newly applied credit and makes retries write-free without changing account balance or charges', function () {
    $bill = ($this->record)('2026-09-01', '108.0000');
    $charges = ($this->charges)($bill);
    $payment = ($this->payment)('0.30');
    $paymentBefore = $payment->fresh()->getAttributes();
    $balance = app(AccountService::class)->accountBalance($this->customer);
    $service = app(PaymentService::class);
    expect($service->applyAvailableCredit($bill))->toBe('0.30')
        ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance)
        ->and(($this->charges)($bill))->toBe($charges)
        ->and($payment->fresh()->getAttributes())->toBe($paymentBefore);
    ($this->assertAutomaticOperations)($bill, 1);
    $billBefore = $bill->fresh()->getAttributes();
    $allocationsBefore = DB::table('payment_allocations')->orderBy('id')->get()->toJson();
    $operationsBefore = DB::table('payment_allocation_operations')->orderBy('id')->get()->toJson();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    expect($service->applyAvailableCredit($bill))->toBe('0.00')
        ->and($service->applyAvailableCredit($bill->fresh()))->toBe('0.00')
        ->and($writes)->toBe([])
        ->and($bill->fresh()->getAttributes())->toBe($billBefore)
        ->and(DB::table('payment_allocations')->orderBy('id')->get()->toJson())->toBe($allocationsBefore)
        ->and(DB::table('payment_allocation_operations')->orderBy('id')->get()->toJson())->toBe($operationsBefore);
});

it('discovers stored bill ownership and locks customer connection bill and payments before reading payment balances', function () {
    $bill = ($this->record)('2026-09-01', '108.0000');
    $payment = ($this->payment)('500.00');
    $bill->connection_id = 999999;
    $bill->total_charges = '0.00';
    $bill->status = 'PAID';
    $bill->setRelation('connection', new Connection(['customer_id' => 999999]));
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings, DB::connection($query->connectionName)->transactionLevel()];
    });

    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('500.00');

    $locks = array_values(array_filter($queries, fn ($query) => str_contains(strtolower($query[0]), 'for update')));
    $previous = -1;
    foreach (['customers', 'connections', 'bills', 'payments'] as $index => $table) {
        $position = array_find_key($locks, fn ($query) => str_contains($query[0], 'from "'.$table.'"'));
        expect($position)->toBeGreaterThan($previous)
            ->and($locks[$position][1])->toContain([$this->customer->id, $this->connection->id, $bill->id, $this->customer->id][$index])
            ->and($locks[$position][2])->toBeGreaterThan(0);
        $previous = $position;
    }
    $paymentLock = array_find_key($queries, fn ($query) => str_contains($query[0], '"payments"') && str_contains($query[0], 'for update'));
    $paymentSums = array_filter($queries, fn ($query) => str_contains($query[0], 'from "payments"')
        && str_contains($query[0], '"allocated_amount"') && str_contains($query[0], 'for update'));
    expect($paymentLock)->not->toBeNull()
        ->and($paymentSums)->toHaveCount(1)
        ->and($queries[$paymentLock][0])->toContain('"allocated_amount"', 'SUM(', 'for update')
        ->and($bill->fresh()->total_charges)->toBe('800.00')
        ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID');
    ($this->assertAutomaticOperations)($bill, 1);
});

it('tops up a retained zero allocation with a UUID operation for only newly applied credit', function () {
    $bill = ($this->record)('2026-09-01', '108.0000');
    $payment = ($this->payment)('0.30');
    $allocation = $payment->allocations()->create(['bill_id' => $bill->id, 'amount' => '0.00']);
    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('0.30')
        ->and($allocation->fresh()->amount)->toBe('0.30');
    $this->assertDatabaseCount('payment_allocations', 1);
    ($this->assertAutomaticOperations)($bill, 1);
    $corrections = app(MeterReadingCorrectionService::class);
    $corrections->correct($bill->meterReading, '100.0010', $this->admin, 'Release excess received credit');
    // Restoring the bill re-applies the released credit itself, topping up the same allocation.
    $corrections->correct($bill->meterReading, '108.0000', $this->admin, 'Restore measured consumption');
    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('0.00')
        ->and($allocation->fresh()->amount)->toBe('0.30')
        ->and($payment->fresh()->amount)->toBe('0.30');
    $operations = DB::table('payment_allocation_operations')->where('payment_allocation_id', $allocation->id)->orderBy('id')->get();
    expect($operations->pluck('amount')->all())->toBe(['0.30', '0.20']);
    foreach ($operations as $operation) {
        expect(Str::isUuid($operation->operation_key))->toBeTrue()
            ->and($operation->payload_hash)->toBe(hash('sha256', json_encode([
                'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $operation->amount,
            ], JSON_THROW_ON_ERROR)));
    }
    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('0.00');
    $this->assertDatabaseCount('payment_allocation_operations', 2);
});

it('advances bounded FIFO batches past exhausted payments with constant aggregate and parent lock work', function () {
    $oldBill = ($this->record)('2026-08-01', '100.0105');
    // More than one batch, with identical timestamps: ID is essential to cursor progression.
    for ($i = 0; $i < 105; $i++) {
        $payment = ($this->payment)('0.01', '2026-08-04');
        $payment->allocations()->create(['bill_id' => $oldBill->id, 'amount' => '0.01']);
    }
    $oldBill->update(['status' => 'PAID']);
    $bill = ($this->record)('2026-09-01', '108.0105');
    for ($i = 0; $i < 105; $i++) {
        ($this->payment)('0.01', '2026-08-04');
    }
    $beforeCharges = ($this->charges)($bill);
    $beforeBalance = app(AccountService::class)->accountBalance($this->customer);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    expect(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('1.05');
    $captured = $queries;
    $batches = array_values(array_filter($captured, fn ($sql) => str_contains($sql, 'from "payments"')
        && str_contains($sql, '"allocated_amount"') && str_contains($sql, 'for update')));
    expect($batches)->toHaveCount(2);
    foreach ($batches as $index => $sql) {
        expect($sql)->toContain('limit 100', 'for update')->not->toContain('offset');
        if ($index > 0) {
            expect($sql)->toContain('"paid_at" >', '"id" >');
        }
    }
    // Count actual receipt batches, not aggregate aliases inside the eligible-charge union.
    expect(array_filter($captured, fn ($sql) => str_contains($sql, 'from "payments"')
        && str_contains(strtolower($sql), 'sum(') && str_contains($sql, 'for update')))->toHaveCount(2);
    foreach (['customers', 'connections', 'bills'] as $table) {
        expect(array_filter($captured, fn ($sql) => str_contains($sql, 'from "'.$table.'"') && str_contains($sql, 'for update')))->toHaveCount(2);
    }
    expect(array_filter($captured, fn ($sql) => str_starts_with($sql, 'update "bills"')))->toHaveCount(1);
    expect(($this->charges)($bill))->toBe($beforeCharges)
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($beforeBalance)
        ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID');
    ($this->assertAutomaticOperations)($bill, 105);
});

it('locks existing allocations once per FIFO batch while preserving missing zero and nonzero top-ups', function (int $paymentCount) {
    $bill = ($this->record)('2026-09-01', '108.0000');
    $charges = ($this->charges)($bill);
    $expectedApplied = '0.00';
    $payments = [];
    $existingIds = [];
    $available = [];
    for ($i = 0; $i < $paymentCount; $i++) {
        $payment = ($this->payment)('0.03');
        $payments[$payment->id] = $payment->fresh()->getAttributes();
        $alreadyAllocated = $i % 3 === 1 ? '0.01' : '0.00';
        if ($i % 3 !== 2) {
            $existingIds[$payment->id] = $payment->allocations()->create([
                'bill_id' => $bill->id, 'amount' => $alreadyAllocated,
            ])->id;
        }
        $available[$payment->id] = Decimal::subtract('0.03', $alreadyAllocated);
        $expectedApplied = Decimal::add($expectedApplied, $available[$payment->id]);
    }
    $balance = app(AccountService::class)->accountBalance($this->customer);
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $applied = app(PaymentService::class)->applyAvailableCredit($bill);
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $allocationReads = $queries->filter(fn ($sql) => str_starts_with($sql, 'select * from "payment_allocations"'));
    expect($allocationReads)->toHaveCount((int) ceil($paymentCount / 100));
    foreach ($allocationReads as $sql) {
        expect($sql)->toContain('"payment_id" in (', 'order by "id" asc', 'for update')
            ->not->toContain('limit 1');
    }
    expect($applied)->toBe($expectedApplied)
        ->and(($this->charges)($bill))->toBe($charges)
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance)
        ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID');
    $allocations = $bill->paymentAllocations()->get()->keyBy('payment_id');
    $operations = DB::table('payment_allocation_operations')->whereIn('payment_allocation_id', $allocations->pluck('id'))->get();
    expect($allocations)->toHaveCount($paymentCount)->and($operations)->toHaveCount($paymentCount)
        ->and($operations->pluck('operation_key')->unique())->toHaveCount($paymentCount);
    foreach (Payment::query()->whereIn('id', array_keys($payments))->get() as $payment) {
        $allocation = $allocations->get($payment->id);
        $operation = $operations->firstWhere('payment_allocation_id', $allocation->id);
        expect($payment->getAttributes())->toBe($payments[$payment->id])
            ->and($allocation->amount)->toBe('0.03')
            ->and($operation->amount)->toBe($available[$payment->id])
            ->and(Str::isUuid($operation->operation_key))->toBeTrue()
            ->and($operation->payload_hash)->toBe(hash('sha256', json_encode([
                'payment' => $payment->id, 'bill' => $bill->id, 'amount' => $available[$payment->id],
            ], JSON_THROW_ON_ERROR)));
        if (isset($existingIds[$payment->id])) {
            expect($allocation->id)->toBe($existingIds[$payment->id]);
        }
    }
})->with([1, 10, 100, 105, 205]);

it('settles older unpaid bills before a new monthly bill', function () {
    $old = ($this->record)('2026-09-01', '110.0000');
    $before = ($this->charges)($old);
    ($this->payment)('500.00');
    expect($old->paymentAllocations()->count())->toBe(0);
    $new = ($this->record)('2026-10-01', '118.0000');
    expect(($this->charges)($old))->toBe($before)
        ->and($old->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and($old->paymentAllocations()->sole()->amount)->toBe('500.00')
        ->and($new->paymentAllocations()->count())->toBe(0)
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('1300.00');
    ($this->assertAutomaticOperations)($old, 1);
});

it('keeps credit adjustments distinct from unallocated payment credit', function () {
    $adjustment = app(AccountAdjustmentService::class)->record(
        customer: $this->customer, type: 'CREDIT_ADJUSTMENT', amount: '1500.00',
        adjustmentDate: Carbon::parse('2026-09-01'), createdBy: $this->admin, reason: 'Account correction, not a receipt',
    );
    $before = $adjustment->fresh()->getAttributes();
    $bill = ($this->record)('2026-09-01', '108.0000');
    expect($bill->status)->toBe('UNPAID')
        ->and(app(PaymentService::class)->applyAvailableCredit($bill))->toBe('0.00')
        ->and(($this->credit)())->toBe('0.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe('-700.00')
        ->and($adjustment->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('payments', 0);
    $this->assertDatabaseCount('payment_allocations', 0);
    $this->assertDatabaseCount('payment_allocation_operations', 0);
});

it('rolls back reading bill allocations ledger and balances when failure occurs after applying credit', function () {
    $payment = ($this->payment)('500.00');
    $before = $payment->fresh()->getAttributes();
    $balance = app(AccountService::class)->accountBalance($this->customer);
    $real = new PaymentService;
    $allocated = false;
    $this->partialMock(PaymentService::class, function ($mock) use ($real, &$allocated): void {
        $mock->shouldReceive('applyAvailableCredit')->once()->andReturnUsing(function (Bill $bill) use ($real, &$allocated): string {
            expect(DB::transactionLevel())->toBeGreaterThan(1)
                ->and($real->applyAvailableCredit($bill))->toBe('500.00')
                ->and($bill->paymentAllocations()->sole()->amount)->toBe('500.00')
                ->and($bill->fresh()->status)->toBe('PARTIALLY_PAID');
            ($this->assertAutomaticOperations)($bill, 1);
            $allocated = true;
            throw new RuntimeException('Failure after automatic allocation');
        });
    });

    expect(fn () => ($this->record)('2026-09-01', '108.0000'))
        ->toThrow(RuntimeException::class, 'Failure after automatic allocation');
    expect($allocated)->toBeTrue()->and($payment->fresh()->getAttributes())->toBe($before)
        ->and(($this->credit)())->toBe('500.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance);
    $this->assertDatabaseCount('meter_readings', 0);
    $this->assertDatabaseCount('bills', 0);
    $this->assertDatabaseCount('payment_allocations', 0);
    $this->assertDatabaseCount('payment_allocation_operations', 0);
});

it('shows applied credit and the remaining balance in the monthly reading success message', function (string $credit, string $outstanding) {
    ($this->payment)($credit);
    $this->actingAs($this->admin);
    $ui = Livewire::test('meter-readings.record-reading')
        ->call('selectConnection', $this->connection->id)
        ->set('billingPeriod', '2026-09-01')->set('readingDate', '2026-09-03')
        ->set('currentReading', '108.0000')->call('recordReading')->assertHasNoErrors();
    $message = $ui->get('successMessage');
    expect($message)->toBeString()->and(strtolower($message))->toContain('credit')
        ->and($message)->toContain('800.00', $credit, $outstanding);
    $ui->assertSee($message);
    $bill = Bill::sole();
    expect(app(PaymentService::class)->outstanding($bill))->toBe($outstanding)
        ->and($bill->fresh()->status)->toBe($outstanding === '0.00' ? 'PAID' : 'PARTIALLY_PAID');
    ($this->assertAutomaticOperations)($bill, 1);
})->with([['500.00', '300.00'], ['800.00', '0.00']]);
