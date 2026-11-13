<?php

use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingPeriodService;
use App\Services\EstimationService;
use App\Services\ReadingService;
use App\Support\ReadingRound;
use App\Support\Settings;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-13 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Round', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'RR-1', 'name' => 'Round Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'RR-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'RR-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    foreach (['2026-07-01' => '10', '2026-08-01' => '20', '2026-09-01' => '30'] as $month => $value) {
        app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->addDays(20), $value, $this->admin);
    }
});

// Belbur reads meters early in the following month (owner's decision, 13 Nov 2026): a month's round runs
// from its reading day (the 25th) to the 24th of the next month. On 13 Nov, October is being read.

it('counts a month as read from the reading day of the following month', function () {
    expect(ReadingRound::isDone(Carbon::parse('2026-09-01')))->toBeTrue()
        ->and(ReadingRound::isDone(Carbon::parse('2026-10-01')))->toBeFalse()
        ->and(ReadingRound::isDone(Carbon::parse('2026-11-01')))->toBeFalse()
        ->and(ReadingRound::openMonth()->toDateString())->toBe('2026-10-01');

    $this->travelTo(Carbon::parse('2026-11-25 08:00:00', 'Africa/Nairobi'));
    expect(ReadingRound::isDone(Carbon::parse('2026-10-01')))->toBeTrue()
        ->and(ReadingRound::openMonth()->toDateString())->toBe('2026-11-01');
});

it('moves the open month on as soon as the previous month is closed', function () {
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now()]);

    expect(ReadingRound::openMonth()->toDateString())->toBe('2026-11-01');
});

it('refuses to estimate all or close a month while it is still being read', function () {
    $october = Carbon::parse('2026-10-01');

    expect(fn () => app(EstimationService::class)->estimateMissing($october, $this->admin))
        ->toThrow(ValidationException::class, 'allowed from 25 November')
        ->and(fn () => app(BillingPeriodService::class)->close($october, $this->admin, 'Early'))
        ->toThrow(ValidationException::class, 'allowed from 25 November');

    // A single meter can still be estimated on purpose (a locked gate).
    expect(app(EstimationService::class)->estimate($this->connection, $october, $this->admin)->meterReading->is_estimated)->toBeTrue();
});

it('allows both once the round is done, and never for the month being read or a future one', function () {
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    expect(app(EstimationService::class)->estimateMissing(Carbon::parse('2026-10-01'), $this->admin)['estimated'])->toBe(['RR-CON-1']);
    expect(app(BillingPeriodService::class)->close(Carbon::parse('2026-10-01'), $this->admin)->isClosed())->toBeTrue()
        ->and(fn () => app(BillingPeriodService::class)->close(Carbon::parse('2026-11-01'), $this->admin, 'x'))->toThrow(ValidationException::class, 'allowed from 25 December')
        ->and(fn () => app(BillingPeriodService::class)->close(Carbon::parse('2026-12-01'), $this->admin, 'x'))->toThrow(ValidationException::class);
});

it('follows the reading day set on Settings', function () {
    Settings::save(['billing.reading_cutoff_day' => 10], $this->admin);

    expect(ReadingRound::isDone(Carbon::parse('2026-10-01')))->toBeTrue()
        ->and(ReadingRound::openMonth()->toDateString())->toBe('2026-11-01');
    expect(fn () => Settings::save(['billing.reading_cutoff_day' => 31], $this->admin))->toThrow(ValidationException::class);
});

it('opens the billing run on the month being read, explains the reading day, and hides the early buttons', function () {
    $this->actingAs($this->admin);

    Livewire::test('admin.billing.billing-run')->assertSet('month', '2026-10')
        ->assertDontSee('Estimate all')
        ->assertSee('Estimating all missing readings for October 2026 is allowed from 25 November')
        ->assertSee('Closing October 2026 is allowed from 25 November');

    Livewire::test('admin.billing.billing-run')->set('month', '2026-09')->assertSee('Close month');

    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    Livewire::test('admin.billing.billing-run')->assertSet('month', '2026-11')
        ->set('month', '2026-10')->assertSee('Estimate all 1 missing')->assertSee('Close month');
});
