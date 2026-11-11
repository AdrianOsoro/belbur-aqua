<?php

use App\Models\AccountAdjustment;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\ReconnectionRequest;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ConnectionStatusService;
use App\Services\ReconnectionService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->customer = Customer::create(['name' => 'Cycle customer', 'status' => 'ACTIVE']);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'CYCLE-CONNECTION', 'status' => 'DISCONNECTED',
        'connected_at' => '2026-01-01',
    ]);
    $this->service = app(ReconnectionService::class);
    $this->disconnect = function () {
        if (! ConnectionStatusEvent::where('connection_id', $this->connection->id)->exists()) {
            $this->connection->refresh()->update(['status' => 'ACTIVE']);
        }

        return app(ConnectionStatusService::class)->disconnect(
            $this->connection, Carbon::today(), 'Cycle regression', $this->admin,
        );
    };
    $this->finish = function ($request) {
        $this->service->approve($request, $this->admin, true, true, 'Explicit financial exceptions');

        return $this->service->confirm($request, Carbon::today(), $this->admin);
    };
    AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
        'type' => 'DEBIT_ADJUSTMENT', 'amount' => '500.00', 'adjustment_date' => Carbon::today(),
        'reason' => 'Water debt must remain', 'created_by' => $this->admin->id,
    ]);
});

it('completes two same-day cycles without reviving old assessment or confirmation', function () {
    $firstDisconnection = ($this->disconnect)();
    $firstKey = (string) Str::uuid();
    $first = $this->service->request($this->connection, $this->admin, 'First', $firstDisconnection->id, $firstKey);
    expect($this->service->request($this->connection, $this->admin, 'First', $firstDisconnection->id, $firstKey)->id)->toBe($first->id);
    expect(fn () => $this->service->request($this->connection, $this->admin, 'Changed', $firstDisconnection->id, $firstKey))
        ->toThrow(ValidationException::class);
    $firstEvent = ($this->finish)($first);
    expect($this->service->confirm($first, Carbon::today(), $this->admin)->id)->toBe($firstEvent->id);
    expect($this->service->request($this->connection, $this->admin, 'First', $firstDisconnection->id, $firstKey)->id)->toBe($first->id);

    $secondDisconnection = ($this->disconnect)();
    expect(fn () => $this->service->request($this->connection, $this->admin, 'First', $firstDisconnection->id, $firstKey))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->request($this->connection, $this->admin, 'First', $secondDisconnection->id, $firstKey))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->confirm($first, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
    expect(fn () => $this->service->approve($first, $this->admin, true, true, 'Old approval'))->toThrow(ValidationException::class);
    expect(ReconnectionRequest::count())->toBe(1)
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');

    $second = $this->service->request($this->connection, $this->admin, 'Second', $secondDisconnection->id, (string) Str::uuid());
    $secondEvent = ($this->finish)($second);
    expect($secondEvent->id)->not->toBe($firstEvent->id)
        ->and($second->disconnection_event_id)->toBe($secondDisconnection->id)
        ->and(ReconnectionRequest::count())->toBe(2)
        ->and(ReconnectionRequest::sum('fee_amount'))->toEqual('2000.00')
        ->and(app(AccountService::class)->waterArrears($this->customer))->toBe('500.00')
        ->and($this->connection->fresh()->status)->toBe('ACTIVE');
    expect(fn () => $this->service->confirm($first, Carbon::today(), $this->admin))->toThrow(ValidationException::class);
});

it('rejects a delayed unexecuted first-cycle intent after another operation completed that cycle', function () {
    $oldDisconnection = ($this->disconnect)();
    $unusedKey = (string) Str::uuid();
    $first = $this->service->request($this->connection, $this->admin, null, $oldDisconnection->id, (string) Str::uuid());
    ($this->finish)($first);
    ($this->disconnect)();

    expect(fn () => $this->service->request($this->connection, $this->admin, null, $oldDisconnection->id, $unusedKey))
        ->toThrow(ValidationException::class);
    expect(fn () => $this->service->request($this->connection, $this->admin))->toThrow(ValidationException::class);
    expect(ReconnectionRequest::count())->toBe(1)
        ->and(ReconnectionRequest::sum('fee_amount'))->toEqual('1000.00')
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED')
        ->and(app(AccountService::class)->waterArrears($this->customer))->toBe('500.00');
});

it('keeps legacy no-event defaults safe but rejects their intent after a real disconnection', function () {
    $key = (string) Str::uuid();
    $request = $this->service->request($this->connection, $this->admin, null, null, $key);
    expect($this->service->request($this->connection, $this->admin)->id)->toBe($request->id);
    ($this->finish)($request);
    ($this->disconnect)();
    expect(fn () => $this->service->request($this->connection, $this->admin, null, null, $key))->toThrow(ValidationException::class);
    expect(ReconnectionRequest::count())->toBe(1);
});

it('revalidates request ownership and administrator authority before replay', function () {
    $event = ($this->disconnect)();
    $key = (string) Str::uuid();
    $request = $this->service->request($this->connection, $this->admin, null, $event->id, $key);
    User::whereKey($this->admin->id)->update(['active' => false]);
    expect(fn () => $this->service->request($this->connection, $this->admin, null, $event->id, $key))->toThrow(AuthorizationException::class);
    User::whereKey($this->admin->id)->update(['active' => true]);
    $other = Customer::create(['name' => 'New owner', 'status' => 'ACTIVE']);
    $this->connection->update(['customer_id' => $other->id]);
    expect(fn () => $this->service->request($this->connection, $this->admin, null, $event->id, $key))->toThrow(ValidationException::class);
    expect(ReconnectionRequest::count())->toBe(1)
        ->and($request->fresh()->customer_id)->toBe($this->customer->id);
});
