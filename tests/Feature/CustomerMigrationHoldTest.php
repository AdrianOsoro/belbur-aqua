<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\ServiceFee;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use App\Services\BillingService;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Services\ServiceFeeService;
use App\Support\CustomerMigrationHold;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function customerMigrationHoldCapture(callable $operation): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $result = $operation();

        return [$result, DB::getQueryLog()];
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

function customerMigrationHoldWrites(array $queries): array
{
    return array_values(array_filter($queries, fn ($query) => preg_match('/^\s*(insert|update|delete)\b/i', $query['query'])));
}

function customerMigrationHoldReject(callable $operation): array
{
    [$exception, $queries] = customerMigrationHoldCapture(function () use ($operation) {
        try {
            $operation();
        } catch (ValidationException $exception) {
            return $exception;
        }

        throw new RuntimeException('Expected the customer migration hold to reject the command.');
    });
    expect($exception->errors())->toBe([
        'customer' => ['This customer is on migration hold. Customer-specific service and financial operations are unavailable. Migration holds cannot be released here.'],
    ])->and(customerMigrationHoldWrites($queries))->toBe([]);

    return $queries;
}

function customerMigrationHoldFinancialState(): array
{
    $state = [];
    foreach ([
        'bills', 'bill_revisions', 'payments', 'payment_allocations', 'payment_allocation_operations',
        'payment_allocation_adjustments', 'account_adjustments', 'reconnection_requests',
        'reconnection_approvals', 'service_fees', 'service_fee_payments',
    ] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $state;
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-19 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::factory()->create(['customer_number' => null, 'name' => 'Synthetic migration hold customer'])->fresh();
    $this->connection = Connection::factory()->create([
        'connection_number' => null, 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01',
    ]);
    $meter = Meter::create(['meter_number' => 'HOLD-'.Str::uuid(), 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $tariff = TariffSchedule::create([
        'name' => 'Synthetic hold tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create(['min_consumption' => '0.0000', 'max_consumption' => null, 'rate_per_m3' => '10.00']);
    $this->reading = MeterReading::create([
        'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-09-01',
        'reading_date' => '2026-09-02', 'reading_value' => '110.0000', 'reading_purpose' => 'BILLING',
        'recorded_by' => $this->admin->id,
    ]);
    $this->bill = app(BillingService::class)->createBill($this->reading, '100.0000');

    // Persist true through a different instance so every command receives stale clear input.
    $this->placeHold = fn () => $this->customer->fresh()->forceFill(['migration_hold' => true])->save();
    $this->commandFor = function (string $entry): Closure {
        $request = $adjustment = $fee = $payment = null;
        $reading = $this->reading;
        $key = (string) Str::uuid();
        if (in_array($entry, ['request', 'approve', 'confirm', 'allocateReconnection', 'receiptReconnection', 'operationalReading'], true)) {
            $this->connection->update(['status' => 'DISCONNECTED']);
        }
        if (in_array($entry, ['approve', 'confirm', 'allocateReconnection', 'receiptReconnection'], true)) {
            $request = app(ReconnectionService::class)->request($this->connection, $this->admin);
            if ($entry === 'confirm') {
                app(ReconnectionService::class)->approve($request, $this->admin, true, true, 'Synthetic financial exceptions');
            }
        }
        if ($entry === 'receiptAdjustment') {
            $adjustment = AccountAdjustment::create([
                'customer_id' => $this->customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '50.00',
                'adjustment_date' => today(), 'reason' => 'Synthetic charge', 'created_by' => $this->admin->id,
            ]);
        }
        if ($entry === 'recordPayment') {
            $fee = ServiceFee::create([
                'connection_id' => $this->connection->id, 'standard_fee' => '50.00', 'piping_fee' => '0.00',
                'assessed_at' => today(), 'created_by' => $this->admin->id,
            ]);
        }
        if (in_array($entry, ['applyAvailableCredit', 'applyCustomerCredit', 'allocate', 'allocateReconnection'], true)) {
            $payment = Payment::create([
                'payment_number' => 'PAY-'.Str::uuid(), 'customer_id' => $this->customer->id,
                'connection_id' => $this->connection->id, 'amount' => '500.00', 'method' => 'CASH',
                'paid_at' => now(), 'recorded_by' => $this->admin->id,
            ]);
        }
        if (in_array($entry, ['createBill', 'correctMonitoring'], true)) {
            $reading = MeterReading::create([
                'meter_installation_id' => $this->installation->id, 'billing_period' => '2026-10-01',
                'reading_date' => '2026-10-12', 'reading_value' => '120.0000',
                'reading_purpose' => $entry === 'correctMonitoring' ? 'MONITORING' : 'BILLING',
                'recorded_by' => $this->admin->id,
            ]);
        }

        return match ($entry) {
            'createConnectionWithMeter' => fn () => app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter(
                $this->customer->id,
                ['connectedAt' => '2026-10-19', 'zone' => null, 'address' => null, 'meterNumber' => 'HOLD-NEW', 'initialReading' => '0.0000'],
                $this->admin->id,
            ),
            'billingReading', 'monitoringReading', 'operationalReading' => fn () => app(ReadingService::class)->record(
                $this->installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-12'), '120.0000', $this->admin,
                notes: 'Synthetic reading', readingPurpose: $entry === 'billingReading' ? 'BILLING' : 'MONITORING',
                operationalContext: $entry === 'operationalReading' ? 'INVESTIGATION' : null,
            ),
            'createBill' => fn () => app(BillingService::class)->createBill($reading, '110.0000'),
            'correctBilling', 'correctMonitoring' => fn () => app(MeterReadingCorrectionService::class)->correct(
                $reading, $entry === 'correctBilling' ? '108.0000' : '118.0000', $this->admin, 'Synthetic correction',
            ),
            'replaceMeter' => fn () => app(MeterService::class)->replaceMeter(
                $this->connection, $this->installation, '110.0000', 'HOLD-REPLACEMENT', '0.0000', today(), $this->admin, 'Synthetic replacement',
            ),
            'receipt', 'receiptBill', 'receiptReconnection', 'receiptAdjustment' => fn () => app(PaymentService::class)->recordAndAllocate(
                $this->customer, $entry === 'receiptBill' ? $this->bill : null, '10.00', 'CASH', Carbon::parse('2026-10-19'), $this->admin,
                operationKey: $key, reconnectionRequest: $request, allocationReason: 'Synthetic target', accountAdjustment: $adjustment,
            ),
            'applyCustomerCredit' => fn () => app(PaymentService::class)->applyCustomerCredit($this->customer),
            'applyAvailableCredit' => fn () => app(PaymentService::class)->applyAvailableCredit($this->bill),
            'allocate' => fn () => app(PaymentService::class)->allocate($payment, $this->bill, '10.00', $key, $this->admin, 'Synthetic allocation'),
            'allocateReconnection' => fn () => app(PaymentService::class)->allocateReconnection($payment, $request, '10.00', $this->admin, 'Synthetic allocation', $key),
            'openingAdjustment', 'debitAdjustment', 'creditAdjustment' => fn () => app(AccountAdjustmentService::class)->record(
                $this->customer, match ($entry) {
                    'openingAdjustment' => 'OPENING_BALANCE',
                    'debitAdjustment' => 'DEBIT_ADJUSTMENT',
                    'creditAdjustment' => 'CREDIT_ADJUSTMENT',
                }, '10.00', today(), $this->admin, 'Synthetic adjustment', operationKey: $key,
            ),
            'createServiceFee' => fn () => app(ServiceFeeService::class)->create($this->connection, '50.00', '0.00', today(), $this->admin),
            'recordPayment' => fn () => app(ServiceFeeService::class)->recordPayment($fee, '10.00', today(), 'CASH', $this->admin, operationKey: $key),
            'request' => fn () => app(ReconnectionService::class)->request($this->connection, $this->admin, 'Synthetic request', operationKey: $key),
            'approve' => fn () => app(ReconnectionService::class)->approve($request, $this->admin, true, true, 'Synthetic financial exceptions'),
            'confirm' => fn () => app(ReconnectionService::class)->confirm($request, today(), $this->admin),
        };
    };
});

dataset('migration hold domain commands', [
    'new service with meter' => ['createConnectionWithMeter', 1],
    'billing reading' => ['billingReading', 4],
    'monitoring reading' => ['monitoringReading', 1],
    'administrator non-active operational monitoring' => ['operationalReading', 1],
    'direct billing' => ['createBill', 3],
    'billing correction' => ['correctBilling', 1],
    'monitoring correction' => ['correctMonitoring', 1],
    'meter replacement' => ['replaceMeter', 1],
    'unassigned receipt' => ['receipt', 2],
    'bill-targeted receipt' => ['receiptBill', 2],
    'reconnection-targeted receipt' => ['receiptReconnection', 2],
    'adjustment-targeted receipt' => ['receiptAdjustment', 2],
    'customer-wide credit' => ['applyCustomerCredit', 1],
    'bill credit trusted API' => ['applyAvailableCredit', 2],
    'bill allocation trusted API' => ['allocate', 1],
    'reconnection allocation trusted API' => ['allocateReconnection', 2],
    'opening balance' => ['openingAdjustment', 2],
    'debit adjustment' => ['debitAdjustment', 2],
    'credit adjustment' => ['creditAdjustment', 1],
    'service fee assessment' => ['createServiceFee', 1],
    'service fee payment' => ['recordPayment', 1],
    'reconnection assessment' => ['request', 2],
    'reconnection approval' => ['approve', 1],
    'reconnection confirmation' => ['confirm', 1],
]);

it('rejects held domain commands using the fresh locked customer without writes', function (string $entry, int $nativeCustomerReads) {
    $command = ($this->commandFor)($entry);
    ($this->placeHold)();
    expect($this->customer->migration_hold)->toBeFalse();
    $queries = customerMigrationHoldReject($command);
    $customers = array_values(array_filter($queries, fn ($query) => str_contains($query['query'], 'from "customers"')));
    expect($customers)->toHaveCount(1)
        ->and(strtolower($customers[0]['query']))->toContain('for update')
        ->and($this->customer->fresh()->migration_hold)->toBeTrue();
})->with('migration hold domain commands');

it('keeps native commands available with the existing customer query counts', function (string $entry, int $customerReads) {
    $command = ($this->commandFor)($entry);
    expect($this->customer->migration_hold)->toBeFalse();
    [, $queries] = customerMigrationHoldCapture($command);
    $customers = array_values(array_filter($queries, fn ($query) => str_contains($query['query'], 'from "customers"')));
    expect($customers)->toHaveCount($customerReads);
    foreach ($customers as $query) {
        expect(strtolower($query['query']))->toContain('for update');
    }
    expect($this->customer->fresh()->migration_hold)->toBeFalse();
})->with('migration hold domain commands');

it('makes the locked-model guard query free for both clear and held customers', function (bool $held) {
    $customer = Customer::factory()->create(['customer_number' => null, 'migration_hold' => $held]);
    DB::transaction(function () use ($customer, $held) {
        $locked = Customer::query()->lockForUpdate()->findOrFail($customer->id);
        if ($held) {
            $queries = customerMigrationHoldReject(fn () => CustomerMigrationHold::assertClear($locked));
        } else {
            [, $queries] = customerMigrationHoldCapture(fn () => CustomerMigrationHold::assertClear($locked));
        }
        expect($queries)->toBe([]);
    });
})->with([false, true]);

it('rejects side-effect command replays after the source customer is put on hold', function (string $entry) {
    $command = ($this->commandFor)($entry);
    $command();
    ($this->placeHold)();
    $before = customerMigrationHoldFinancialState();
    customerMigrationHoldReject($command);
    expect(customerMigrationHoldFinancialState())->toBe($before)
        ->and($this->customer->fresh()->migration_hold)->toBeTrue();
})->with(['allocate', 'allocateReconnection', 'openingAdjustment', 'debitAdjustment', 'creditAdjustment', 'request', 'approve', 'confirm']);

it('rejects resuming an existing open reconnection request on hold', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    app(ReconnectionService::class)->request($this->connection, $this->admin);
    ($this->placeHold)();
    customerMigrationHoldReject(fn () => app(ReconnectionService::class)->request($this->connection, $this->admin));
});

it('rejects a confirmed request replay on hold even while its connection is active', function () {
    $command = ($this->commandFor)('request');
    $request = $command();
    $service = app(ReconnectionService::class);
    $service->approve($request, $this->admin, true, true, 'Synthetic financial exceptions');
    $service->confirm($request, today(), $this->admin);
    ($this->placeHold)();
    customerMigrationHoldReject($command);
    expect($this->connection->fresh()->status)->toBe('ACTIVE');
});

it('preserves exact read-only receipt replay on hold without redistributing credit', function (string $entry) {
    $command = ($this->commandFor)($entry);
    $original = $command()->fresh();
    ($this->placeHold)();
    // New, unspent synthetic credit must not make a receipt lookup run FIFO again.
    Payment::create([
        'payment_number' => 'HOLD-UNSPENT', 'customer_id' => $this->customer->id,
        'amount' => '25.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    $before = customerMigrationHoldFinancialState();
    [$replay, $queries] = customerMigrationHoldCapture($command);
    expect($replay->id)->toBe($original->id)
        ->and($replay->getAttributes())->toBe($original->getAttributes())
        ->and(customerMigrationHoldWrites($queries))->toBe([])
        ->and(customerMigrationHoldFinancialState())->toBe($before)
        ->and($this->customer->fresh()->migration_hold)->toBeTrue();
})->with(['receipt', 'receiptBill', 'receiptReconnection', 'receiptAdjustment', 'recordPayment']);

it('uses the persisted held payment source rather than spoofed clear ownership', function (string $target) {
    $other = Customer::factory()->create(['customer_number' => null]);
    $payment = Payment::create([
        'payment_number' => 'HOLD-SOURCE', 'customer_id' => $this->customer->id,
        'amount' => '500.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    $this->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($this->connection, $this->admin);
    ($this->placeHold)();
    $payment->customer_id = $other->id;
    $payment->setRelation('customer', $other);
    $command = $target === 'bill'
        ? fn () => app(PaymentService::class)->allocate($payment, $this->bill, '10.00', actor: $this->admin)
        : fn () => app(PaymentService::class)->allocateReconnection($payment, $request, '10.00', $this->admin);
    customerMigrationHoldReject($command);
})->with(['bill', 'reconnection']);

it('reacquires and checks the held source after rollback before resolving a command replay', function (string $entry) {
    $command = ($this->commandFor)($entry);
    $before = customerMigrationHoldFinancialState();
    $injected = false;
    $heldAfterRollback = false;
    $table = $entry === 'creditAdjustment' ? 'account_adjustments' : 'payment_allocation_operations';
    DB::listen(function (QueryExecuted $query) use ($table, &$injected) {
        if (! $injected && str_starts_with($query->sql, 'insert into "'.$table.'"')) {
            $injected = true;
            throw new UniqueConstraintViolationException('pgsql', $query->sql, $query->bindings, new Exception('Synthetic global-key race'));
        }
    });
    Event::listen(TransactionRolledBack::class, function () use (&$injected, &$heldAfterRollback) {
        if ($injected && ! $heldAfterRollback) {
            $heldAfterRollback = true;
            ($this->placeHold)();
        }
    });
    expect($command)->toThrow(ValidationException::class, 'This customer is on migration hold.');
    expect($injected)->toBeTrue()->and($heldAfterRollback)->toBeTrue()
        ->and(customerMigrationHoldFinancialState())->toBe($before)
        ->and($this->customer->fresh()->migration_hold)->toBeTrue();
})->with(['allocate', 'allocateReconnection', 'creditAdjustment']);

it('permits contact and status editing without releasing a hold or restoring disconnected service', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    Connection::factory()->create(['connection_number' => null, 'customer_id' => $this->customer->id, 'status' => 'DISCONNECTED']);
    ($this->placeHold)();
    $service = app(CustomerConnectionLifecycleService::class);
    $saved = $service->saveCustomer($this->customer->id, ['name' => 'Updated contact', 'phone' => '0700000000', 'status' => 'INACTIVE']);
    expect($saved->fresh()->migration_hold)->toBeTrue()->and($saved->status)->toBe('INACTIVE');
    $saved = $service->saveCustomer($this->customer->id, ['name' => 'Updated contact', 'phone' => null, 'status' => 'ACTIVE']);
    expect($saved->fresh()->migration_hold)->toBeTrue()->and($saved->status)->toBe('ACTIVE')
        ->and($saved->connections()->where('status', 'ACTIVE')->exists())->toBeFalse();
    customerMigrationHoldReject(fn () => $service->createConnectionWithMeter(
        $saved->id, ['connectedAt' => '2026-10-19', 'zone' => null, 'address' => null, 'meterNumber' => 'HELD-STILL', 'initialReading' => '0'], $this->admin->id,
    ));
});

it('keeps the existing active-connection restriction on held customer deactivation', function () {
    ($this->placeHold)();
    expect(fn () => app(CustomerConnectionLifecycleService::class)->saveCustomer($this->customer->id, ['status' => 'INACTIVE']))
        ->toThrow(ValidationException::class, 'still has an active water connection');
    expect($this->customer->fresh()->status)->toBe('ACTIVE')
        ->and($this->customer->fresh()->migration_hold)->toBeTrue();
});

it('allows genuine nonfinancial disconnection of a held inactive account and its read-only replay', function () {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'INACTIVE']);
    $connection = Connection::factory()->create([
        'connection_number' => null, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01',
    ]);
    $customer->forceFill(['migration_hold' => true])->save();
    $before = customerMigrationHoldFinancialState();
    $key = (string) Str::uuid();
    $disconnect = fn () => app(ConnectionStatusService::class)->disconnect(
        $connection, today(), 'Synthetic safety disconnection', $this->admin, operationKey: $key,
    );
    $event = $disconnect();
    [$replay, $queries] = customerMigrationHoldCapture($disconnect);
    expect($replay->id)->toBe($event->id)->and($event->reconnection_fee)->toBeNull()
        ->and($connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($customer->fresh()->status)->toBe('INACTIVE')->and($customer->fresh()->migration_hold)->toBeTrue()
        ->and(customerMigrationHoldWrites($queries))->toBe([])
        ->and(customerMigrationHoldFinancialState())->toBe($before);
});

it('retains disconnection chronology and authorization on held inactive accounts', function (string $violation) {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'INACTIVE']);
    $connection = Connection::factory()->create([
        'connection_number' => null, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-10-10',
    ]);
    $customer->forceFill(['migration_hold' => true])->save();
    if ($violation === 'actor') {
        $this->admin->update(['active' => false]);
    }
    $date = $violation === 'chronology' ? Carbon::parse('2026-10-09') : today();
    [, $queries] = customerMigrationHoldCapture(function () use ($connection, $date) {
        expect(fn () => app(ConnectionStatusService::class)->disconnect($connection, $date, 'Synthetic safety disconnection', $this->admin))
            ->toThrow(ValidationException::class);
    });
    expect(customerMigrationHoldWrites($queries))->toBe([])->and($connection->fresh()->status)->toBe('ACTIVE')
        ->and($customer->fresh()->migration_hold)->toBeTrue();
})->with(['actor', 'chronology']);

it('limits the held receipt exception to an exact existing payload and key', function (string $kind) {
    $key = (string) Str::uuid();
    if ($kind === 'serviceFee') {
        $fee = app(ServiceFeeService::class)->create($this->connection, '50.00', '0.00', today(), $this->admin);
        $record = fn (string $amount, string $operationKey) => app(ServiceFeeService::class)->recordPayment($fee, $amount, today(), 'CASH', $this->admin, operationKey: $operationKey);
    } else {
        $record = fn (string $amount, string $operationKey) => app(PaymentService::class)->recordAndAllocate($this->customer, null, $amount, 'CASH', today(), $this->admin, operationKey: $operationKey);
    }
    $record('10.00', $key);
    ($this->placeHold)();
    $before = customerMigrationHoldFinancialState();
    [, $queries] = customerMigrationHoldCapture(function () use ($record, $key, $kind) {
        expect(fn () => $record('11.00', $key))->toThrow($kind === 'serviceFee' ? ValidationException::class : RuntimeException::class);
    });
    expect(customerMigrationHoldWrites($queries))->toBe([]);
    customerMigrationHoldReject(fn () => $record('10.00', (string) Str::uuid()));
    expect(customerMigrationHoldFinancialState())->toBe($before);
})->with(['payment', 'serviceFee']);

it('blocks global financial writes on held accounts regardless of their connection mix', function (array $statuses) {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'ACTIVE']);
    foreach ($statuses as $status) {
        Connection::factory()->create(['connection_number' => null, 'customer_id' => $customer->id, 'status' => $status]);
    }
    $customer->forceFill(['migration_hold' => true])->save();
    customerMigrationHoldReject(fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '10.00', 'CASH', today(), $this->admin));
    customerMigrationHoldReject(fn () => app(PaymentService::class)->applyCustomerCredit($customer));
    expect($customer->fresh()->status)->toBe('ACTIVE')->and($customer->fresh()->migration_hold)->toBeTrue();
})->with([
    'no connections' => [[]],
    'multiple disconnected connections' => [['DISCONNECTED', 'DISCONNECTED']],
    'mixed service states' => [['ACTIVE', 'DISCONNECTED']],
]);

it('does not confuse a native disconnected account with an inactive or held account', function () {
    $customer = Customer::factory()->create(['customer_number' => null, 'status' => 'ACTIVE'])->fresh();
    Connection::factory()->create(['connection_number' => null, 'customer_id' => $customer->id, 'status' => 'DISCONNECTED']);
    Connection::factory()->create(['connection_number' => null, 'customer_id' => $customer->id, 'status' => 'DISCONNECTED']);
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '10.00', 'CASH', today(), $this->admin);
    expect($payment->connection_id)->toBeNull()->and($payment->amount)->toBe('10.00')
        ->and($customer->fresh()->status)->toBe('ACTIVE')->and($customer->fresh()->migration_hold)->toBeFalse();
});

it('keeps deprecated direct reconnection rejected while held', function () {
    ($this->placeHold)();
    [, $queries] = customerMigrationHoldCapture(function () {
        expect(fn () => app(ConnectionStatusService::class)->reconnect($this->connection, today(), '0.00', $this->admin))
            ->toThrow(ValidationException::class, 'direct reconnection is no longer allowed');
    });
    expect(customerMigrationHoldWrites($queries))->toBe([])->and($this->customer->fresh()->migration_hold)->toBeTrue();
});
