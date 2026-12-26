<?php

use App\Models\Activity;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SourceMeter;
use App\Models\SourceReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\WaterBalance;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\SourceReadingService;
use App\Support\ChartScale;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->sources = app(SourceReadingService::class);
    $tariff = TariffSchedule::create(['name' => 'Stats', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);

    // One household meter billed for the given volume in a month.
    $this->bill = function (string $suffix, string $zone, string $period, string $m3): void {
        $customer = Customer::create(['customer_number' => "CUS-WS{$suffix}", 'name' => "Household {$suffix}", 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "CON-WS{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone]);
        $installation = MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "M-WS{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
        app(ReadingService::class)->record($installation, Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $m3, $this->admin);
    };
});

it('bins usage by the live tariff bands, prices the lost water, and judges collections on a month that is due', function () {
    // The live workbook's tariff (Tariff sheet): the band's rate applies to the whole month's use.
    $tariff = TariffSchedule::sole();
    $tariff->brackets()->delete();
    foreach ([[0, 3.9999, 95], [4, 6.9999, 125], [7, 10.9999, 155], [11, 15.9999, 175], [16, 20.9999, 195], [21, null, 225]] as [$min, $max, $rate]) {
        $tariff->brackets()->create(['min_consumption' => $min, 'max_consumption' => $max, 'rate_per_m3' => $rate]);
    }
    SourceMeter::query()->whereIn('code', ['EXTRACTION', 'DOMESTIC'])->update(['installed_on' => '2026-09-01']);
    $this->sources->recordMonth(['EXTRACTION' => '40', 'DOMESTIC' => '0'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent);
    $this->sources->recordMonth(['EXTRACTION' => '70', 'DOMESTIC' => '0'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent);
    ($this->bill)('1', 'North', '2026-09-01', '12');   // 12 m³ at KES 175
    ($this->bill)('2', 'South', '2026-09-01', '3');    // 3 m³ at KES 95
    ($this->bill)('3', 'North', '2026-10-01', '5');    // 5 m³ at KES 125
    // September's bills were issued in October and are past due; October's are not due yet.
    DB::table('bills')->where('billing_period', '2026-09-01')->update(['due_date' => '2026-10-20']);
    app(PaymentService::class)->recordAndAllocate(Customer::where('customer_number', 'CUS-WS1')->sole(), null, '2100.00', 'CASH', now(), $this->admin);

    $bands = app(WaterBalance::class)->usageBands(Carbon::parse('2026-09-01'));
    expect(collect($bands)->pluck('label')->all())->toBe(['0–4', '4–7', '7–11', '11–16', '16–21', '21+'])
        ->and(collect($bands)->pluck('bills')->all())->toBe([1, 0, 0, 1, 0, 0])
        ->and($bands[3]['title'])->toBe('11 to under 16 m³ (KES 175 per m³)');

    // October: 30 m³ pumped (70 − 40), 5 billed, so 25 m³ lost; worth 25 × KES 125 = KES 3,125 at the month's charge.
    $this->actingAs($this->admin)->get(route('admin.reports.water', ['month' => '2026-10']))->assertOk()
        ->assertSeeText('about KES 3,100 of water at this month\'s average of KES 125 per m³')
        ->assertSeeInOrder(['Bills paid, September', '88.1%'])   // 2,100 of 2,385: September is due
        ->assertSeeText('October so far: 0.0% (due by')
        ->assertSee('What the lost water cost, by month')->assertSee('Bills paid, by bill month');
});

it('matches the workbook water balance: September without a bulk meter, October with one', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '14544.0000']);
    // Workbook Source_Readings: borehole 14,544 → 16,514 → 18,061 → 20,106 (Jul–Sep), then +2,001 in October.
    foreach (['2026-07-01' => '16514', '2026-08-01' => '18061', '2026-09-01' => '20106'] as $period => $value) {
        $this->sources->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $this->agent);
    }
    ($this->bill)('1', 'North', '2026-09-01', '886.6245');
    $september = app(WaterBalance::class)->month(Carbon::parse('2026-09-01'));

    expect($september['extracted'])->toBe('2045.0000')
        ->and($september['billed'])->toBe('886.6245')
        ->and($september['totalLoss'])->toBe('1158.3755')
        ->and($september['nrw'])->toBe(56.6)
        ->and($september['distributionLoss'])->toBeNull();

    // October, as in the spreadsheet dashboard: extraction 2,001, domestic 0.1, bulk supply 1,243, billed 951.2777.
    SourceMeter::where('code', 'BULK_SUPPLY')->first()->update(['opening_reading' => '500.0000', 'installed_on' => '2026-10-01']);
    SourceMeter::where('code', 'BULK_SUPPLY_2')->first()->update(['installed_on' => '2026-11-01']); // not fitted yet: the first carries it all
    SourceMeter::where('code', 'DOMESTIC')->first()->update(['installed_on' => '2026-10-01']); // new meter, starting at 0
    $this->sources->recordMonth(['EXTRACTION' => '22107', 'DOMESTIC' => '0.1', 'BULK_SUPPLY' => '1743'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent);
    ($this->bill)('2', 'North', '2026-10-01', '951.2777');
    $october = app(WaterBalance::class)->month(Carbon::parse('2026-10-01'));

    expect($october['extracted'])->toBe('2001.0000')
        ->and($october['bulk'])->toBe('1243.0000')
        ->and($october['transmissionLoss'])->toBe('757.9000')
        ->and($october['distributionLoss'])->toBe('291.7223')
        ->and($october['totalLoss'])->toBe('1049.6223')
        ->and($october['nrw'])->toBe(52.5)
        ->and($october['warnings'])->toBe([]);
});

it('keeps source readings in order, once per month, and only after the meter was installed', function () {
    $this->sources->recordMonth(['EXTRACTION' => '100'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent);

    expect(fn () => $this->sources->recordMonth(['EXTRACTION' => '90'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent))
        ->toThrow(ValidationException::class, 'lower than the September 2026 reading')
        ->and(fn () => $this->sources->recordMonth(['EXTRACTION' => '150'], Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'), $this->agent))
        ->toThrow(ValidationException::class, 'higher than the September 2026 reading')
        ->and(fn () => $this->sources->recordMonth(['EXTRACTION' => '120'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent))
        ->toThrow(ValidationException::class, 'already has a reading for September 2026')
        ->and(fn () => $this->sources->recordMonth(['EXTRACTION' => '120'], Carbon::parse('2026-12-01'), Carbon::parse('2026-11-11'), $this->agent))
        ->toThrow(ValidationException::class, 'cannot be in the future');

    SourceMeter::where('code', 'BULK_SUPPLY')->first()->update(['installed_on' => '2026-10-15']);
    expect(fn () => $this->sources->recordMonth(['EXTRACTION' => '120', 'BULK_SUPPLY' => '10'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent))
        ->toThrow(ValidationException::class);

    // A failed multi-meter save writes nothing.
    expect(fn () => $this->sources->recordMonth(['EXTRACTION' => '130', 'DOMESTIC' => '-1'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent))
        ->toThrow(ValidationException::class);
    expect(SourceReading::count())->toBe(1);
});

it('lets only administrators correct a reading, keeping the original value and the reason', function () {
    $reading = $this->sources->recordMonth(['EXTRACTION' => '100'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent)->first();

    expect(fn () => $this->sources->correct($reading, '110', 'Misread digit', $this->agent))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->sources->correct($reading, '110', '  ', $this->admin))->toThrow(ValidationException::class);

    $this->sources->correct($reading, '110', 'Misread digit', $this->admin);
    $this->sources->correct($reading->fresh(), '105', 'Second look', $this->admin);

    expect($reading->fresh())
        ->reading_value->toBe('105.0000')
        ->original_value->toBe('100.0000')
        ->corrected_by->toBe($this->admin->id)
        ->correction_reason->toBe('Second look');
});

it('records source readings from the screen after a confirmation, for meter agents too', function () {
    $this->actingAs($this->agent)->get(route('readings.source'))->assertOk()->assertSee('Source meters')->assertSee('Borehole');
    $this->actingAs($this->agent)->get(route('admin.reports.water'))->assertForbidden();

    Livewire::actingAs($this->agent)->test('meter-readings.source-readings')
        ->set('month', '2026-10')->set('readOn', '2026-10-31')
        ->set('values.EXTRACTION', '2001')
        ->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-source-readings')
        ->call('save')->assertHasNoErrors()->assertSee('1 source reading saved for October 2026.')
        ->assertDontSee('opening reading');  // administrator-only settings

    expect(SourceReading::sole())->reading_value->toBe('2001.0000')->recorded_by->toBe($this->agent->id);
});

it('shows the water statistics with charts, data tables and the month\'s money', function () {
    // New meters starting at 0 (with an install date, so their first month is a real volume).
    SourceMeter::query()->whereIn('code', ['EXTRACTION', 'DOMESTIC'])->update(['installed_on' => '2026-10-01']);
    $this->sources->recordMonth(['EXTRACTION' => '2001', 'DOMESTIC' => '0.1'], Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), $this->agent);
    ($this->bill)('1', 'North', '2026-10-01', '12');
    ($this->bill)('2', 'South', '2026-10-01', '3');
    app(PaymentService::class)->recordAndAllocate(Customer::where('customer_number', 'CUS-WS1')->sole(), null, '1200.00', 'CASH', now(), $this->admin);

    $this->actingAs($this->admin)->get(route('admin.reports.water', ['month' => '2026-10']))->assertOk()
        ->assertSee('Water statistics')
        ->assertSeeInOrder(['Water extracted', '2,001.0 m³', 'Billed to households', '15.0 m³', 'Non-revenue water', '99.2%', 'High'])
        ->assertSeeInOrder(['Bills paid', '80.0%', '1 of 2 paid in full'])
        ->assertSee('Where the water went in October 2026')
        ->assertSee('Extracted and billed, last 1 month')
        ->assertSeeInOrder(['Water billed by zone', 'North', '12.0 m³', 'South', '3.0 m³'])
        ->assertSeeInOrder(['How much households used', '0–5', '10–15']) // a flat-rate tariff: the fixed bands
        ->assertSee('Show as a table');

    // With no source readings at all, the page explains what to do instead of showing empty loss figures.
    SourceReading::query()->delete();
    $this->actingAs($this->admin)->get(route('admin.reports.water', ['month' => '2026-10']))->assertOk()
        ->assertSee('No source meter readings yet');
});

it('picks clean axis ticks and readable numbers', function () {
    expect(ChartScale::axis(2045))->toBe(['max' => 2500.0, 'ticks' => [0.0, 500.0, 1000.0, 1500.0, 2000.0, 2500.0]])
        ->and(ChartScale::axis(0)['max'])->toBe(1.0)
        ->and(ChartScale::format(184615, 'kes', true))->toBe('KES 184.6K')
        ->and(ChartScale::format(52.4555, 'pct'))->toBe('52.5%')
        ->and(ChartScale::format(null, 'm3'))->toBe('—')
        ->and(ChartScale::tick(25000, 'kes'))->toBe('25K');
});

it('opens on the latest month whose reading round is done, not a half-read one', function () {
    config(['billing.reading_cutoff_day' => 25]);
    ($this->bill)('D1', 'North', '2026-09-01', '10');
    // October is still being read on 11 Nov (meters are read early in the following month): one meter so far.
    $customer = Customer::create(['customer_number' => 'CUS-WSD2', 'name' => 'Household D2', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CON-WSD2', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => 'North']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-WSD2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-02'), '2', $this->admin);

    expect(app(WaterBalance::class)->latestMonthWithData()->format('Y-m'))->toBe('2026-09');
    $this->actingAs($this->admin);
    Livewire::test('admin.reports.water-statistics')->assertSet('month', '2026-09');
    Livewire::test('admin.reports.water-statistics')->set('month', '2026-10')->assertSee('October 2026 is still being read');

    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    expect(app(WaterBalance::class)->latestMonthWithData()->format('Y-m'))->toBe('2026-10');
});

it('leaves voided bills out, as the finance reports do', function () {
    ($this->bill)('V1', 'North', '2026-09-01', '10');
    ($this->bill)('V2', 'South', '2026-09-01', '30');
    Bill::query()->whereHas('connection', fn ($q) => $q->where('zone', 'South'))->update(['status' => 'VOID']);
    $wb = app(WaterBalance::class);

    expect($wb->month(Carbon::parse('2026-09-01'))['billed'])->toBe('10.0000')
        ->and($wb->billing(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-01'))[0]['bills'])->toBe(1)
        ->and(collect($wb->byZone(Carbon::parse('2026-09-01')))->pluck('zone')->all())->toBe(['North'])
        ->and(array_sum(array_column($wb->usageBands(Carbon::parse('2026-09-01')), 'bills')))->toBe(1);
});

it('warns when more water was billed than pumped, instead of calling it good', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '1000.0000']);
    $this->sources->recordMonth(['EXTRACTION' => '1100'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent);
    ($this->bill)('N1', 'North', '2026-09-01', '300');

    $september = app(WaterBalance::class)->month(Carbon::parse('2026-09-01'));
    expect($september['nrw'])->toBeLessThan(0)
        ->and($september['warnings'])->toContain('More water was billed than was pumped (after the homestead\'s use): check the borehole and homestead readings, and any estimated bills.');

    $this->actingAs($this->admin);
    Livewire::test('admin.reports.water-statistics')->set('month', '2026-09')
        ->assertSeeText('More water was billed than was pumped', escape: false)->assertSee('Check readings')->assertDontSee('>Good<', escape: false);
});

it('says how far each month can be trusted: firm, or provisional with the reasons', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '1000.0000']);
    foreach (['2026-07-01' => '1100', '2026-08-01' => '1200', '2026-09-01' => '1300'] as $period => $value) {
        $this->sources->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $this->agent);
    }
    // July and August: the one household billed from real readings. September: a second household is
    // connected but not billed yet.
    ($this->bill)('1', 'North', '2026-07-01', '60');
    $balance = app(WaterBalance::class);
    $july = $balance->month(Carbon::parse('2026-07-01'));
    expect($july['confidence'])->toBe('firm')->and($july['coverage'])->toBe(100.0)->and($july['reasons'])->toBe([])
        ->and($july['billedMeasured'])->toBe('60.0000')->and($july['billedEstimated'])->toBe('0.0000');

    ($this->bill)('2', 'North', '2026-06-01', '30'); // connected, last billed in June
    $september = $balance->month(Carbon::parse('2026-09-01'));
    expect($september['confidence'])->toBeNull() // no household bills for September yet: nothing to set against pumping
        ->and($september['connectionsExpected'])->toBe(2);

    $july = $balance->month(Carbon::parse('2026-07-01'));
    expect($july['confidence'])->toBe('provisional')->and($july['coverage'])->toBe(50.0)
        ->and($july['reasons'])->toContain('1 of 2 connections billed for this month so far.');

    $this->actingAs($this->admin);
    Livewire::test('admin.reports.water-statistics')->set('month', '2026-07')
        ->assertSee('Provisional figures for July 2026')->assertSee('1 of 2 connections billed (50');
});

it('gives a 3-month non-revenue water figure once three months are known', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '0.0000', 'installed_on' => '2026-07-01']);
    foreach (['2026-07-01' => '100', '2026-08-01' => '200', '2026-09-01' => '300'] as $period => $value) {
        $this->sources->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $this->agent);
    }
    ($this->bill)('1', 'North', '2026-07-01', '80');
    ($this->bill)('2', 'North', '2026-08-01', '60');
    ($this->bill)('3', 'North', '2026-09-01', '70');

    [$july, $august, $september] = app(WaterBalance::class)->months(Carbon::parse('2026-07-01'), Carbon::parse('2026-09-01'));
    expect($july['nrw3'])->toBeNull()->and($august['nrw3'])->toBeNull()
        // (300 pumped - 210 billed) / 300
        ->and($september['nrw3'])->toBe(30.0);
});

it('keeps every correction of a source reading, not only the first value and the latest', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '1000.0000']);
    $reading = $this->sources->recordMonth(['EXTRACTION' => '1100'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $this->agent)[0] ?? SourceReading::query()->sole();
    $this->sources->correct($reading, '1110', 'Misread the dial', $this->admin);
    $this->sources->correct($reading->fresh(), '1105', 'Checked again', $this->admin);

    $changes = Activity::query()->where('subject_type', 'SourceReading')->where('action', 'updated')->orderBy('id')->get()
        ->map(fn ($entry) => $entry->changes['reading_value'] ?? null)->all();
    expect($changes)->toBe([['1100.0000', '1110.0000'], ['1110.0000', '1105.0000']]);
});

it('leads a chart section with its period, unit and one plain sentence', function () {
    $html = Blade::render('<x-ui.takeaway period="October 2026" unit="m³">18% never billed in October.</x-ui.takeaway>');

    expect($html)->toContain('October 2026 · m³')->toContain('18% never billed in October.');
});

it('takes a meter\'s first reading as its starting point when it has no opening reading', function () {
    // The live borehole: opening reading 0, no install date, first reading its lifetime count (June 2026).
    foreach (['2026-06-01' => '14544', '2026-07-01' => '16514', '2026-08-01' => '18061'] as $period => $value) {
        $this->sources->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $this->agent);
    }

    [$june, $july, $august] = app(WaterBalance::class)->months(Carbon::parse('2026-06-01'), Carbon::parse('2026-08-01'));

    expect($june['extracted'])->toBeNull()
        ->and($june['warnings'])->toContain('This is the borehole meter\'s first reading, its starting point: its water is counted from next month.')
        ->and($july['extracted'])->toBe('1970.0000')
        ->and($august['extracted'])->toBe('1547.0000');
});

it('counts no water lost before the first month billed, though the first bills cover earlier months', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '0.0000', 'installed_on' => '2026-07-01']);
    foreach (['2026-07-01' => '100', '2026-08-01' => '200', '2026-09-01' => '300', '2026-10-01' => '400'] as $period => $value) {
        $this->sources->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->endOfMonth(), $this->agent);
    }
    // Go-live in September: the first bill covers July to September (from the opening reading).
    ($this->bill)('1', 'North', '2026-09-01', '240');
    Bill::query()->update(['months_covered' => 3]);
    ($this->bill)('2', 'North', '2026-10-01', '80');

    [$july, $august, $september, $october] = app(WaterBalance::class)->months(Carbon::parse('2026-07-01'), Carbon::parse('2026-10-01'));

    expect($july['nrw'])->toBeNull()->and($august['nrw'])->toBeNull()
        ->and($september['billed'])->toBe('240.0000')          // all of the first bill, not 80 of it
        // September: 100 m³ pumped (300 - 200), all 240 m³ of the first bill set against it, so no loss is
        // claimed from water the bill spread over months before go-live.
        ->and($september['hasBills'])->toBeTrue()
        ->and($october['nrw3'])->toBeNull();                    // July and August are not known months
});
