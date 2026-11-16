<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Services\AccountAdjustmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;

beforeEach(function () {
    $this->service = app(
        AccountAdjustmentService::class
    );

    $this->customer = Customer::create([
        'customer_number' => 'TEST-CUST-001',
        'name' => 'Test Customer',
        'phone' => '0700000000',
        'status' => 'ACTIVE',
    ]);

    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
    ]);
});

it('records an opening balance', function () {
    $adjustment = $this->service->record(
        customer: $this->customer,
        type: 'OPENING_BALANCE',
        amount: '1500.00',
        adjustmentDate: now(),
        createdBy: $this->admin,
        reason: 'Opening balance migration',
        reference: 'OPENING-001',
    );

    expect($adjustment->type)
        ->toBe('OPENING_BALANCE');

    expect((float) $adjustment->amount)
        ->toBe(1500.0);

    expect($adjustment->customer_id)
        ->toBe($this->customer->id);

    expect($adjustment->created_by)
        ->toBe($this->admin->id);

    expect($adjustment->reason)
        ->toBe('Opening balance migration');

    expect($adjustment->reference)
        ->toBe('OPENING-001');

    $this->assertDatabaseHas(
        'account_adjustments',
        [
            'id' => $adjustment->id,
            'customer_id' => $this->customer->id,
            'type' => 'OPENING_BALANCE',
            'reference' => 'OPENING-001',
        ]
    );
});

it('records a debit adjustment', function () {
    $adjustment = $this->service->record(
        customer: $this->customer,
        type: 'DEBIT_ADJUSTMENT',
        amount: '500.00',
        adjustmentDate: now(),
        createdBy: $this->admin,
        reason: 'Additional amount owed',
        reference: 'DEBIT-001',
    );

    expect($adjustment->type)
        ->toBe('DEBIT_ADJUSTMENT');

    expect((float) $adjustment->amount)
        ->toBe(500.0);

    expect($adjustment->customer_id)
        ->toBe($this->customer->id);

    $this->assertDatabaseHas(
        'account_adjustments',
        [
            'id' => $adjustment->id,
            'customer_id' => $this->customer->id,
            'type' => 'DEBIT_ADJUSTMENT',
            'reference' => 'DEBIT-001',
        ]
    );
});

it('records a credit adjustment', function () {
    $adjustment = $this->service->record(
        customer: $this->customer,
        type: 'CREDIT_ADJUSTMENT',
        amount: '250.00',
        adjustmentDate: now(),
        createdBy: $this->admin,
        reason: 'Customer account correction',
        reference: 'CREDIT-001',
    );

    expect($adjustment->type)
        ->toBe('CREDIT_ADJUSTMENT');

    expect((float) $adjustment->amount)
        ->toBe(250.0);

    expect($adjustment->customer_id)
        ->toBe($this->customer->id);

    $this->assertDatabaseHas(
        'account_adjustments',
        [
            'id' => $adjustment->id,
            'customer_id' => $this->customer->id,
            'type' => 'CREDIT_ADJUSTMENT',
            'reference' => 'CREDIT-001',
        ]
    );
});

it('allows an adjustment without a connection', function () {
    $adjustment = $this->service->record(
        customer: $this->customer,
        type: 'DEBIT_ADJUSTMENT',
        amount: '300.00',
        adjustmentDate: now(),
        createdBy: $this->admin,
        reason: 'Customer-wide adjustment',
    );

    expect($adjustment->connection_id)
        ->toBeNull();

    $this->assertDatabaseHas(
        'account_adjustments',
        [
            'id' => $adjustment->id,
            'customer_id' => $this->customer->id,
            'connection_id' => null,
        ]
    );
});

it('allows an adjustment against the customers connection', function () {
    $connection = Connection::create([
        'connection_number' => 'TEST-CON-001',
        'customer_id' => $this->customer->id,
        'zone' => 'Test Zone',
        'status' => 'ACTIVE',
    ]);

    $adjustment = $this->service->record(
        customer: $this->customer,
        type: 'DEBIT_ADJUSTMENT',
        amount: '400.00',
        adjustmentDate: now(),
        createdBy: $this->admin,
        reason: 'Connection-specific adjustment',
        connection: $connection,
    );

    expect($adjustment->connection_id)
        ->toBe($connection->id);

    $this->assertDatabaseHas(
        'account_adjustments',
        [
            'id' => $adjustment->id,
            'customer_id' => $this->customer->id,
            'connection_id' => $connection->id,
        ]
    );
});

it('rejects an invalid adjustment type', function () {
    expect(
        fn () => $this->service->record(
            customer: $this->customer,
            type: 'INVALID_TYPE',
            amount: '500.00',
            adjustmentDate: now(),
            createdBy: $this->admin,
            reason: 'Invalid type test',
        )
    )->toThrow(
        ValidationException::class,
        'Invalid account adjustment type.'
    );

    $this->assertDatabaseCount(
        'account_adjustments',
        0
    );
});

it('rejects a zero amount', function () {
    expect(
        fn () => $this->service->record(
            customer: $this->customer,
            type: 'DEBIT_ADJUSTMENT',
            amount: '0.00',
            adjustmentDate: now(),
            createdBy: $this->admin,
            reason: 'Zero amount test',
        )
    )->toThrow(
        ValidationException::class,
        'Adjustment amount must be greater than zero.'
    );

    $this->assertDatabaseCount(
        'account_adjustments',
        0
    );
});

it('rejects a negative amount', function () {
    expect(
        fn () => $this->service->record(
            customer: $this->customer,
            type: 'DEBIT_ADJUSTMENT',
            amount: '-100.00',
            adjustmentDate: now(),
            createdBy: $this->admin,
            reason: 'Negative amount test',
        )
    )->toThrow(
        ValidationException::class,
        'Enter a valid adjustment amount'
    );

    $this->assertDatabaseCount(
        'account_adjustments',
        0
    );
});

it('rejects a blank reason', function () {
    expect(
        fn () => $this->service->record(
            customer: $this->customer,
            type: 'DEBIT_ADJUSTMENT',
            amount: '100.00',
            adjustmentDate: now(),
            createdBy: $this->admin,
            reason: '   ',
        )
    )->toThrow(
        ValidationException::class,
        'An adjustment reason is required.'
    );

    $this->assertDatabaseCount(
        'account_adjustments',
        0
    );
});

it('rejects a connection belonging to another customer', function () {
    $otherCustomer = Customer::create([
        'customer_number' => 'TEST-CUST-002',
        'name' => 'Other Customer',
        'phone' => '0700000002',
        'status' => 'ACTIVE',
    ]);

    $otherConnection = Connection::create([
        'connection_number' => 'TEST-CON-002',
        'customer_id' => $otherCustomer->id,
        'zone' => 'Other Test Zone',
        'status' => 'ACTIVE',
    ]);

    expect(
        fn () => $this->service->record(
            customer: $this->customer,
            type: 'DEBIT_ADJUSTMENT',
            amount: '500.00',
            adjustmentDate: now(),
            createdBy: $this->admin,
            reason: 'Connection ownership test',
            connection: $otherConnection,
        )
    )->toThrow(
        ValidationException::class,
        'The connection does not belong to this customer.'
    );

    $this->assertDatabaseMissing(
        'account_adjustments',
        [
            'customer_id' => $this->customer->id,

            'connection_id' => $otherConnection->id,
        ]
    );
});

it('retries normalized adjustments and rejects conflicting operation payloads', function () {
    $date = now();
    $record = fn (string $amount, string $reason = 'Reason', string $key = 'adjustment-retry') => $this->service->record(
        $this->customer, 'CREDIT_ADJUSTMENT', $amount, $date, $this->admin, $reason,
        reference: 'LEGACY', operationKey: $key,
    );
    $first = $record('0.300', ' Reason ');
    expect($first->amount)->toBe('0.30')
        ->and($record('0.30')->id)->toBe($first->id);
    expect(fn () => $record('0.31'))->toThrow(ValidationException::class, 'already used for a different request');
    expect(fn () => $record('0.30', 'Changed'))->toThrow(ValidationException::class, 'already used for a different request');
    expect(AccountAdjustment::count())->toBe(1);
    $record('0.30', key: 'another-adjustment');
    expect(AccountAdjustment::count())->toBe(2);
});

it('uses fresh connection ownership and does not consume the key after failure', function () {
    $other = Customer::create(['customer_number' => 'OTHER-ADJ', 'name' => 'Other', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'STALE-ADJ', 'customer_id' => $other->id, 'status' => 'ACTIVE']);
    $connection->customer_id = $this->customer->id;
    $date = now();
    $record = fn () => $this->service->record($this->customer, 'DEBIT_ADJUSTMENT', '0.30', $date, $this->admin, 'Reason', $connection, operationKey: 'rollback-adjustment');
    expect($record)->toThrow(ValidationException::class, 'does not belong');
    expect(AccountAdjustment::count())->toBe(0);
    Connection::whereKey($connection->id)->update(['customer_id' => $this->customer->id]);
    expect($record()->operation_key)->toBe('rollback-adjustment');
});

it('locks the adjustment customer before its connection', function () {
    $connection = Connection::create(['connection_number' => 'LOCK-ADJ', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });
    $this->service->record($this->customer, 'DEBIT_ADJUSTMENT', '0.30', now(), $this->admin, 'Reason', $connection);
    expect($locks[0])->toContain('"customers"')->and($locks[1])->toContain('"connections"');
});

it('validates adjustment decimal ranges and operation keys', function (string $amount, ?string $key) {
    expect(fn () => $this->service->record($this->customer, 'DEBIT_ADJUSTMENT', $amount, now(), $this->admin, 'Reason', operationKey: $key))
        ->toThrow(ValidationException::class);
    expect(AccountAdjustment::count())->toBe(0);
})->with([['0.004', null], ['1e2', null], ['10000000000', null], ['1', ''], ['1', str_repeat('a', 101)]]);

it('keeps the adjustment UI key after failure and rotates it after success', function () {
    $this->actingAs($this->admin);
    $ui = Livewire\Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id]);
    $key = $ui->get('operationKey');
    expect(Str::isUuid($key))->toBeTrue();
    // A refused amount never opens the confirmation; a valid one does, and nothing is written until save().
    $ui->set('amount', '0')->set('reason', 'Reason')->call('review')
        ->assertHasErrors('amount')->assertNotDispatched('modal-show')->assertSet('operationKey', $key);
    $ui->set('amount', '0.30')->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-adjustment')
        ->assertSet('operationKey', $key);
    $ui->call('save')->assertHasNoErrors();
    expect($ui->get('operationKey'))->not->toBe($key);
    expect(AccountAdjustment::where('operation_key', $key)->count())->toBe(1);
});

it('fingerprints every adjustment input', function (string $field) {
    $arguments = [
        'customer' => $this->customer, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '0.30',
        'adjustmentDate' => now(), 'createdBy' => $this->admin, 'reason' => 'Reason',
        'connection' => null, 'reference' => 'REF', 'operationKey' => 'payload-adjustment',
    ];
    $this->service->record(...$arguments);
    $arguments[$field] = match ($field) {
        'customer' => Customer::create(['customer_number' => 'ADJ-PAYLOAD-CUSTOMER', 'name' => 'Other', 'status' => 'ACTIVE']),
        'connection' => Connection::create(['connection_number' => 'ADJ-PAYLOAD-CONNECTION', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']),
        'createdBy' => User::factory()->create(['role' => 'ADMIN', 'active' => true]),
        'adjustmentDate' => $arguments['adjustmentDate']->copy()->subDay(), // (a different date that is not in the future)
        'type' => 'CREDIT_ADJUSTMENT',
        'reference' => 'OTHER-REF',
    };
    expect(fn () => $this->service->record(...$arguments))->toThrow(ValidationException::class, 'already used for a different request');
    expect(AccountAdjustment::count())->toBe(1);
})->with(['customer', 'connection', 'createdBy', 'adjustmentDate', 'type', 'reference']);

it('does not consume an adjustment key when the write is rejected', function () {
    $missingActor = new User;
    $missingActor->id = 999999999;
    $date = now();
    expect(fn () => $this->service->record($this->customer, 'DEBIT_ADJUSTMENT', '0.30', $date, $missingActor, 'Reason', operationKey: 'failed-adjustment'))
        ->toThrow(AuthorizationException::class);
    expect(AccountAdjustment::where('operation_key', 'failed-adjustment')->exists())->toBeFalse();
    expect($this->service->record($this->customer, 'DEBIT_ADJUSTMENT', '0.30', $date, $this->admin, 'Reason', operationKey: 'failed-adjustment')->operation_key)
        ->toBe('failed-adjustment');
});

it('hides adjustment database errors and retains the retry key', function () {
    $this->actingAs($this->admin);
    $this->mock(AccountAdjustmentService::class, function ($mock) {
        $mock->shouldReceive('record')->once()->andThrow(new QueryException(
            'pgsql', 'secret database query', [], new Exception('private database detail'),
        ));
    });
    $ui = Livewire\Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id]);
    $key = $ui->get('operationKey');
    $ui->set('amount', '0.30')->set('reason', 'Reason')->call('save')
        ->assertHasErrors('amount')->assertSee('Unable to record adjustment. Please try again.')
        ->assertDontSee('private database detail')->assertDontSee('secret database query')
        ->assertSet('operationKey', $key);
});

it('locks the adjustment UI operation key against browser changes', function () {
    $this->actingAs($this->admin);
    Livewire\Livewire::test('admin.billing.record-account-adjustment', ['customerId' => $this->customer->id])->set('operationKey', 'tampered');
})->throws(CannotUpdateLockedPropertyException::class);
