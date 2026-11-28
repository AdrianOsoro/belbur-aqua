<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
});

it('preserves global balances and counts customers once per connection category', function () {
    $owing = Customer::factory()->create(['customer_number' => 'STATS-OWING', 'name' => 'Owing Customer']);
    $credit = Customer::factory()->create(['customer_number' => 'STATS-CREDIT', 'name' => 'Credit Customer']);
    $settled = Customer::factory()->create(['customer_number' => 'STATS-SETTLED', 'name' => 'Settled Customer']);
    Customer::factory()->create(['customer_number' => 'STATS-EMPTY']);
    $inactive = Customer::factory()->inactive()->create(['customer_number' => 'STATS-INACTIVE']);

    $activeConnection = null;
    foreach ([$owing, $owing, $owing, $credit, $settled, $inactive, $inactive] as $index => $customer) {
        $connection = Connection::factory()->create([
            'customer_id' => $customer->id,
            'connection_number' => 'STATS-CON-'.$index,
            'status' => ['ACTIVE', 'ACTIVE', 'DISCONNECTED', 'DISCONNECTED', 'PENDING', 'ACTIVE', 'DISCONNECTED'][$index],
        ]);
        $activeConnection ??= $connection;
    }

    $tariff = TariffSchedule::create([
        'name' => 'Statistics tariff', 'effective_from' => '2026-01-01',
        'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $meter = Meter::create(['meter_number' => 'STATS-METER', 'status' => 'INSTALLED']);
    $installation = MeterInstallation::create([
        'connection_id' => $activeConnection->id, 'meter_id' => $meter->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $reading = MeterReading::create([
        'meter_installation_id' => $installation->id, 'billing_period' => '2026-01-01',
        'reading_date' => '2026-01-01', 'reading_value' => '50.1000', 'recorded_by' => $this->admin->id,
    ]);
    Bill::create([
        'bill_number' => 'STATS-BILL', 'connection_id' => $activeConnection->id,
        'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $tariff->id,
        'billing_period' => '2026-01-01', 'previous_reading' => '0.0000', 'current_reading' => '50.1000',
        'consumption' => '50.1000', 'rate_per_m3' => '1.00', 'consumption_charge' => '50.10',
        'standing_fee' => '0.00', 'total_charges' => '50.10', 'due_date' => '2026-01-15', 'status' => 'UNPAID',
    ]);

    foreach ([
        [$owing, 'OPENING_BALANCE', '50.10'],
        [$owing, 'DEBIT_ADJUSTMENT', '0.20'],
        [$owing, 'CREDIT_ADJUSTMENT', '0.10'],
        [$credit, 'OPENING_BALANCE', '10.10'],
        [$settled, 'OPENING_BALANCE', '5.05'],
        [$inactive, 'OPENING_BALANCE', '999.99'],
    ] as [$customer, $type, $amount]) {
        AccountAdjustment::create([
            'customer_id' => $customer->id, 'type' => $type, 'amount' => $amount,
            'adjustment_date' => '2026-01-01', 'reason' => 'Statistics regression', 'created_by' => $this->admin->id,
        ]);
    }
    foreach ([[$credit, '20.20'], [$settled, '5.05']] as [$customer, $amount]) {
        Payment::create([
            'payment_number' => 'STATS-PAY-'.$customer->id, 'customer_id' => $customer->id,
            'amount' => $amount, 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id,
        ]);
    }

    expect(app(AccountService::class)->accountBalance($owing))->toBe('100.30');
    $expected = [
        'total' => 4, 'connected' => 1, 'disconnected' => 2, 'owing' => 1,
        'credit' => 1, 'inactive' => 1, 'total_outstanding' => 100.30, 'total_credit' => 10.10,
    ];

    Livewire::test('admin.customers.manage-customers')
        ->assertViewHas('stats', $expected)
        ->set('search', 'Owing')
        ->assertViewHas('customers', fn ($customers) => $customers->total() === 1)
        ->assertViewHas('stats', $expected)
        ->set('search', '')
        ->set('customerStatusFilter', 'INACTIVE')
        ->assertViewHas('customers', fn ($customers) => $customers->total() === 1)
        ->assertViewHas('stats', $expected);
});

it('computes the global statistics once per visit, not on pagination, filters or search', function () {
    Customer::factory()->count(51)->sequence(fn ($sequence) => [
        'customer_number' => sprintf('STATS-%03d', $sequence->index),
        'name' => sprintf('Statistics Customer %03d', $sequence->index),
    ])->create();

    $component = Livewire::test('admin.customers.manage-customers');
    foreach ([fn () => $component->call('$refresh'), fn () => $component->call('gotoPage', 2, 'customersPage'), fn () => $component->set('search', 'Customer 000')] as $update) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $update();
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
        }

        // Computed on mount and reused: every customer's balance is too costly to recompute per keystroke.
        expect($queries->filter(fn ($sql) => str_contains($sql, '"customer_directory_stats"')))->toBeEmpty();
        expect($queries->filter(fn ($sql) => str_starts_with($sql, 'select count(*) as aggregate from "customers"')))->toBeEmpty();
        $component->assertViewHas('stats', fn ($stats) => $stats['total'] === 51);
    }
});

it('recomputes the statistics after the page adds or changes a customer', function () {
    $component = Livewire::test('admin.customers.manage-customers')
        ->assertViewHas('stats', fn ($stats) => $stats['total'] === 0 && $stats['inactive'] === 0);

    // Adding a customer goes on to their page (to add the connection); the list counts them when opened again.
    $component->call('createCustomer')->set('name', 'Fresh Customer')->set('status', 'ACTIVE')->call('saveCustomer')
        ->assertHasNoErrors()->assertRedirect();
    $component = Livewire::test('admin.customers.manage-customers')->assertViewHas('stats', fn ($stats) => $stats['total'] === 1);

    $customer = Customer::query()->where('name', 'Fresh Customer')->sole();
    $component->call('requestDeactivateCustomer', $customer->id)->call('deactivateCustomer')
        ->assertViewHas('stats', fn ($stats) => $stats['total'] === 0 && $stats['inactive'] === 1);

    $component->call('reactivateCustomer', $customer->id)
        ->assertViewHas('stats', fn ($stats) => $stats['total'] === 1 && $stats['inactive'] === 0);
});

it('returns zero statistics for an empty directory', function () {
    Livewire::test('admin.customers.manage-customers')->assertViewHas('stats', [
        'total' => 0, 'connected' => 0, 'disconnected' => 0, 'owing' => 0,
        'credit' => 0, 'inactive' => 0, 'total_outstanding' => 0.0, 'total_credit' => 0.0,
    ]);
});
