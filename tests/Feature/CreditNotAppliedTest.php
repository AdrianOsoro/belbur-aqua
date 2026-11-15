<?php

use App\Models\AccountAdjustment;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountSettlementService;
use App\Services\DataHealthService;
use App\Services\ReadingService;
use Carbon\Carbon;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Credit', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['customer_number' => 'CRED-1', 'name' => 'Credit Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CRED-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'CRED-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    // A 500.00 September bill, then a payment written directly, as older versions of the app left them.
    $this->bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-28'), '10', $this->admin);
    Payment::create(['payment_number' => 'CRED-PAY', 'customer_id' => $this->customer->id, 'amount' => '300.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);
    $this->health = app(DataHealthService::class);
});

it('flags unused credit sitting next to an unpaid charge', function () {
    expect($this->health->count('credit_not_applied'))->toBe(1)
        ->and($this->health->findings('credit_not_applied')->items()[0]->actual)->toBe('Credit 300.00; unpaid 500.00');
});

it('lists the accounts without changing them unless told to apply', function () {
    $this->artisan('payments:apply-credit')->expectsOutputToContain('CRED-1')->expectsOutputToContain('Dry run')->assertSuccessful();

    expect($this->bill->fresh()->status)->toBe('UNPAID')->and($this->health->count('credit_not_applied'))->toBe(1);
});

it('settles the accounts oldest charge first with the usual audit trail', function () {
    $this->artisan('payments:apply-credit --apply')->expectsOutputToContain('Settled 1 account')->assertSuccessful();

    expect($this->bill->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and($this->bill->paymentAllocations()->sum('amount'))->toEqual('300.00')
        ->and($this->health->count('credit_not_applied'))->toBe(0);
    $this->assertDatabaseHas('payment_allocation_operations', ['allocation_mode' => 'FIFO', 'amount' => '300.00']);
    $this->artisan('payments:apply-credit')->expectsOutputToContain('Every account already uses its credit.');
});

it('does not flag an undone debit, which credit is never applied to', function () {
    $this->artisan('payments:apply-credit --apply')->assertSuccessful(); // the bill takes the 300.00
    Payment::create(['payment_number' => 'CRED-PAY-2', 'customer_id' => $this->customer->id, 'amount' => '200.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);
    $this->artisan('payments:apply-credit --apply')->assertSuccessful(); // and the rest of it: nothing unpaid
    $debit = AccountAdjustment::create(['customer_id' => $this->customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '100.00',
        'adjustment_date' => now()->toDateString(), 'reason' => 'Typed in error', 'created_by' => $this->admin->id]);
    app(AccountSettlementService::class)->undoAdjustment($debit, 'Typed in error', $this->admin);
    Payment::create(['payment_number' => 'CRED-PAY-3', 'customer_id' => $this->customer->id, 'amount' => '50.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);

    // 50.00 of spare credit and an undone (cancelled) debit: nothing is wrong with this account.
    expect($this->health->count('credit_not_applied'))->toBe(0);
});
