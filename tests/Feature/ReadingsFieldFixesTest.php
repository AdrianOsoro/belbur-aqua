<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Services\DataHealthService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Readings and field-work fixes from the pre-launch deep test on the real data.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    // The real tariff: the whole month's use at the rate of the band reached, KES 200 standing fee.
    $tariff = TariffSchedule::create(['name' => 'Real', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    foreach ([[0, 3.9999, 95], [4, 6.9999, 125], [7, 10.9999, 155], [11, 15.9999, 175], [16, 20.9999, 195], [21, null, 225]] as [$min, $max, $rate]) {
        $tariff->brackets()->create(['min_consumption' => $min, 'max_consumption' => $max, 'rate_per_m3' => $rate]);
    }
    $n = 0;
    $this->installation = function (string $status = 'ACTIVE') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "F3-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "F3-CON-{$n}", 'customer_id' => $customer->id, 'status' => $status, 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "F3-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    $this->read = fn (MeterInstallation $i, string $month, string $value, string $on, ?User $by = null) => app(ReadingService::class)
        ->record($i, Carbon::parse($month), Carbon::parse($on), $value, $by ?? $this->admin);
});

it('bills a missed month at the band for the monthly average, with a standing fee for each month', function () {
    $installation = ($this->installation)();
    ($this->read)($installation, '2026-07-01', '6', '2026-08-02');
    // August was not read: September's reading covers two months of 6 m³.
    $bill = ($this->read)($installation, '2026-09-01', '18', '2026-10-01');

    expect($bill->months_covered)->toBe(2)
        ->and($bill->rate_per_m3)->toBe('125.00')        // 6 m³ a month, not 12 m³ at 175
        ->and($bill->consumption_charge)->toBe('1500.00')
        ->and($bill->standing_fee)->toBe('400.00')
        ->and($bill->total_charges)->toBe('1900.00')      // the same as two monthly bills of 950.00
        ->and(app(DataHealthService::class)->count('bill_reading_mismatch'))->toBe(0);
});

it('charges no standing fee for months the connection spent disconnected', function () {
    $installation = ($this->installation)();
    $connection = $installation->connection;
    ($this->read)($installation, '2026-06-01', '5', '2026-07-01');
    ConnectionStatusEvent::create(['connection_id' => $connection->id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-06-20', 'reason' => 'Arrears', 'created_by' => $this->admin->id]);
    ConnectionStatusEvent::create(['connection_id' => $connection->id, 'event_type' => 'RECONNECTION', 'effective_date' => '2026-09-10', 'created_by' => $this->admin->id]);

    // July and August disconnected throughout; September reconnected on the 10th: one month.
    $bill = ($this->read)($installation, '2026-09-01', '8', '2026-10-01');
    expect($bill->months_covered)->toBe(1)->and($bill->standing_fee)->toBe('200.00');
});

it('lets an administrator bill water used before a disconnection, and lists the connection until it is billed', function () {
    $installation = ($this->installation)();
    $connection = $installation->connection;
    ($this->read)($installation, '2026-08-01', '5', '2026-09-01');
    $connection->update(['status' => 'DISCONNECTED']);
    ConnectionStatusEvent::create(['connection_id' => $connection->id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-10-05', 'reason' => 'Arrears', 'created_by' => $this->admin->id]);

    expect(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-09-01'), includeDisconnected: true)->items())->pluck('id'))->toContain($connection->id)
        ->and(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-09-01'))->items())->pluck('id'))->not->toContain($connection->id);

    $final = ($this->read)($installation, '2026-09-01', '9', '2026-10-05');
    expect($final->consumption)->toBe('4.0000');

    // Not for a month after the disconnection.
    expect(fn () => ($this->read)($installation, '2026-11-01', '10', '2026-11-12'))->toThrow(ValidationException::class);
});

it('asks for a deliberate check before saving a reading far above the usual use', function () {
    $installation = ($this->installation)();
    foreach (['2026-07-01' => '4.1', '2026-08-01' => '4.2', '2026-09-01' => '4.3'] as $month => $value) {
        ($this->read)($installation, $month, $value, Carbon::parse($month)->addMonth()->addDay()->toDateString());
    }
    $this->actingAs($this->agent);

    $page = Livewire::test('meter-readings.record-reading')->call('selectConnection', $installation->connection_id)
        ->set('nextAfterSave', false)->set('currentReading', '43.0')->call('recordReading')
        ->assertHasErrors('confirmHighUse');
    expect(Bill::query()->whereDate('billing_period', '2026-10-01')->exists())->toBeFalse();

    $page->set('confirmHighUse', true)->call('recordReading')->assertHasNoErrors();
    expect(Bill::query()->whereDate('billing_period', '2026-10-01')->exists())->toBeTrue();
});

it('keeps the agent to active connections and away from payment status', function () {
    $active = ($this->installation)();
    ($this->read)($active, '2026-09-01', '3', '2026-10-01');
    $disconnected = ($this->installation)('DISCONNECTED');
    $this->actingAs($this->agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $active->connection_id)->assertDontSee('Unpaid');
    Livewire::test('meter-readings.record-reading')->call('selectConnection', $disconnected->connection_id)->assertNotFound();
});

it('flags a meter that has barely moved for months as possibly stuck', function () {
    $installation = ($this->installation)();
    foreach (['2026-07-01' => '0.4411', '2026-08-01' => '0.4441', '2026-09-01' => '0.4441'] as $month => $value) {
        ($this->read)($installation, $month, $value, Carbon::parse($month)->addMonth()->addDay()->toDateString());
    }
    // The first bill used 0.44 m³, the next ones almost nothing: all under 0.1 m³ only from the second bill.
    ($this->read)($installation, '2026-10-01', '0.4500', '2026-11-02');

    expect(app(DataHealthService::class)->count('zero_consumption'))->toBe(1);
});
