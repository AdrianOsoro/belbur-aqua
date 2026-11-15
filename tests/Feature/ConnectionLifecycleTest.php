<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Queries\BillingRun;
use App\Queries\CollectionsWorklist;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\ConnectionChangeService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ServiceFeeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false, 'sms.send.bill_issued' => false, 'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'T', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = fn (string $n) => Customer::create(['customer_number' => "LC-{$n}", 'name' => "Life {$n}", 'status' => 'ACTIVE']);
    $this->service = app(ConnectionChangeService::class);
    $this->active = function (Customer $customer, string $meter = 'LC-M1'): Connection {
        $connection = Connection::create(['connection_number' => 'LC-CON-'.$customer->id, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => 'West', 'address' => 'Plot 4', 'connected_at' => '2026-01-01']);
        MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => $meter, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '100', 'created_by' => $this->admin->id]);

        return $connection;
    };
});

it('records an application, waits for the fee, then installs a meter', function () {
    $customer = ($this->customer)('1');
    $connection = $this->service->apply($customer, 'West', 'Plot 9', $this->admin);
    expect($connection->status)->toBe('PENDING')->and(WorkOrder::query()->open()->where('type', 'INSTALLATION')->count())->toBe(1);

    app(ServiceFeeService::class)->create($connection, '5000', '0', Carbon::parse('2026-11-15'), $this->admin);
    expect(fn () => $this->service->install($connection, 'NEW-1', '0', Carbon::parse('2026-11-15'), $this->admin))->toThrow(ValidationException::class);

    $installation = $this->service->install($connection, 'NEW-1', '0', Carbon::parse('2026-11-15'), $this->admin, 'Agreed to pay by month end');
    expect($connection->fresh())->status->toBe('ACTIVE')->and($installation->meter->status)->toBe('INSTALLED')
        ->and(WorkOrder::query()->open()->count())->toBe(0);
});

it('refuses a second application at the same premises unless the administrator confirms it', function () {
    $customer = ($this->customer)('1');
    $first = $this->service->apply($customer, 'West', 'Plot 9', $this->admin);

    expect(fn () => $this->service->apply($customer, 'West', ' plot 9 ', $this->admin))
        ->toThrow(ValidationException::class, $first->connection_number);
    expect(fn () => $this->service->apply($customer, 'West', "Plot \t 9", $this->admin))->toThrow(ValidationException::class);
    $this->service->apply($customer, 'West', 'Plot 12', $this->admin);
    $this->service->apply($customer, 'West', 'Plot 9', $this->admin, allowSecond: true);

    expect(Connection::query()->where('customer_id', $customer->id)->where('status', 'PENDING')->count())->toBe(3);
});

it('charges no new-service fee on a closed application, and names the meter when installed twice', function () {
    $customer = ($this->customer)('1');
    $closed = $this->service->apply($customer, 'West', 'Plot 9', $this->admin);
    $this->service->close($closed, null, Carbon::parse('2026-11-15'), 'Will not go ahead', $this->admin);
    expect(fn () => app(ServiceFeeService::class)->create($closed->fresh(), '5000', '0', Carbon::parse('2026-11-15'), $this->admin))
        ->toThrow(ValidationException::class, 'is closed');

    $pending = $this->service->apply($customer, 'West', 'Plot 10', $this->admin);
    Meter::create(['meter_number' => 'TWICE-1', 'status' => 'AVAILABLE']);
    Meter::create(['meter_number' => 'TWICE-2', 'status' => 'AVAILABLE']);
    $this->service->install($pending, 'TWICE-1', '0', Carbon::parse('2026-11-15'), $this->admin, 'Agreed');
    expect(fn () => $this->service->install($pending, 'TWICE-2', '0', Carbon::parse('2026-11-15'), $this->admin, 'Agreed'))
        ->toThrow(ValidationException::class, 'already has meter TWICE-1 installed');
});

it('closes an active connection with a final bill and returns the meter to stock', function () {
    $customer = ($this->customer)('1');
    $connection = ($this->active)($customer);
    expect(fn () => $this->service->close($connection, null, Carbon::parse('2026-11-15'), 'Moved out', $this->admin))->toThrow(ValidationException::class);

    $this->service->close($connection, '112', Carbon::parse('2026-11-15'), 'Moved out', $this->admin);

    $bill = Bill::query()->where('connection_id', $connection->id)->first();
    expect($connection->fresh()->status)->toBe('CLOSED')
        ->and((string) $bill->consumption)->toBe('12.0000')
        ->and(Meter::query()->where('meter_number', 'LC-M1')->value('status'))->toBe('AVAILABLE')
        ->and(MeterInstallation::query()->where('connection_id', $connection->id)->first()->removed_at)->not->toBeNull();
    expect(fn () => $this->service->close($connection, '112', Carbon::parse('2026-11-15'), 'Again', $this->admin))->toThrow(ValidationException::class);
});

it('hands a connection to a new owner: final bill stays with the old owner, the meter carries on', function () {
    // After the reading day: the handover's final reading bills November (before it, with October unread, it
    // would bill October, as any reading that day does).
    config(['billing.reading_cutoff_day' => 10]);
    $old = ($this->customer)('1');
    $new = ($this->customer)('2');
    $connection = ($this->active)($old);

    $handed = $this->service->changeOwner($connection, $new, '110', Carbon::parse('2026-11-15'), $this->admin);

    expect($connection->fresh()->status)->toBe('CLOSED')
        ->and($handed->customer_id)->toBe($new->id)->and($handed->zone)->toBe('West')->and($handed->address)->toBe('Plot 4')
        ->and(app(AccountService::class)->accountBalance($old))->toBe('1000.00')
        ->and(app(AccountService::class)->accountBalance($new))->toBe('0.00');
    $installation = $handed->meterInstallations()->whereNull('removed_at')->first();
    expect((string) $installation->initial_reading)->toBe('110.0000')->and($installation->meter->meter_number)->toBe('LC-M1');

    // November was billed to the old owner; the new owner is not expected to be read until December.
    expect(app(BillingRun::class)->missingConnectionIds(Carbon::parse('2026-11-01')))->not->toContain($handed->id);
    $this->travelTo(Carbon::parse('2026-12-10 09:00', 'Africa/Nairobi'));
    $bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-10'), '115', $this->admin);
    expect((string) $bill->consumption)->toBe('5.0000');
});

it('refunds credit and writes off debt within the balance', function () {
    $customer = ($this->customer)('1');
    ($this->active)($customer);
    app(PaymentService::class)->recordAndAllocate($customer, null, '500', 'CASH', now(), $this->admin, 'R1');
    $settle = app(AccountSettlementService::class);

    expect(fn () => $settle->refundCredit($customer, '600', 'M-Pesa', 'QX1', 'Moving out', $this->admin))->toThrow(ValidationException::class);
    $settle->refundCredit($customer, '500', 'M-Pesa', 'QX1', 'Moving out', $this->admin);
    expect(app(AccountService::class)->accountBalance($customer))->toBe('0.00');

    app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '800', Carbon::parse('2026-11-01'), $this->admin, 'Old debt');
    expect(fn () => $settle->writeOff($customer, '900', 'Customer died, no estate', $this->admin))->toThrow(ValidationException::class);
    $settle->writeOff($customer, '800', 'Customer died, no estate', $this->admin);
    expect(app(AccountService::class)->accountBalance($customer))->toBe('0.00')
        ->and(AccountAdjustment::query()->pluck('category')->filter()->values()->all())->toBe(['REFUND', 'WRITE_OFF']);

    $types = collect(app(AccountService::class)->paginatedLedger($customer)->items())->pluck('type')->all();
    expect($types)->toContain('REFUND')->toContain('WRITE_OFF');
});

it('does not chase a customer whose overdue bills are covered by credit adjustments', function () {
    $customer = ($this->customer)('1');
    $connection = ($this->active)($customer);
    $installation = $connection->meterInstallations()->first();
    $this->travelTo(Carbon::parse('2026-09-10 09:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-05'), '120', $this->admin); // KES 2,000
    $this->travelTo(Carbon::parse('2026-11-15 09:00', 'Africa/Nairobi'));
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->pluck('id')->all())->toBe([$customer->id]);

    app(AccountSettlementService::class)->writeOff($customer, '1500', 'Agreed settlement of old dispute', $this->admin);
    expect(app(CollectionsWorklist::class)->dueForDisconnection()->pluck('id')->all())->toBe([]);
});

it('runs the lifecycle and settlement forms from the customer page', function () {
    $customer = ($this->customer)('1');
    $connection = ($this->active)($customer);

    Livewire::test('admin.customers.connection-changes', ['customerId' => $customer->id])
        ->call('open', 'apply')
        ->set('zone', 'West')
        ->call('save')
        ->assertHasNoErrors()
        ->call('open', 'close', $connection->id)
        ->set('reading', '105')->set('reason', 'Moved out')
        ->call('save')
        ->assertHasNoErrors();
    expect($connection->fresh()->status)->toBe('CLOSED')->and(Connection::query()->where('status', 'PENDING')->count())->toBe(1);

    Livewire::test('admin.customers.account-settlement', ['customerId' => $customer->id])
        ->call('open', 'writeoff')
        ->assertSet('amount', '500.00')
        // Whose account, and what the write-off does to it, before saving.
        ->assertSee($customer->name)->assertSee('Now: KES 500.00 owed → after: KES 0.00 owed')
        ->set('amount', '200')->assertSee('→ after: KES 300.00 owed')->set('amount', '500.00')
        ->set('reason', 'Left the area, untraceable')
        ->call('save')
        ->assertHasErrors('confirmed')
        ->set('confirmed', true)
        ->call('save')
        ->assertHasNoErrors();
    expect(app(AccountService::class)->accountBalance($customer))->toBe('0.00');
    $this->get(route('admin.billing.accounts.show', $customer))->assertOk();
});
