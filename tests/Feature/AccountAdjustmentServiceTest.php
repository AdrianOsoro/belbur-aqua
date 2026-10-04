<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\User;
use App\Services\AccountAdjustmentService;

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
        RuntimeException::class,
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
        RuntimeException::class,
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
        RuntimeException::class,
        'Adjustment amount must be greater than zero.'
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
        RuntimeException::class,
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
        RuntimeException::class,
        'The connection does not belong to this customer.'
    );

    $this->assertDatabaseMissing(
        'account_adjustments',
        [
            'customer_id' =>
                $this->customer->id,

            'connection_id' =>
                $otherConnection->id,
        ]
    );
});