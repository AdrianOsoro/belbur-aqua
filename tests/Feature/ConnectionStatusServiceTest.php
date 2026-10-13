<?php

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\User;
use App\Services\ConnectionStatusService;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function createConnectionStatusTestUser(): User
{
    return User::factory()->create([
        'role' => 'ADMIN',
        'active' => true,
    ]);
}

function createConnectionStatusTestConnection(
    string $status = 'ACTIVE'
): Connection {
    $customer = Customer::create([
        'customer_number' => 'STATUS-CUST-001',
        'name' => 'Status Test Customer',
        'phone' => '0700000000',
        'status' => 'ACTIVE',
    ]);

    return Connection::create([
        'connection_number' => 'STATUS-CON-001',
        'customer_id' => $customer->id,
        'zone' => 'Belbur',
        'address' => 'Test Address',
        'connected_at' => '2026-01-01',
        'status' => $status,
    ]);
}

function confirmStatusTestReconnection(Connection $connection, Carbon $date, User $user, ?string $notes = null): ConnectionStatusEvent
{
    $service = app(ReconnectionService::class);
    $disconnectionId = $connection->statusEvents()
        ->where('event_type', 'DISCONNECTION')->orderByDesc('id')->value('id');
    $operationKey = (string) Str::uuid();
    $request = $service->request($connection, $user, expectedDisconnectionId: $disconnectionId, operationKey: $operationKey);
    expect($request->disconnection_event_id)->toBe($disconnectionId)
        ->and($request->operation_key)->toBe($operationKey);
    expect($service->request($connection, $user, expectedDisconnectionId: $disconnectionId, operationKey: $operationKey)->id)
        ->toBe($request->id);
    app(PaymentService::class)->recordAndAllocate(
        $connection->customer, null, '1000.00', 'CASH', $date, $user,
        reconnectionRequest: $request,
    );
    $fee = $request->fresh()->fee_amount;
    $eventCount = $connection->statusEvents()->count();
    $service->approve($request, $user);
    expect($connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($request->fresh()->fee_amount)->toBe($fee)
        ->and($connection->statusEvents()->count())->toBe($eventCount);

    return $service->confirm($request, $date, $user, $notes);
}

test('an active connection can be disconnected', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection();

    $service =
        app(ConnectionStatusService::class);

    $event = $service->disconnect(
        $connection,
        Carbon::parse('2026-10-04'),
        'Non-payment of bills',
        $user,
        'Reconnect after arrears are cleared.',
    );

    expect($event)
        ->toBeInstanceOf(ConnectionStatusEvent::class)
        ->and($event->event_type)
        ->toBe('DISCONNECTION')
        ->and($event->reason)
        ->toBe('Non-payment of bills')
        ->and($event->reconnection_fee)
        ->toBeNull();

    expect($connection->fresh()->status)
        ->toBe('DISCONNECTED');
});

test('disconnection creates a permanent history event', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection();

    $service =
        app(ConnectionStatusService::class);

    $service->disconnect(
        $connection,
        Carbon::parse('2026-10-04'),
        'Non-payment of bills',
        $user,
        'Customer has outstanding arrears.',
    );

    $this->assertDatabaseHas(
        'connection_status_events',
        [
            'connection_id' => $connection->id,
            'event_type' => 'DISCONNECTION',
            'reason' => 'Non-payment of bills',
            'created_by' => $user->id,
        ]
    );
});

test('a disconnected connection cannot be disconnected again', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection(
            'DISCONNECTED'
        );

    $service =
        app(ConnectionStatusService::class);

    expect(fn () => $service->disconnect(
        $connection,
        Carbon::parse('2026-10-04'),
        'Non-payment of bills',
        $user,
    ))->toThrow(ValidationException::class);

    expect(
        ConnectionStatusEvent::count()
    )->toBe(0);
});

test('a disconnection reason is required', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection();

    $service =
        app(ConnectionStatusService::class);

    expect(fn () => $service->disconnect(
        $connection,
        Carbon::parse('2026-10-04'),
        '   ',
        $user,
    ))->toThrow(ValidationException::class);

    expect($connection->fresh()->status)
        ->toBe('ACTIVE');

    expect(
        ConnectionStatusEvent::count()
    )->toBe(0);
});

test('a disconnected connection can be reconnected', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection(
            'DISCONNECTED'
        );

    $service =
        app(ConnectionStatusService::class);

    $event = confirmStatusTestReconnection(
        $connection,
        Carbon::parse('2026-10-05'),
        $user,
        'Customer cleared arrears.',
    );

    expect($event->event_type)
        ->toBe('RECONNECTION')
        ->and($event->reconnection_fee)
        ->toBe('1000.00');

    expect($connection->fresh()->status)
        ->toBe('ACTIVE');
});

test('reconnection creates a permanent history event', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection(
            'DISCONNECTED'
        );

    $service =
        app(ConnectionStatusService::class);

    confirmStatusTestReconnection(
        $connection,
        Carbon::parse('2026-10-05'),
        $user,
        'Reconnected by field team.',
    );

    $this->assertDatabaseHas(
        'connection_status_events',
        [
            'connection_id' => $connection->id,
            'event_type' => 'RECONNECTION',
            'reconnection_fee' => '1000.00',
            'created_by' => $user->id,
        ]
    );
});

test('an active connection cannot be reconnected', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection();

    $service =
        app(ConnectionStatusService::class);

    expect(fn () => $service->reconnect(
        $connection,
        Carbon::parse('2026-10-05'),
        '1000.00',
        $user,
    ))->toThrow(ValidationException::class);

    expect($connection->fresh()->status)
        ->toBe('ACTIVE');

    expect(
        ConnectionStatusEvent::count()
    )->toBe(0);
});

test('a negative reconnection fee is rejected', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection(
            'DISCONNECTED'
        );

    $service =
        app(ConnectionStatusService::class);

    expect(fn () => $service->reconnect(
        $connection,
        Carbon::parse('2026-10-05'),
        '-1.00',
        $user,
    ))->toThrow(ValidationException::class);

    expect($connection->fresh()->status)
        ->toBe('DISCONNECTED');

    expect(
        ConnectionStatusEvent::count()
    )->toBe(0);
});

test('complete disconnection and reconnection history is retained', function () {
    $user = createConnectionStatusTestUser();

    $connection =
        createConnectionStatusTestConnection();

    $service =
        app(ConnectionStatusService::class);

    /*
     * First disconnection
     */
    $service->disconnect(
        $connection,
        Carbon::parse('2026-01-10'),
        'Non-payment of bills',
        $user,
    );

    /*
     * Reconnection
     */
    confirmStatusTestReconnection(
        $connection,
        Carbon::parse('2026-01-20'),
        $user,
    );

    /*
     * Second disconnection
     */
    $service->disconnect(
        $connection,
        Carbon::parse('2026-06-15'),
        'Non-payment of bills',
        $user,
    );

    $events = $connection
        ->statusEvents()
        ->orderBy('effective_date')
        ->orderBy('id')
        ->get();

    expect($events)
        ->toHaveCount(3);

    expect($events[0]->event_type)
        ->toBe('DISCONNECTION');

    expect($events[1]->event_type)
        ->toBe('RECONNECTION');

    expect($events[2]->event_type)
        ->toBe('DISCONNECTION');

    expect($events->pluck('id')->unique())->toHaveCount(3)
        ->and($events->map(fn ($event) => $event->effective_date->toDateString())->all())
        ->toBe(['2026-01-10', '2026-01-20', '2026-06-15']);

    expect($connection->fresh()->status)
        ->toBe('DISCONNECTED');
});
