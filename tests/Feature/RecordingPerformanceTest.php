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
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::factory()->create(['customer_number' => 'PERF-CUSTOMER']);
    $this->connection = Connection::factory()->create(['customer_id' => $this->customer->id, 'connection_number' => 'PERF-CONNECTION', 'status' => 'ACTIVE']);
    $meter = Meter::create(['meter_number' => 'PERF-METER', 'status' => 'INSTALLED']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => $meter->id,
        'installed_at' => '2020-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    $this->makeReading = fn (int $index, string $purpose = 'BILLING') => MeterReading::create([
        'meter_installation_id' => $this->installation->id,
        'billing_period' => now()->startOfMonth()->subMonths(40 - $index)->toDateString(),
        'reading_date' => now()->startOfMonth()->subMonths(40 - $index)->toDateString(),
        'reading_value' => (string) (100 + $index), 'reading_purpose' => $purpose,
        'recorded_by' => $this->admin->id,
    ]);
});

it('queries only the latest billing baseline and twenty recent readings and skips hidden search', function () {
    foreach (range(1, 30) as $index) {
        ($this->makeReading)($index, $index === 30 ? 'MONITORING' : 'BILLING');
    }
    $component = Livewire::test('meter-readings.record-reading')->set('search', 'PERF');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $component->call('selectConnection', $this->connection->id)
        ->assertViewHas('previousReading', '129.0000')
        ->assertViewHas('recentReadings', fn ($readings) => $readings->count() === 20 && $readings->first()->reading_purpose === 'MONITORING')
        ->assertViewHas('connections', fn ($connections) => $connections->isEmpty())
        ->assertViewHas('activeInstallation', fn ($installation) => ! $installation->relationLoaded('readings'));
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    $readingQueries = $queries->filter(fn ($sql) => str_contains($sql, 'from "meter_readings"'));
    expect($readingQueries)->toHaveCount(2);
    expect($readingQueries->every(fn ($sql) => str_contains($sql, 'limit 1') || str_contains($sql, 'limit 20')))->toBeTrue();
    expect($queries->contains(fn ($sql) => str_contains($sql, 'ilike')))->toBeFalse();
    $component->call('clearSelection')->assertViewHas('connections', fn ($connections) => $connections->isNotEmpty());
});

it('falls back to the installation initial reading when only monitoring readings exist', function () {
    ($this->makeReading)(1, 'MONITORING');
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->assertViewHas('previousReading', '100.0000');
});

it('bounds oldest-first bills and aggregates allocations without per-bill queries', function () {
    $tariff = TariffSchedule::create([
        'name' => 'Performance tariff', 'effective_from' => '2020-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $bills = collect(range(1, 25))->map(function ($index) use ($tariff) {
        $reading = ($this->makeReading)($index);

        return Bill::create([
            'bill_number' => 'PERF-BILL-'.$index, 'connection_id' => $this->connection->id,
            'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
            'billing_period' => $reading->billing_period, 'previous_reading' => '100.0000',
            'current_reading' => '101.0000', 'consumption' => '1.0000', 'rate_per_m3' => '100.10',
            'consumption_charge' => '100.10', 'standing_fee' => '0.00', 'total_charges' => '100.10',
            'due_date' => now(), 'status' => 'UNPAID',
        ]);
    });
    $payment = Payment::create([
        'payment_number' => 'PERF-PAYMENT', 'customer_id' => $this->customer->id,
        'connection_id' => $this->connection->id, 'amount' => '200.00', 'method' => 'CASH',
        'paid_at' => now(), 'recorded_by' => $this->admin->id,
    ]);
    $payment->allocations()->create(['bill_id' => $bills[0]->id, 'amount' => '0.20']);
    $secondPayment = $payment->replicate();
    $secondPayment->payment_number = 'PERF-PAYMENT-2';
    $secondPayment->amount = '0.10';
    $secondPayment->save();
    $secondPayment->allocations()->create(['bill_id' => $bills[0]->id, 'amount' => '0.10']);
    $payment->allocations()->create(['bill_id' => $bills[1]->id, 'amount' => '101.00']);
    $component = Livewire::test('admin.payments.record-payment')->set('method', 'CASH')->set('search', 'PERF');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $component->call('selectCustomer', $this->customer->id)
        ->assertViewHas('customers', fn ($customers) => $customers->isEmpty())
        ->assertViewHas('selectedCustomer', fn ($customer) => ! $customer->relationLoaded('connections'))
        ->assertViewHas('outstandingBills', fn ($page) => $page->count() === 20 && $page->total() === 25
            && $page->first()->id === $bills[0]->id && $page[0]->outstanding_amount === '99.80'
            && $page[1]->outstanding_amount === '0.00' && $page[2]->outstanding_amount === '100.10');
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    $allocationReads = $queries->filter(fn ($sql) => str_contains($sql, 'payment_allocations'));
    // One bill-page aggregate, one bounded eligible fee/debit union and the one-statement
    // account summary shown above the form; never a query per bill.
    expect($allocationReads)->toHaveCount(3);
    expect($allocationReads->every(fn ($sql) => str_contains(strtolower($sql), 'sum(')))->toBeTrue();
    expect($queries->filter(fn ($sql) => str_starts_with($sql, 'select * from "payment_allocations"')))->toHaveCount(0);
    expect($queries->contains(fn ($sql) => str_contains($sql, 'ilike')))->toBeFalse();
    $component->call('setPage', 2, 'billsPage')
        ->assertViewHas('outstandingBills', fn ($page) => $page->count() === 5 && $page->first()->id === $bills[20]->id)
        ->call('selectBill', $bills[20]->id)->assertSet('amount', '100.10')
        ->call('setPage', 1, 'billsPage')->assertSet('selectedBillId', $bills[20]->id)
        ->set('allocationReason', 'ADMIN directs this receipt to the selected bill for the pagination test.')
        ->call('recordPayment')->assertHasNoErrors()->assertSet('selectedBillId', null)->assertSet('amount', '');
    expect($bills[20]->fresh()->status)->toBe('PAID');
    $component->call('setPage', 2, 'billsPage')->call('clearSelection')
        ->assertSet('paginators.billsPage', 1)
        ->call('selectCustomer', $this->customer->id)->assertSet('paginators.billsPage', 1);
});
