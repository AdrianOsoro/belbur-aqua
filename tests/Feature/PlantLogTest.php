<?php

use App\Models\PlantLogEntry;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\PlantLogService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
});

it('logs running costs and totals them by month', function () {
    $service = app(PlantLogService::class);
    $service->record(Carbon::parse('2026-11-02'), 'POWER_COST', '12000', $this->admin);
    $service->record(Carbon::parse('2026-11-10'), 'CHEMICAL_COST', '3000', $this->admin);
    $service->record(Carbon::parse('2026-11-10'), 'PUMP_HOURS', '180', $this->admin);

    $november = collect($service->monthlyCosts(3))->last();
    expect($november['cost'])->toBe('15000.00')->and($november['pumpHours'])->toBe('180.0');
});

it('raises an urgent job once for an out-of-range water test', function () {
    $service = app(PlantLogService::class);
    $ok = $service->record(Carbon::parse('2026-11-15'), 'CHLORINE_RESIDUAL', '0.3', $this->admin);
    $low = $service->record(Carbon::parse('2026-11-15'), 'CHLORINE_RESIDUAL', '0.05', $this->admin);
    $service->record(Carbon::parse('2026-11-15'), 'CHLORINE_RESIDUAL', '0.1', $this->admin);

    expect($ok->outOfRange())->toBeFalse()->and($low->outOfRange())->toBeTrue()
        ->and(WorkOrder::query()->where('priority', 'URGENT')->count())->toBe(1);
});

it('keeps the plant log to administrators, and works from its page', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    expect(fn () => app(PlantLogService::class)->record(Carbon::parse('2026-11-15'), 'PH', '7', $agent))->toThrow(AuthorizationException::class);

    Livewire::test('admin.plant.plant-log')->set('measure', 'PH')->set('value', '7.2')->call('save')->assertHasNoErrors()->assertSee('7.20');
    expect(PlantLogEntry::query()->count())->toBe(1);
    $this->get(route('admin.plant.index'))->assertOk();
});

it('refuses a plant log entry dated more than a year back', function () {
    expect(fn () => app(PlantLogService::class)->record(Carbon::parse('2016-11-13'), 'PH', '7.3', $this->admin))
        ->toThrow(ValidationException::class, 'more than a year ago');
});
