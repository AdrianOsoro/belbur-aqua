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
    $this->customer = Customer::create(['name' => 'Replay customer', 'status' => 'ACTIVE']);
    $this->connection = $this->customer->connections()->create([
        'connection_number' => 'DISCONNECT-REPLAY', 'status' => 'ACTIVE',
        'connected_at' => '2026-01-01',
    ]);
    $this->service = app(ConnectionStatusService::class);
    $this->key = (string) Str::uuid();
    $this->disconnect = fn (?string $key = null, ?int $expectedId = null) => $this->service->disconnect(
        $this->connection, Carbon::today(), 'Non-payment', $this->admin, 'Original intent',
        $key ?? $this->key, $expectedId,
    );
    $this->finishCycle = function ($event) {
        $service = app(ReconnectionService::class);
        $request = $service->request($this->connection, $this->admin, null, $event->id, (string) Str::uuid());
        $service->approve($request, $this->admin, true, true, 'Explicit exceptions; debt remains');

        return $service->confirm($request, Carbon::today(), $this->admin);
    };
});

it('returns the original event on replay before and after real same-day reconnection without financial changes', function () {
    AccountAdjustment::create([
        'customer_id' => $this->customer->id, 'connection_id' => $this->connection->id,
        'type' => 'DEBIT_ADJUSTMENT', 'amount' => '500.00', 'adjustment_date' => Carbon::today(),
        'reason' => 'Debt must remain', 'created_by' => $this->admin->id,
    ]);
    $event = ($this->disconnect)();
    expect(($this->disconnect)()->id)->toBe($event->id)
        ->and(ConnectionStatusEvent::count())->toBe(1)
        ->and($this->connection->fresh()->status)->toBe('DISCONNECTED');
    ($this->finishCycle)($event);
    $balance = app(AccountService::class)->accountBalance($this->customer);
    expect(($this->disconnect)()->id)->toBe($event->id)
        ->and(ConnectionStatusEvent::count())->toBe(2)
        ->and($this->connection->fresh()->status)->toBe('ACTIVE')
        ->and(ReconnectionRequest::count())->toBe(1)
        ->and(ReconnectionRequest::sum('fee_amount'))->toEqual('1000.00')
        ->and(AccountAdjustment::count())->toBe(1)
        ->and(app(AccountService::class)->waterArrears($this->customer))->toBe('500.00')
        ->and(app(AccountService::class)->accountBalance($this->customer))->toBe($balance);
});

it('rejects delayed unseen intent while allowing a fresh cycle-bound selection', function () {
    $unusedKey = (string) Str::uuid();
    $first = ($this->disconnect)();
    $reconnected = ($this->finishCycle)($first);
    expect(fn () => ($this->disconnect)($unusedKey))->toThrow(ValidationException::class);
    expect(ConnectionStatusEvent::count())->toBe(2)
        ->and($this->connection->fresh()->status)->toBe('ACTIVE');
    $second = ($this->disconnect)((string) Str::uuid(), $reconnected->id);
    expect($second->id)->not->toBe($first->id)
        ->and(ConnectionStatusEvent::count())->toBe(3);
});

it('rejects conflicting payloads and ownership changes for a recorded key', function () {
    ($this->disconnect)();
    expect(fn () => $this->service->disconnect(
        $this->connection, Carbon::today(), 'Changed reason', $this->admin, 'Original intent', $this->key,
    ))->toThrow(ValidationException::class);
    $other = Customer::create(['name' => 'New owner', 'status' => 'ACTIVE']);
    $this->connection->update(['customer_id' => $other->id]);
    expect(fn () => ($this->disconnect)())->toThrow(ValidationException::class);
    expect(ConnectionStatusEvent::count())->toBe(1);
});

it('revalidates stored administrator authority before mutation and replay', function (array $attributes) {
    User::whereKey($this->admin->id)->update($attributes);
    expect(fn () => ($this->disconnect)())->toThrow(AuthorizationException::class);
    expect(ConnectionStatusEvent::count())->toBe(0)
        ->and($this->connection->fresh()->status)->toBe('ACTIVE');
    User::whereKey($this->admin->id)->update(['active' => true, 'role' => 'ADMIN']);
    ($this->disconnect)();
    User::whereKey($this->admin->id)->update($attributes);
    expect(fn () => ($this->disconnect)())->toThrow(AuthorizationException::class);
    expect(ConnectionStatusEvent::count())->toBe(1);
})->with([
    'inactive administrator' => [['active' => false]],
    'non administrator' => [['role' => 'METER_AGENT']],
]);

it('rejects malformed operation keys without mutation', function () {
    foreach (['', 'has space', str_repeat('a', 101)] as $key) {
        expect(fn () => ($this->disconnect)($key))->toThrow(ValidationException::class);
    }
    expect(ConnectionStatusEvent::count())->toBe(0)
        ->and($this->connection->fresh()->status)->toBe('ACTIVE');
});
