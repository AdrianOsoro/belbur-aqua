<?php

use App\Jobs\EstimateMissingReadings;
use App\Models\Activity;
use App\Models\Bill;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MeterReadingCorrection;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\DataHealthService;
use App\Services\EstimationService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Estimate', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->customer = Customer::create(['customer_number' => 'EST-1', 'name' => 'Estimate Customer', 'status' => 'ACTIVE']);
    $this->connection = Connection::create(['connection_number' => 'EST-CON-1', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create([
        'connection_id' => $this->connection->id, 'meter_id' => Meter::create(['meter_number' => 'EST-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    $this->read = fn (string $month, string $value, ?User $by = null) => app(ReadingService::class)
        ->record($this->installation, Carbon::parse($month), Carbon::parse($month)->addDays(25)->min(now()), $value, $by ?? $this->admin);
    // Actual readings for June, July and August: 10, 12 and 14 m³ (average 12).
    ($this->read)('2026-06-01', '10');
    ($this->read)('2026-07-01', '22');
    ($this->read)('2026-08-01', '36');
    $this->estimates = app(EstimationService::class);
});

it('bills an unread meter on its recent average and marks it estimated', function () {
    $bill = $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin);

    expect($bill->consumption)->toBe('12.0000')
        ->and($bill->total_charges)->toBe('700.00')
        ->and($bill->meterReading->is_estimated)->toBeTrue()
        ->and($bill->meterReading->reading_value)->toBe('48.0000')
        ->and($bill->meterReading->estimate_basis)->toBe('Average of the last 3 bills: 12.00 m³');
});

it('lets only administrators estimate', function () {
    expect(fn () => $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->agent))
        ->toThrow(AuthorizationException::class);
});

it('stops after two estimates in a row and never bases an estimate on an estimate', function () {
    $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin);
    $october = $this->estimates->estimate($this->connection, Carbon::parse('2026-10-01'), $this->admin);

    expect($october->consumption)->toBe('12.0000') // still the actual June–August average
        ->and(fn () => $this->estimates->estimate($this->connection, Carbon::parse('2026-11-01'), $this->admin))
        ->toThrow(ValidationException::class, 'must be read');
});

it('charges the difference when the actual reading is higher than the estimate', function () {
    $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin); // 48
    $october = ($this->read)('2026-10-01', '65', $this->agent);

    expect($october->consumption)->toBe('17.0000')
        ->and(MeterReadingCorrection::count())->toBe(0);
});

it('lowers a too-high estimate to the actual reading, even when a meter agent records it', function () {
    $september = $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin); // 48, 700.00
    app(PaymentService::class)->recordAndAllocate($this->customer, null, '3300.00', 'CASH', now(), $this->admin); // pays everything

    $october = ($this->read)('2026-10-01', '40', $this->agent);

    // September is lowered to 4 m³ (40 - 36): 300.00; October used nothing since: standing fee only.
    expect($september->fresh()->total_charges)->toBe('300.00')
        ->and($september->meterReading->fresh()->reading_value)->toBe('40.0000')
        ->and($october->consumption)->toBe('0.0000')
        ->and($october->fresh()->status)->toBe('PAID'); // the freed 400.00 settled October at once
    $correction = MeterReadingCorrection::query()->sole();
    expect($correction->corrected_by)->toBe($this->agent->id)
        ->and($correction->reason)->toContain('Estimate trued up');
});

it('lowers a run of estimates in order when the actual reading is below them', function () {
    $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin); // 48
    $this->estimates->estimate($this->connection, Carbon::parse('2026-10-01'), $this->admin); // 60

    ($this->read)('2026-11-01', '40');

    expect(MeterReading::query()->whereDate('billing_period', '2026-09-01')->value('reading_value'))->toBe('40.0000')
        ->and(MeterReading::query()->whereDate('billing_period', '2026-10-01')->value('reading_value'))->toBe('40.0000')
        ->and(Bill::query()->sum('consumption'))->toEqual('40.0000'); // exactly the water used, in total
});

it('saves an actual reading below an estimate in a closed month, lowering the estimate as promised', function () {
    $estimated = $this->estimates->estimate($this->connection, Carbon::parse('2026-09-01'), $this->admin);
    BillingPeriod::query()->updateOrCreate(['period' => '2026-09-01'], ['status' => 'CLOSED']);

    // The agent's reading used to be refused, and could only be saved after reopening September.
    $october = ($this->read)('2026-10-01', '40');

    expect($october)->not->toBeNull()
        ->and($estimated->fresh()->meterReading->reading_value)->toBe('40.0000')
        ->and(Activity::query()->where('action', 'estimate trued up')->exists())->toBeTrue();
});

it('explains why a meter cannot be estimated and estimates the rest in bulk', function () {
    $new = Connection::create(['connection_number' => 'EST-CON-2', 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    MeterInstallation::create([
        'connection_id' => $new->id, 'meter_id' => Meter::create(['meter_number' => 'EST-M-2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);

    $result = $this->estimates->estimateMissing(Carbon::parse('2026-09-01'), $this->admin);

    expect($result['estimated'])->toBe(['EST-CON-1'])
        ->and($result['skipped'])->toBe(['EST-CON-2' => 'No bill from an actual reading yet, so there is nothing to base an estimate on.']);
});

it('shows estimates clearly to administrators everywhere they look', function () {
    // September's round is done from 25 October (meters are read early in the following month).
    $this->travelTo(Carbon::parse('2026-10-26 09:00:00', 'Africa/Nairobi'));
    $this->actingAs($this->admin);

    Livewire::test('admin.billing.billing-run')->set('month', '2026-09')
        ->assertSee('Estimate all 1 missing')
        ->call('estimateAll')->assertSee('1 bill issued on ESTIMATED readings')
        ->assertSee('Bills on estimated readings · September 2026')->assertSee('Average of the last 3 bills');

    $bill = Bill::query()->whereDate('billing_period', '2026-09-01')->sole();
    $this->get(route('admin.billing.bills.print', $bill))->assertSee('ESTIMATED BILL')->assertSee('This bill is estimated');
    // One estimate is ordinary; at the limit the meter must be read.
    expect(app(DataHealthService::class)->count('estimated_reading'))->toBe(0);
    config(['billing.estimation.max_consecutive' => 1]);
    expect(app(DataHealthService::class)->count('estimated_reading'))->toBe(1);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $this->connection->id)
        ->assertSee('was ESTIMATED');
});

it('estimates all in the background, shows the run while it goes, and the result when done', function () {
    $this->travelTo(Carbon::parse('2026-10-26 09:00:00', 'Africa/Nairobi'));
    $this->actingAs($this->admin);
    Queue::fake();

    $page = Livewire::test('admin.billing.billing-run')->set('month', '2026-09')
        ->call('estimateAll')->assertSee('Estimating the missing readings in the background')
        ->call('estimateAll')->assertDispatched('toast', type: 'warning', message: 'Estimating is already running for September 2026: this page shows the result when it finishes.');
    Queue::assertPushed(EstimateMissingReadings::class, 1);
    expect(Bill::query()->whereDate('billing_period', '2026-09-01')->count())->toBe(0);

    // The worker runs it; the page, polling, shows the result.
    Queue::pushed(EstimateMissingReadings::class)->first()->handle($this->estimates);
    $page->call('showEstimateResult')->assertSee('1 bill issued on ESTIMATED readings')->assertDontSee('Estimating the missing readings in the background');
    expect(Bill::query()->whereDate('billing_period', '2026-09-01')->count())->toBe(1);
});

it('estimates a large round in parts, letting other jobs through between them', function () {
    $this->travelTo(Carbon::parse('2026-10-26 09:00:00', 'Africa/Nairobi'));
    config(['billing.estimation.part_seconds' => 0]); // one meter a part
    // 2002 has no bill to base an estimate on. All digits, as real connection numbers are.
    foreach (['2001' => true, '2002' => false, '2003' => true] as $number => $billed) {
        $connection = Connection::create(['connection_number' => (string) $number, 'customer_id' => $this->customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        if ($billed) {
            app(ReadingService::class)->record($installation, Carbon::parse('2026-08-01'), Carbon::parse('2026-08-26'), '9', $this->admin);
        }
    }
    Queue::fake();
    EstimateMissingReadings::start('2026-09-01', $this->admin);

    $parts = 0;
    while ($job = Queue::pushed(EstimateMissingReadings::class)->get($parts)) {
        expect(EstimateMissingReadings::state('2026-09-01')['status'])->toBe('running');
        $job->handle($this->estimates);
        expect(++$parts)->toBeLessThan(10);
    }

    $state = EstimateMissingReadings::state('2026-09-01');
    expect($parts)->toBe(4)
        ->and($state['status'])->toBe('finished')
        ->and($state['result']['estimated'])->toBe(['2001', '2003', 'EST-CON-1'])
        ->and(array_map(strval(...), array_keys($state['result']['skipped'])))->toBe(['2002'])
        ->and(Bill::query()->whereDate('billing_period', '2026-09-01')->count())->toBe(3);
});
