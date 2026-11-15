<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SourceMeter;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\WaterBalance;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterService;
use App\Services\ReadingService;
use App\Services\SourceReadingService;
use App\Services\TariffService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// Exploratory, expected-correct regressions. Failing cases deliberately expose unhandled workflows.
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-26 12:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false, 'sms.send.payment_received' => false,
        'billing.estimation.max_consecutive' => 2]);
    $this->discoveryAdmin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->discoveryTariff = TariffSchedule::create(['name' => 'Discovery', 'effective_from' => '2026-01-01',
        'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->discoveryAdmin->id]);
    $this->discoveryTariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['customer_number' => 'DISC-B', 'name' => 'Synthetic billing customer', 'status' => 'ACTIVE']);
    $this->discoveryConnection = Connection::create(['connection_number' => 'DISC-BC', 'customer_id' => $customer->id,
        'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->discoveryInstallation = MeterInstallation::create(['connection_id' => $this->discoveryConnection->id,
        'meter_id' => Meter::create(['meter_number' => 'DISC-BM', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->discoveryAdmin->id]);
    $this->discoveryRead = fn (string $period, string $value, string $date) => app(ReadingService::class)->record(
        $this->discoveryInstallation, Carbon::parse($period), Carbon::parse($date), $value, $this->discoveryAdmin);
});

it('discovery accepts cumulative actual readings in chronological order', function () {
    ($this->discoveryRead)('2026-08-01', '10', '2026-09-02');
    $next = ($this->discoveryRead)('2026-09-01', '20', '2026-10-02');
    expect($next->consumption)->toBe('10.0000')->and($next->months_covered)->toBe(1);
});

it('discovery rejects a later billing period physically read before its actual baseline', function () {
    ($this->discoveryRead)('2026-08-01', '10', '2026-10-20');
    // The dial cannot show 20 on October 10 then only 10 on October 20 without a reset/replacement.
    expect(fn () => ($this->discoveryRead)('2026-09-01', '20', '2026-10-10'))
        ->toThrow(ValidationException::class);
});

it('discovery rejects a source reading taken before the physical installation date within the same month', function () {
    $meter = SourceMeter::query()->where('code', SourceMeter::EXTRACTION)->sole();
    app(SourceReadingService::class)->setOpening($meter, '100', Carbon::parse('2026-09-20'), $this->discoveryAdmin);
    expect(fn () => app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '110'],
        Carbon::parse('2026-09-01'), Carbon::parse('2026-09-10'), $this->discoveryAdmin))
        ->toThrow(ValidationException::class);
});

it('discovery rejects source periods whose actual read dates run backwards', function () {
    $source = app(SourceReadingService::class);
    $meter = SourceMeter::query()->where('code', SourceMeter::EXTRACTION)->sole();
    $source->setOpening($meter, '100', Carbon::parse('2026-01-01'), $this->discoveryAdmin);
    $source->recordMonth(['EXTRACTION' => '110'], Carbon::parse('2026-08-01'), Carbon::parse('2026-10-20'), $this->discoveryAdmin);
    expect(fn () => $source->recordMonth(['EXTRACTION' => '120'], Carbon::parse('2026-09-01'), Carbon::parse('2026-10-10'), $this->discoveryAdmin))
        ->toThrow(ValidationException::class);
});

it('discovery removes every charged active month from missing readings even when disconnected months split the span', function () {
    ($this->discoveryRead)('2026-01-01', '10', '2026-02-02');
    ConnectionStatusEvent::create(['connection_id' => $this->discoveryConnection->id, 'event_type' => 'DISCONNECTION',
        'effective_date' => '2026-03-01', 'reason' => 'Synthetic interruption', 'created_by' => $this->discoveryAdmin->id]);
    ConnectionStatusEvent::create(['connection_id' => $this->discoveryConnection->id, 'event_type' => 'RECONNECTION',
        'effective_date' => '2026-04-01', 'reason' => 'Synthetic restoration', 'created_by' => $this->discoveryAdmin->id]);
    $bill = ($this->discoveryRead)('2026-05-01', '40', '2026-06-02');
    // Charged February, April and May; March had no service. months_covered is a count, not a contiguous interval.
    expect($bill->months_covered)->toBe(3)->and($bill->standing_fee)->toBe('300.00');
    $missing = app(BillingRun::class)->missingConnectionIds(Carbon::parse('2026-02-01'));
    expect($missing)->not->toContain($this->discoveryConnection->id);
});

it('discovery still lists a genuinely uncovered month before a later one month bill', function () {
    ($this->discoveryRead)('2026-01-01', '10', '2026-02-02');
    // February is not yet covered before the eventual April bill.
    expect(app(BillingRun::class)->missingConnectionIds(Carbon::parse('2026-02-01')))
        ->toContain($this->discoveryConnection->id);
});

it('discovery limits an estimate spanning several missed months by months rather than one estimate row', function () {
    ($this->discoveryRead)('2026-06-01', '10', '2026-07-02');
    // July, August, September and October would all be charged without another actual reading.
    expect(fn () => app(EstimationService::class)->estimate($this->discoveryConnection, Carbon::parse('2026-10-01'), $this->discoveryAdmin))
        ->toThrow(ValidationException::class);
});

it('discovery preserves total physical usage through two estimates followed by a lower actual reading', function () {
    ($this->discoveryRead)('2026-07-01', '10', '2026-08-02');
    app(EstimationService::class)->estimate($this->discoveryConnection, Carbon::parse('2026-08-01'), $this->discoveryAdmin);
    app(EstimationService::class)->estimate($this->discoveryConnection, Carbon::parse('2026-09-01'), $this->discoveryAdmin);
    ($this->discoveryRead)('2026-10-01', '15', '2026-11-02');
    expect((string) Bill::query()->sum('consumption'))->toBe('15.0000')
        ->and((string) Bill::query()->sum('standing_fee'))->toBe('400.00');
});

it('discovery preserves a retired meters final baseline when an earlier reading is corrected', function () {
    $first = ($this->discoveryRead)('2026-07-01', '10', '2026-08-02');
    ($this->discoveryRead)('2026-08-01', '20', '2026-09-02');
    app(MeterService::class)->replaceMeter($this->discoveryConnection, $this->discoveryInstallation,
        '20', 'DISC-B-REPLACEMENT', '0', Carbon::parse('2026-09-03'), $this->discoveryAdmin, 'Broken case');
    app(MeterReadingCorrectionService::class)->correct($first->meterReading, '5', $this->discoveryAdmin, 'Verified historical photo');
    expect($this->discoveryInstallation->fresh()->final_reading)->toBe('20.0000')
        ->and((string) Bill::query()->sum('consumption'))->toBe('20.0000');
});

it('discovery keeps an issued bill on its original schedule after a tariff supersession and correction', function () {
    $bill = ($this->discoveryRead)('2026-07-01', '10', '2026-08-02');
    app(TariffService::class)->supersede($this->discoveryTariff, 'Higher rate', Carbon::parse('2026-09-01'), null, '200', 15,
        [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '200']], $this->discoveryAdmin);
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '12', $this->discoveryAdmin, 'Verified photograph');
    expect($bill->fresh()->rate_per_m3)->toBe('100.00')->and($bill->fresh()->standing_fee)->toBe('100.00')
        ->and($bill->fresh()->total_charges)->toBe('1300.00');
});

it('discovery shares a household bill covering several months over them, and marks the loss provisional', function () {
    ($this->discoveryRead)('2026-08-01', '10', '2026-09-02');
    ($this->discoveryRead)('2026-10-01', '30', '2026-11-02'); // 20 m3 covers September and October.
    $source = app(SourceReadingService::class);
    foreach (SourceMeter::query()->get() as $meter) {
        $source->setOpening($meter, '0', Carbon::parse('2026-08-01'), $this->discoveryAdmin);
    }
    $source->recordMonth(['EXTRACTION' => '10', 'DOMESTIC' => '0', 'BULK_SUPPLY' => '10'], Carbon::parse('2026-08-01'), Carbon::parse('2026-09-02'), $this->discoveryAdmin);
    $source->recordMonth(['EXTRACTION' => '20', 'DOMESTIC' => '0', 'BULK_SUPPLY' => '20'], Carbon::parse('2026-09-01'), Carbon::parse('2026-10-02'), $this->discoveryAdmin);
    $source->recordMonth(['EXTRACTION' => '30', 'DOMESTIC' => '0', 'BULK_SUPPLY' => '30'], Carbon::parse('2026-10-01'), Carbon::parse('2026-11-02'), $this->discoveryAdmin);
    // Billed by month of use: 10 m3 each in September and October, not 20 m3 in October (that showed -100% loss).
    [$september, $october] = app(WaterBalance::class)->months(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'));
    expect($september['billed'])->toBe('10.0000')->and($october['billed'])->toBe('10.0000')
        ->and($october['nrw'])->toBe(0.0)
        ->and($october['billedShared'])->toBe('10.0000')
        ->and($october['confidence'])->toBe('provisional')
        ->and($october['reasons'])->toContain('100% of the billed water is shared out from bills covering several months (missed readings), assuming even use.');
});
