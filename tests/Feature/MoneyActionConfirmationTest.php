<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\ReconnectionRequest;
use App\Models\ServiceFee;
use App\Models\ServiceInterruption;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\Zone;
use Livewire\Livewire;

// Every action that charges money or texts customers shows what will happen and waits for a second click.

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 10, 12)->setTime(9, 0));
    config(['billing.reconnection_fee' => '1000.00', 'billing.collections.disconnect_min_arrears' => '1000.00', 'billing.collections.disconnect_after_days' => 30]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'MC-1', 'name' => 'Wanjiru Kamau', 'phone' => '0712345678', 'status' => 'ACTIVE']);
    $this->tariff = TariffSchedule::create(['name' => 'Domestic', 'effective_from' => '2026-01-01', 'standing_fee' => '0.00', 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    // A bill of KES 1,500 overdue since 16 Sep.
    $this->owe = function (Connection $connection, string $amount = '1500.00'): void {
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'MC-M-'.$connection->id, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-08-01', 'reading_date' => '2026-08-02', 'reading_value' => '15.0000', 'recorded_by' => $this->admin->id]);
        Bill::create(['bill_number' => 'MC-B-'.$connection->id, 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $this->tariff->id,
            'billing_period' => '2026-08-01', 'previous_reading' => '0.0000', 'current_reading' => '15.0000', 'consumption' => '15.0000', 'rate_per_m3' => '100.00',
            'consumption_charge' => $amount, 'standing_fee' => '0.00', 'total_charges' => $amount, 'due_date' => '2026-08-16', 'status' => 'UNPAID']);
    };
});

it('confirms the reconnection fee, naming the amount, before charging it', function () {
    $connection = Connection::create(['connection_number' => 'MC-CON-1', 'customer_id' => $this->customer->id, 'status' => 'DISCONNECTED']);
    $ui = Livewire::test('admin.service-management.reconnections')->call('selectConnection', $connection->id)
        ->assertSee('Charge the reconnection fee?')->assertSee('Charge KES 1,000.00');
    expect(ReconnectionRequest::count())->toBe(0);

    $ui->call('requestFee')->assertHasNoErrors()->assertDispatched('modal-close', name: 'confirm-reconnection-fee')
        ->assertSee('Reconnection fee of KES 1,000.00 charged');
    expect(ReconnectionRequest::count())->toBe(1);
});

it('shows the exceptions being granted before approving a reconnection', function () {
    $connection = Connection::create(['connection_number' => 'MC-CON-2', 'customer_id' => $this->customer->id, 'status' => 'DISCONNECTED']);
    ($this->owe)($connection);
    $ui = Livewire::test('admin.service-management.reconnections')->call('selectConnection', $connection->id)->call('requestFee');
    $request = ReconnectionRequest::query()->sole();

    $ui->set('allowWaterArrears', true)->set('allowUnpaidFee', true)->call('reviewApproval')->assertHasErrors('approvalReason')->assertNotDispatched('modal-show');

    $ui->set('approvalReason', 'Hospital patient at home')->call('reviewApproval')->assertHasNoErrors()
        ->assertDispatched('modal-show', name: 'confirm-approval')
        ->assertSee('Approve reconnection?')->assertSee('reconnecting anyway')->assertSee('authorised unpaid (not a payment)')->assertSee('Hospital patient at home');
    expect($request->fresh()->status)->toBe('PENDING');

    $ui->call('approve')->assertHasNoErrors();
    expect($request->fresh()->status)->toBe('APPROVED');
});

it('counts the customers an interruption will text before logging it', function () {
    Zone::create(['name' => 'North']);
    Zone::create(['name' => 'South']);
    Connection::create(['connection_number' => 'MC-N', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'North']);
    foreach (['A', 'B'] as $suffix) {
        $other = Customer::create(['customer_number' => "MC-S{$suffix}", 'name' => "South {$suffix}", 'phone' => '0712000000', 'status' => 'ACTIVE']);
        Connection::create(['connection_number' => "MC-S{$suffix}", 'customer_id' => $other->id, 'status' => 'ACTIVE', 'zone' => 'South']);
    }

    $ui = Livewire::test('admin.service-management.interruptions')->call('startNew')
        ->set('cause', 'pipe repairs')->set('zones', ['South'])
        ->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-interruption')
        ->assertSet('recipients', 2)->assertSee('2 customers will be texted now')->assertSee('Log and text 2 customers');
    expect(ServiceInterruption::count())->toBe(0);

    $ui->call('announce')->assertHasNoErrors();
    expect(ServiceInterruption::count())->toBe(1);

    Livewire::test('admin.service-management.interruptions')->call('startNew')->set('cause', 'x')->call('review')
        ->assertHasErrors('zones')->assertNotDispatched('modal-show');
});

it('shows the total of a new-service fee before charging it', function () {
    $connection = Connection::create(['connection_number' => 'MC-CON-3', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    $ui = Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $connection->id)
        ->set('standardFee', '5000')->set('pipingFee', '1250.50')
        ->call('reviewServiceFee')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-service-fee')
        ->assertSee('Charge the new service fee?')->assertSee('Charge KES 6,250.50');
    expect(ServiceFee::count())->toBe(0);

    $ui->call('createServiceFee')->assertHasNoErrors()->assertSee('New service fee of KES 6,250.50 charged to Wanjiru Kamau');
    expect(ServiceFee::count())->toBe(1);
});

it('shows a new tariff\'s rates before they apply to future bills', function () {
    $ui = Livewire::test('admin.billing.tariffs')
        ->set('name', 'Domestic 2027')->set('category', 'COMMERCIAL')->set('effectiveFrom', '2027-01-01')
        ->set('standingFee', '150')->set('dueDays', 14)
        ->set('brackets', [
            ['min_consumption' => '0', 'max_consumption' => '9.9999', 'rate_per_m3' => '120'],
            ['min_consumption' => '10', 'max_consumption' => '', 'rate_per_m3' => '150.5'],
        ])
        ->call('reviewTariff')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-tariff')
        ->assertSee('Create this tariff?')->assertSee('0 to under 10 m³')->assertSee('10 m³ and above')
        ->assertSee('KES 150.50 per m³')->assertSee('1 January 2027');
    expect(TariffSchedule::count())->toBe(1);

    $ui->call('createTariff')->assertHasNoErrors();
    expect(TariffSchedule::count())->toBe(2);
});

it('warns before disconnecting a customer who is not due or not warned', function () {
    $clear = Connection::create(['connection_number' => 'MC-CON-4', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    Livewire::test('admin.service-management.disconnections')->call('selectConnection', $clear->id)
        ->set('effectiveDate', '2026-10-12')->call('review')->assertHasNoErrors()
        ->assertSee('Not due for disconnection');

    $owing = Customer::create(['customer_number' => 'MC-2', 'name' => 'Kiprono Bett', 'phone' => '0722000000', 'status' => 'ACTIVE']);
    $due = Connection::create(['connection_number' => 'MC-CON-5', 'customer_id' => $owing->id, 'status' => 'ACTIVE']);
    ($this->owe)($due);
    Livewire::test('admin.service-management.disconnections')->call('selectConnection', $due->id)
        ->set('effectiveDate', '2026-10-12')->call('review')
        ->assertDontSee('Not due for disconnection')->assertSee('Not warned yet');

    Livewire::test('admin.service-management.disconnections')->set('selected', [(string) $due->id])
        ->assertSee('Kiprono Bett')->assertSee('Total overdue')->assertSee('1 of them has not been sent a disconnection warning yet');
});

it('refuses a new-service fee date at review, before the summary', function (string $date) {
    $connection = Connection::create(['connection_number' => 'MC-CON-9', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE']);
    Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $connection->id)
        ->set('standardFee', '1000')->set('assessedAt', $date)
        ->call('reviewServiceFee')->assertHasErrors('assessedAt')->assertNotDispatched('modal-show');
})->with(['next year' => fn () => now()->addYear()->toDateString(), 'long ago' => '1926-11-20']);
