<?php

use App\Models\BillingPeriodEvent;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Services\BillingPeriodService;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-26 12:00:00'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create([
        'name' => 'Run tariff', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id,
    ]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);

    // One installed active connection per case; returns its installation.
    $this->install = function (string $suffix, string $connectionStatus = 'ACTIVE', string $customerStatus = 'ACTIVE', string $installedAt = '2026-01-01', ?string $connectedAt = '2026-01-01'): MeterInstallation {
        $customer = Customer::create(['customer_number' => 'RUN-'.$suffix, 'name' => 'Run '.$suffix, 'status' => $customerStatus]);
        $connection = Connection::create(['connection_number' => 'CON-RUN-'.$suffix, 'customer_id' => $customer->id, 'status' => $connectionStatus, 'connected_at' => $connectedAt, 'zone' => 'North']);
        $meter = Meter::create(['meter_number' => 'M-RUN-'.$suffix, 'status' => 'INSTALLED']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => $meter->id, 'installed_at' => $installedAt,
            'initial_reading' => '100.0000', 'created_by' => $this->admin->id,
        ]);
    };
    $this->read = fn (MeterInstallation $installation, string $month, string $value) => app(ReadingService::class)->record(
        $installation, Carbon::parse($month), Carbon::parse($month)->endOfMonth()->min(now()), $value, $this->admin,
    );
    $this->periods = app(BillingPeriodService::class);
    $this->september = Carbon::parse('2026-09-01');
});

it('lists only active installed connections without a billing reading for the month', function () {
    $missing = ($this->install)('MISSING');
    $billed = ($this->install)('BILLED');
    ($this->install)('DISCONNECTED', connectionStatus: 'DISCONNECTED');
    ($this->install)('INACTIVE', customerStatus: 'INACTIVE');
    ($this->install)('LATER', installedAt: '2026-10-05', connectedAt: '2026-10-05');
    ($this->read)($billed, '2026-09-01', '110');

    $run = app(BillingRun::class);
    $summary = $run->summary($this->september);

    expect($summary['bills'])->toBe(1)
        ->and($summary['missing_readings'])->toBe(1)
        ->and($summary['status'])->toBe('OPEN')
        ->and($run->missingReadings($this->september)->pluck('id')->all())->toBe([$missing->connection_id]);
});

it('requires a reason to close a month with missing readings and logs every close and reopen', function () {
    ($this->install)('MISSING');

    expect(fn () => $this->periods->close($this->september, $this->admin))->toThrow(ValidationException::class, 'no billing reading');

    $period = $this->periods->close($this->september, $this->admin, 'Meter inaccessible; estimate next month');
    expect($period->isClosed())->toBeTrue()
        ->and($period->summary['missing_readings'])->toBe(1);

    $this->periods->reopen($this->september, $this->admin, 'Late reading arrived');
    expect($period->fresh()->isClosed())->toBeFalse()
        ->and(BillingPeriodEvent::query()->orderBy('id')->pluck('action')->all())->toBe(['CLOSE', 'REOPEN']);
});

it('freezes a closed month: no new bills and no corrections that would change its bills', function () {
    $closedMeter = ($this->install)('A');
    $lateMeter = ($this->install)('B');
    ($this->read)($closedMeter, '2026-09-01', '110');
    $this->periods->close($this->september, $this->admin, 'Close with one late meter');

    expect(fn () => ($this->read)($lateMeter, '2026-09-01', '105'))->toThrow(ValidationException::class, 'is closed');
    expect(MeterReading::query()->where('meter_installation_id', $lateMeter->id)->count())->toBe(0);

    $septemberReading = MeterReading::query()->where('meter_installation_id', $closedMeter->id)->sole();
    expect(fn () => app(MeterReadingCorrectionService::class)->correct($septemberReading, '111', $this->admin, 'Misread'))
        ->toThrow(ValidationException::class, 'is closed');

    // October stays open, but correcting September's reading would also revise its closed bill.
    ($this->read)($closedMeter, '2026-10-01', '120');
    $octoberReading = MeterReading::query()->where('meter_installation_id', $closedMeter->id)->latest('id')->first();
    expect(fn () => app(MeterReadingCorrectionService::class)->correct($octoberReading, '121', $this->admin, 'Misread'))
        ->not->toThrow(ValidationException::class);
    expect(fn () => app(MeterReadingCorrectionService::class)->correct($septemberReading, '112', $this->admin, 'Misread'))
        ->toThrow(ValidationException::class, 'is closed');
});

it('lets only administrators close months and never a future month', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    expect(fn () => $this->periods->close($this->september, $agent, 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->periods->close(Carbon::parse('2026-11-01'), $this->admin, 'x'))->toThrow(ValidationException::class, 'future');
});

it('closes and reopens a month from the billing run page', function () {
    $this->actingAs($this->admin);
    $billed = ($this->install)('PAGE');
    ($this->read)($billed, '2026-09-01', '110');

    Livewire::test('admin.billing.billing-run')
        ->set('month', '2026-09')
        ->assertSee('Bills issued')
        ->call('closeMonth')
        ->assertHasNoErrors()
        ->assertSee('Reopen September 2026')
        ->call('reopenMonth')
        ->assertHasErrors('reason')
        ->set('reason', 'Tariff fix')
        ->call('reopenMonth')
        ->assertHasNoErrors()
        ->assertSee('Close September 2026');

    $this->get(route('admin.billing.run'))->assertOk();
});

it('has nothing to close in a month with no bills', function () {
    Livewire::actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]))->test('admin.billing.billing-run')->set('month', '2020-01')
        ->assertSee('No bills were issued for this month, so there is nothing to close.')->assertDontSee('Every active connection has');
});
