<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\ConnectionStatusService;
use App\Services\MissedReadingService;
use App\Services\WorkOrderService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($this->admin);
    $this->customer = Customer::create(['customer_number' => 'JOB-C1', 'name' => 'Job Customer', 'status' => 'ACTIVE', 'phone' => '0711000000']);
    $this->connection = Connection::create(['connection_number' => 'JOB-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'zone' => 'East', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create(['connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'JOB-M1', 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    $this->service = app(WorkOrderService::class);
});

it('raises, updates and completes a job', function () {
    $job = $this->service->create(['type' => 'LEAK', 'connection_id' => $this->connection->id, 'priority' => 'URGENT', 'description' => 'Water running down the road'], $this->admin);

    expect($job->customer_id)->toBe($this->customer->id)->and($job->zone)->toBe('East')
        ->and($job->title)->toBe('Leak or burst')->and($job->due_on->toDateString())->toBe('2026-11-15');

    $this->service->update($job, ['status' => 'IN_PROGRESS', 'assignee' => 'Plumber Otieno'], $this->admin);
    expect(fn () => $this->service->complete($job, '', $this->admin))->toThrow(ValidationException::class);
    $this->service->complete($job, 'Replaced joint', $this->admin);

    expect($job->fresh())->status->toBe('DONE')->outcome->toBe('Replaced joint')->assignee->toBe('Plumber Otieno');
    $this->service->reopen($job, $this->admin);
    expect($job->fresh()->status)->toBe('OPEN');
});

it('only lets administrators manage jobs', function () {
    expect(fn () => $this->service->create(['type' => 'LEAK'], $this->agent))->toThrow(AuthorizationException::class);
    $this->actingAs($this->agent);
    $this->get(route('admin.jobs.index'))->assertForbidden();
});

it('raises a meter fault job once when an agent reports a broken meter, and closes it on replacement', function () {
    $missed = app(MissedReadingService::class);
    $missed->report($this->installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->agent);
    $missed->report($this->installation, Carbon::parse('2026-11-01'), 'METER_MISSING', $this->agent);

    expect(WorkOrder::query()->where('type', 'METER_FAULT')->open()->count())->toBe(1);

    expect($this->service->closeFor($this->connection->id, 'METER_FAULT', 'Meter replaced.', $this->admin))->toBe(1)
        ->and(WorkOrder::query()->open()->count())->toBe(0);
});

it('sends a disconnection to the field and closes the job when it is recorded', function () {
    Livewire::test('admin.service-management.disconnections')->call('orderDisconnection', $this->connection->id)->assertSee('JOB-');
    Livewire::test('admin.service-management.disconnections')->call('orderDisconnection', $this->connection->id);
    expect(WorkOrder::query()->where('type', 'DISCONNECTION')->count())->toBe(1);

    app(ConnectionStatusService::class)->disconnect($this->connection, Carbon::parse('2026-11-15'), 'Arrears', $this->admin);

    expect(WorkOrder::query()->first())->status->toBe('DONE')->outcome->toContain('Disconnection recorded');
});

it('runs the jobs page: create from a customer, complete, filter and print', function () {
    Livewire::withQueryParams(['new' => 1, 'customer' => $this->customer->id])
        ->test('admin.jobs.jobs')
        ->assertSet('form.customer_id', $this->customer->id)
        ->assertSet('form.connection_id', $this->connection->id)
        ->set('form.type', 'NO_WATER')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('No water')
        ->set('outcome', 'Valve opened')
        ->call('complete')
        ->assertSet('showDetail', false)
        ->assertSee('Job done. All done: nothing left in this list.');

    expect(WorkOrder::query()->first()->status)->toBe('DONE');

    $this->service->create(['type' => 'LEAK', 'zone' => 'East', 'title' => 'Burst main by school'], $this->admin);
    $this->get(route('admin.jobs.print', ['zone' => 'East']))->assertOk()->assertSee('Burst main by school')->assertDontSee('Valve opened');
    $this->get(route('admin.billing.accounts.show', $this->customer))->assertOk();
});
