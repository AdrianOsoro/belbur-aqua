<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\MeterStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'MS-1', 'name' => 'Meter Stock', 'status' => 'ACTIVE']);
});

it('adds meters to stock and installs from stock', function () {
    $result = app(MeterStockService::class)->addToStock("S-1, S-2\nS-1", $this->admin);
    expect($result['added'])->toBe(['S-1', 'S-2']);

    app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter($this->customer->id, ['connectedAt' => now()->toDateString(), 'zone' => null, 'address' => null, 'meterNumber' => 'S-1', 'initialReading' => '0'], $this->admin);

    expect(Meter::query()->where('meter_number', 'S-1')->value('status'))->toBe('INSTALLED')->and(Meter::query()->count())->toBe(2);
    expect(fn () => app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter($this->customer->id, ['connectedAt' => now()->toDateString(), 'zone' => null, 'address' => null, 'meterNumber' => 'S-1', 'initialReading' => '0'], $this->admin))
        ->toThrow(ValidationException::class);
});

it('changes the status of meters not on a connection only', function () {
    app(MeterStockService::class)->addToStock('S-1', $this->admin);
    $meter = Meter::query()->first();
    app(MeterStockService::class)->setStatus($meter, 'FAULTY', 'Dropped in transit', $this->admin);
    expect($meter->fresh())->status->toBe('FAULTY')->notes->toContain('Dropped in transit');

    app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter($this->customer->id, ['connectedAt' => now()->toDateString(), 'zone' => null, 'address' => null, 'meterNumber' => 'S-9', 'initialReading' => '0'], $this->admin);
    expect(fn () => app(MeterStockService::class)->setStatus(Meter::query()->where('meter_number', 'S-9')->first(), 'LOST', '', $this->admin))->toThrow(ValidationException::class);
});

it('lists meters with counts and raises a job for a faulty installed meter', function () {
    app(MeterStockService::class)->addToStock('S-1 S-2', $this->admin);
    expect(Meter::query()->whereIn('meter_number', ['S-1', 'S-2'])->count())->toBe(2); // two meters, not "S-1S-2"
    app(CustomerConnectionLifecycleService::class)->createConnectionWithMeter($this->customer->id, ['connectedAt' => now()->toDateString(), 'zone' => 'Hill', 'address' => null, 'meterNumber' => 'S-1', 'initialReading' => '0'], $this->admin);
    $installationId = Connection::query()->first()->meterInstallations()->value('id');

    Livewire::test('admin.meters.meters')
        ->assertSee('S-1')->assertSee('Meter Stock')->assertSee('Hill')
        ->set('status', 'AVAILABLE')->assertSee('S-2')->assertDontSee('Meter Stock')
        ->call('askReportFault', $installationId)->assertDispatched('modal-show', name: 'confirm-report-fault')
        ->call('confirmReportFault')->assertDispatched('toast', type: 'success');
    expect(WorkOrder::query()->where('type', 'METER_FAULT')->count())->toBe(1);
    // Again: the open job is named, not "raised" a second time.
    Livewire::test('admin.meters.meters')->call('reportFault', $installationId)
        ->assertDispatched('toast', type: 'info', message: WorkOrder::query()->first()->number().' is already open for this meter: no second job raised.');
    // From a page opened before the meter came off: a plain message, not a 404.
    MeterInstallation::query()->whereKey($installationId)->update(['removed_at' => now()]);
    Livewire::test('admin.meters.meters')->call('reportFault', $installationId)->assertOk()->assertDispatched('toast', type: 'error');
    MeterInstallation::query()->whereKey($installationId)->update(['removed_at' => null]);

    Livewire::test('admin.meters.meters')->set('newMeters', 'S-3')->call('addStock')->assertHasNoErrors();
    expect(Meter::query()->where('status', 'AVAILABLE')->count())->toBe(2);
    $this->get(route('admin.meters.index'))->assertOk();
});

it('opens the form from the top of the page and goes to the meters just added', function () {
    $page = Livewire::test('admin.meters.meters')->assertSeeInOrder(['Add meters', 'All meters'])->assertDontSee('Add new meters to stock')
        ->set('status', 'FAULTY')->set('search', 'nobody')
        ->set('newMeters', "TOP-1\nTOP-2")->call('addStock')->assertHasNoErrors()
        ->assertSet('status', 'AVAILABLE')->assertSet('search', '')->assertSee('TOP-1')->assertSee('TOP-2');

    // Nothing new: the list stays as it was, and says which are already there.
    $page->set('status', 'INSTALLED')->set('newMeters', 'TOP-1')->call('addStock')
        ->assertSet('status', 'INSTALLED')->assertDispatched('toast', type: 'info', message: '0 added to stock; already registered: TOP-1.');

    // A refused entry keeps what was typed.
    $page->set('newMeters', 'faulty')->call('addStock')->assertHasErrors('newMeters')->assertSet('newMeters', 'faulty');
});
