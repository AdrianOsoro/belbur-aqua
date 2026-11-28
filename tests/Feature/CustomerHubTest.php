<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\ServiceFee;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ConnectionStatusService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Hub', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['customer_number' => 'CUS-HUB0001', 'name' => 'Achieng Odhiambo', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'CON-HUB-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'North']);
    $installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-HUB', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
    ]);
    // September's bill (600.00), issued 1 September, fell due on 16 September, so it is overdue today.
    $this->travelTo(Carbon::parse('2026-09-01 09:00:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-01'), '110', $this->admin);
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00', 'Africa/Nairobi'));
});

it('shows the balance, what is overdue and the actions for this customer at the top of their page', function () {
    $bill = Bill::sole();
    expect($bill->due_date->toDateString())->toBe('2026-09-16');

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->customer])
        ->assertSee('Account balance')->assertSee('KES 600.00')
        ->assertSee('Overdue')->assertSee('56 days')
        ->assertSeeHtml(e(route('admin.payments.record', ['customer' => $this->customer->id])))
        ->assertSeeHtml(e(route('readings.record', ['connection' => $this->connection->id])))
        ->assertSeeHtml(e(route('admin.disconnections.index', ['connection' => $this->connection->id])))
        ->assertDontSeeHtml(e(route('admin.reconnections.index', ['connection' => $this->connection->id])));
});

it('offers reconnection and warns when a connection is disconnected, and points to an unpaid service fee', function () {
    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-01'), 'Non-payment of bills', $this->admin);
    ServiceFee::create(['connection_id' => $this->connection->id, 'standard_fee' => '500.00', 'piping_fee' => '0.00', 'assessed_at' => '2026-11-01', 'created_by' => $this->admin->id]);

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $this->customer->fresh()])
        ->assertSee('CON-HUB-1 is disconnected')
        ->assertSee('New service fee still due')
        ->assertSeeHtml(e(route('admin.reconnections.index', ['connection' => $this->connection->id])))
        ->assertSeeHtml(e(route('admin.service-fees.index', ['connection' => $this->connection->id])))
        ->assertDontSeeHtml(e(route('admin.disconnections.index', ['connection' => $this->connection->id])));
});

it('opens each screen with the connection already chosen', function () {
    Livewire::withQueryParams(['connection' => (string) $this->connection->id])
        ->test('admin.service-management.disconnections')->assertSet('selectedConnectionId', $this->connection->id);
    Livewire::withQueryParams(['connection' => (string) $this->connection->id])
        ->test('admin.service-management.new-service-fees')->assertSet('selectedConnectionId', $this->connection->id);
    // Not disconnected, so reconnection starts with a search instead of failing.
    Livewire::withQueryParams(['connection' => (string) $this->connection->id])
        ->test('admin.service-management.reconnections')->assertSet('selectedConnectionId', null);
    Livewire::withQueryParams(['connection' => 'x1'])
        ->test('admin.service-management.disconnections')->assertSet('selectedConnectionId', null);
});

it('keeps fuller contact details for a customer and shows them on their page', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    $customer = Customer::create(['customer_number' => 'DET-1', 'name' => 'Detail Customer', 'status' => 'ACTIVE']);

    Livewire::test('admin.billing.customer-account-detail', ['customer' => $customer])
        ->call('editCustomer', $customer->id)
        ->set('details.kind', 'BUSINESS')->set('details.id_number', 'PVT-123')->set('details.alt_phone', '0733 000 111')
        ->set('details.landlord_name', 'Mama Wanjiku')->set('details.landlord_phone', '0722 111 222')
        ->call('saveCustomer')
        ->assertHasNoErrors()
        ->assertSee('Landlord: Mama Wanjiku')->assertSee('ID PVT-123')->assertSee('Business');

    // Kept as 0733000111 however it was typed, as every other number.
    expect($customer->fresh())->alt_phone->toBe('0733000111')->kind->toBe('BUSINESS');
});
