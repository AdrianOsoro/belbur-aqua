<?php

use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\PaymentService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

// Kept outside Feature's global RefreshDatabase binding: no migrations or resets.
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe('belbur_aqua_test');
    $this->travelTo(Carbon::parse('2026-10-11 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['name' => 'Lifecycle Customer', 'status' => 'ACTIVE']);
    $this->connection = $this->customer->connections()->create([
        'status' => 'ACTIVE', 'connected_at' => '2026-01-01',
    ]);
    $this->lifecycle = app(CustomerConnectionLifecycleService::class);
    $this->service = app(ConnectionStatusService::class);
    $this->reconnect = function (Carbon $date) {
        $service = app(ReconnectionService::class);
        $cycleId = $this->connection->statusEvents()->where('event_type', 'DISCONNECTION')
            ->orderByDesc('id')->value('id');
        $operationKey = (string) Str::uuid();
        $request = $service->request(
            $this->connection, $this->admin,
            expectedDisconnectionId: $cycleId, operationKey: $operationKey,
        );
        app(PaymentService::class)->recordAndAllocate(
            $this->customer, null, '1000.00', 'CASH', Carbon::today(), $this->admin,
            reconnectionRequest: $request,
        );
        $service->approve($request, $this->admin);

        return $service->confirm($request, $date, $this->admin);
    };
    $this->creation = [
        'zone' => ' Test Zone ', 'address' => ' Test Address ', 'connectedAt' => '2026-10-11',
        'meterNumber' => 'LIFECYCLE-'.Str::uuid(), 'initialReading' => '12.3400',
    ];
});

it('blocks ordinary editing to inactive atomically', function () {
    Livewire::test('admin.customers.manage-customers')
        ->call('editCustomer', $this->customer->id)
        ->set('name', 'Changed')->set('status', 'INACTIVE')
        ->call('saveCustomer')->assertHasErrors('status');
    expect($this->customer->fresh()->status)->toBe('ACTIVE')
        ->and($this->customer->fresh()->name)->toBe('Lifecycle Customer');
});

it('rechecks dedicated deactivation after confirmation', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $component = Livewire::test('admin.customers.manage-customers')
        ->call('requestDeactivateCustomer', $this->customer->id)
        ->assertSet('showDeactivateConfirmation', true);
    $this->connection->update(['status' => 'ACTIVE']);
    $component->call('deactivateCustomer')->assertSet('showDeactivateConfirmation', false);
    expect($component->get('actionError'))->toContain('active water connection')
        ->and($this->customer->fresh()->status)->toBe('ACTIVE');
});

it('permits deactivation after disconnection and reactivation without losing history', function () {
    $this->service->disconnect($this->connection, Carbon::parse('2026-10-01'), ' Reason ', $this->admin, 'Notes');
    Livewire::test('admin.customers.manage-customers')
        ->call('requestDeactivateCustomer', $this->customer->id)->call('deactivateCustomer');
    expect($this->customer->fresh()->status)->toBe('INACTIVE');
    $number = $this->customer->customer_number;
    Livewire::test('admin.customers.manage-customers')
        ->call('editCustomer', $this->customer->id)->set('status', 'ACTIVE')
        ->call('saveCustomer')->assertHasNoErrors();
    $event = ($this->reconnect)(Carbon::parse('2026-10-01'));
    expect($this->customer->fresh()->customer_number)->toBe($number)
        ->and($this->connection->statusEvents()->count())->toBe(2)
        ->and($event->reconnection_fee)->toBe('1000.00')
        ->and($this->connection->statusEvents()->first()->reason)->toBe('Reason');
});

it('rejects creation for inactive customers through the component without subordinate writes', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $this->lifecycle->saveCustomer($this->customer->id, ['status' => 'INACTIVE'], $this->admin);
    $counts = [Connection::count(), Meter::count(), MeterInstallation::count()];
    $component = Livewire::test('admin.customers.customer-connections', ['customerId' => $this->customer->id]);
    foreach ($this->creation as $field => $value) {
        $component->set($field, $value);
    }
    $component->call('saveConnection')->assertHasErrors('customer');
    expect([Connection::count(), Meter::count(), MeterInstallation::count()])->toBe($counts);
});

it('creates a connection and initial meter preserving generated numbers and readings', function () {
    $component = Livewire::test('admin.customers.customer-connections', ['customerId' => $this->customer->id]);
    foreach ($this->creation as $field => $value) {
        $component->set($field, $value);
    }
    $component->call('saveConnection')->assertHasNoErrors();
    $connection = $this->customer->connections()->latest('id')->first();
    $installation = $connection->meterInstallations()->first();
    expect($connection->status)->toBe('ACTIVE')->and($connection->zone)->toBe('Test Zone')
        ->and($connection->connection_number)->toStartWith('CON-')
        ->and($installation->initial_reading)->toBe('12.3400')
        ->and($installation->created_by)->toBe($this->admin->id);
});

it('rejects future connection creation with no partial writes', function () {
    $counts = [Connection::count(), Meter::count(), MeterInstallation::count()];
    $this->creation['connectedAt'] = '2026-10-12';
    expect(fn () => $this->lifecycle->createConnectionWithMeter($this->customer->id, $this->creation, $this->admin))
        ->toThrow(ValidationException::class);
    expect([Connection::count(), Meter::count(), MeterInstallation::count()])->toBe($counts);
});

it('rolls back connection creation if the meter write fails', function () {
    // A meter number already in use (here: faulty, so not installable) fails after the connection row.
    Meter::create(['meter_number' => $this->creation['meterNumber'], 'status' => 'FAULTY']);
    $count = Connection::count();
    expect(fn () => $this->lifecycle->createConnectionWithMeter($this->customer->id, $this->creation, $this->admin))
        ->toThrow(ValidationException::class);
    expect(Connection::count())->toBe($count);
});

it('uses persisted customer ownership and status on reconnect', function () {
    $this->connection->update(['status' => 'DISCONNECTED']);
    $other = Customer::create(['name' => 'Inactive owner', 'status' => 'INACTIVE']);
    Connection::whereKey($this->connection->id)->update(['customer_id' => $other->id]);
    expect(fn () => app(ReconnectionService::class)->request($this->connection, $this->admin))
        ->toThrow(ValidationException::class);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and($this->connection->statusEvents()->count())->toBe(0);
});

it('allows disconnecting legacy active service owned by an inactive customer', function () {
    $this->customer->update(['status' => 'INACTIVE']);
    $this->service->disconnect($this->connection, Carbon::today(), 'Cleanup', $this->admin);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('rejects invalid event chronology without changing state or history', function (string $operation, string $date, bool $history) {
    $status = $operation === 'reconnect' ? 'DISCONNECTED' : 'ACTIVE';
    $this->connection->update(['status' => $status]);
    if ($history) {
        // Deliberately insert out of chronological ID order: use max date, not latest ID.
        foreach (['2026-10-05', '2026-10-01'] as $eventDate) {
            ConnectionStatusEvent::create([
                'connection_id' => $this->connection->id, 'event_type' => 'DISCONNECTION',
                'effective_date' => $eventDate, 'created_by' => $this->admin->id,
            ]);
        }
    }
    $count = $this->connection->statusEvents()->count();
    try {
        if ($operation === 'reconnect') {
            ($this->reconnect)(Carbon::parse($date));
        } else {
            $this->service->disconnect($this->connection, Carbon::parse($date), 'Reason', $this->admin);
        }
        $this->fail('Expected invalid effective date');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('effective_date');
    }
    expect($this->connection->fresh()->status)->toBe($status)
        ->and($this->connection->statusEvents()->count())->toBe($count);
})->with([
    ['disconnect', '2025-12-31', false], ['reconnect', '2025-12-31', false],
    ['disconnect', '2026-10-04', true], ['reconnect', '2026-10-04', true],
    ['disconnect', '2026-10-12', false], ['reconnect', '2026-10-12', false],
]);

it('rolls back status when preserving the event fails', function (string $operation) {
    $status = $operation === 'reconnect' ? 'DISCONNECTED' : 'ACTIVE';
    $this->connection->update(['status' => $status]);
    $count = $this->connection->statusEvents()->count();
    // Keep actor validation genuine; fail the audit INSERT's foreign key only
    // after the service has written the connection status in its transaction.
    $dispatcher = ConnectionStatusEvent::getEventDispatcher();
    ConnectionStatusEvent::setEventDispatcher(clone $dispatcher);
    ConnectionStatusEvent::creating(function (ConnectionStatusEvent $event) {
        $event->created_by = -1;
    });
    try {
        try {
            $this->service->{$operation}($this->connection, Carbon::today(), 'Reason', $this->admin);
            $this->fail('Expected the audit INSERT foreign key to fail');
        } catch (QueryException $exception) {
            expect($exception->errorInfo[0])->toBe('23503');
        }
    } finally {
        ConnectionStatusEvent::setEventDispatcher($dispatcher);
    }
    expect($this->connection->fresh()->status)->toBe($status)
        ->and($this->connection->statusEvents()->count())->toBe($count);
})->with(['disconnect']);

it('preserves status and reason guards without writes', function (string $operation, string $status, string $argument) {
    $this->connection->update(['status' => $status]);
    expect(fn () => $this->service->{$operation}($this->connection, Carbon::today(), $argument, $this->admin))
        ->toThrow(ValidationException::class);
    expect($this->connection->fresh()->status)->toBe($status)
        ->and($this->connection->statusEvents()->count())->toBe(0);
})->with([
    ['disconnect', 'DISCONNECTED', 'Reason'], ['disconnect', 'ACTIVE', '   '],
]);

it('accepts connection-date equality and same-day transitions', function () {
    $date = Carbon::parse('2026-01-01 23:00:00');
    $this->service->disconnect($this->connection, $date, 'Reason', $this->admin);
    ($this->reconnect)($date->copy()->startOfDay());
    expect($this->connection->fresh()->status)->toBe('ACTIVE')
        ->and($this->connection->statusEvents()->count())->toBe(2);
});

it('preserves support for legacy null connection dates', function () {
    $this->connection->update(['connected_at' => null]);
    $this->service->disconnect($this->connection, Carbon::parse('2025-01-01'), 'Reason', $this->admin);
    expect($this->connection->fresh()->status)->toBe('DISCONNECTED');
});

it('locks the customer first inside the transaction for all lifecycle writers', function (string $operation) {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = [$query->sql, DB::transactionLevel()];
        }
    });
    match ($operation) {
        'disconnect' => $this->service->disconnect($this->connection, Carbon::today(), 'Reason', $this->admin),
        'reconnect' => (function () {
            $this->connection->update(['status' => 'DISCONNECTED']);
            ($this->reconnect)(Carbon::today());
        })(),
        'create' => $this->lifecycle->createConnectionWithMeter($this->customer->id, $this->creation, $this->admin),
        'deactivate' => (function () {
            $this->connection->update(['status' => 'DISCONNECTED']);
            $this->lifecycle->saveCustomer($this->customer->id, ['status' => 'INACTIVE'], $this->admin);
        })(),
        'edit' => $this->lifecycle->saveCustomer($this->customer->id, ['status' => 'ACTIVE', 'name' => 'Updated'], $this->admin),
    };
    expect($locks[0][0])->toContain('"customers"')->and($locks[0][1])->toBeGreaterThan(1);
    if (in_array($operation, ['disconnect', 'reconnect'])) {
        expect($locks[1][0])->toContain('"connections"')->and($locks[1][1])->toBeGreaterThan(1);
    }
})->with(['disconnect', 'reconnect', 'create', 'deactivate', 'edit']);
