<?php

use App\Health\DataHealth;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\FinancialReports;
use App\Queries\TariffSimulation;
use App\Services\BillingService;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use App\Services\TariffService;
use App\Support\BillPrintout;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// The billing engine, part 1 (owner's choice, 3 Dec 2026): step-by-step bands and a minimum charge a month.
// Worked by hand on Belbur's real bands: 0–3.9999 @ 95, 4–6.9999 @ 125, 7–10.9999 @ 155, 11–15.9999 @ 175,
// 16–20.9999 @ 195, 21+ @ 225; standing fee 200.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.bill_issued' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->bands = [
        ['min_consumption' => '0', 'max_consumption' => '3.9999', 'rate_per_m3' => '95'],
        ['min_consumption' => '4', 'max_consumption' => '6.9999', 'rate_per_m3' => '125'],
        ['min_consumption' => '7', 'max_consumption' => '10.9999', 'rate_per_m3' => '155'],
        ['min_consumption' => '11', 'max_consumption' => '15.9999', 'rate_per_m3' => '175'],
        ['min_consumption' => '16', 'max_consumption' => '20.9999', 'rate_per_m3' => '195'],
        ['min_consumption' => '21', 'max_consumption' => null, 'rate_per_m3' => '225'],
    ];
    $this->tariff = fn (string $mode = 'STEPPED', ?string $minimum = null, string $from = '2026-01-01', array $levies = []) => app(TariffService::class)
        ->create('Engine', Carbon::parse($from), null, '200', 15, $this->bands, $this->admin, 'DOMESTIC', $mode, $minimum, $levies);
    $this->charge = fn (TariffSchedule $tariff, string $used, int $months = 1) => app(BillingService::class)
        ->calculateForTariff($tariff, '100', (string) (100 + (float) $used), null, $months);
});

it('charges each band only its own part, step by step', function () {
    $bill = ($this->charge)(($this->tariff)(), '15');

    // 4 × 95 + 3 × 125 + 4 × 155 + 4 × 175 = 380 + 375 + 620 + 700.
    expect($bill['consumption_charge'])->toBe('2075.00')
        ->and($bill['total_charges'])->toBe('2275.00')
        ->and($bill['rate_per_m3'])->toBe('175.00') // the highest band reached
        ->and(array_column($bill['water_bands'], 'charge'))->toBe(['380.00', '375.00', '620.00', '700.00'])
        ->and(array_column($bill['water_bands'], 'm3'))->toBe(['4.0000', '3.0000', '4.0000', '4.0000'])
        ->and($bill['water_bands'][3])->toMatchArray(['from' => '11.0000', 'to' => '16.0000', 'rate' => '175.00']);
});

it('charges the same 15 m³ at the top band rate on a whole-band tariff, as before', function () {
    $bill = ($this->charge)(($this->tariff)('WHOLE'), '15');

    expect($bill['consumption_charge'])->toBe('2625.00')->and($bill['water_bands'])->toBeNull()->and($bill['minimum_top_up'])->toBe('0.00');
});

it('fills a band exactly at its edge, and reaches the open top band', function () {
    $tariff = ($this->tariff)();
    expect(array_column(($this->charge)($tariff, '4')['water_bands'], 'charge'))->toBe(['380.00'])
        ->and(($this->charge)($tariff, '4.0001')['consumption_charge'])->toBe('380.01') // 0.0001 × 125 = 0.0125, to the cent
        // 4×95 + 3×125 + 4×155 + 5×175 + 5×195 + 4×225 = 380+375+620+875+975+900.
        ->and(($this->charge)($tariff, '25')['consumption_charge'])->toBe('4125.00')
        ->and(($this->charge)($tariff, '25')['water_bands'][5])->toMatchArray(['from' => '21.0000', 'to' => null, 'm3' => '4.0000']);
});

it('widens every band by the months a bill covers', function () {
    // Two months, 30 m³: bands 0–8, 8–14, 14–22, 22–32 → 8×95 + 6×125 + 8×155 + 8×175 = 760 + 750 + 1240 + 1400.
    $bill = ($this->charge)(($this->tariff)(), '30', 2);

    expect($bill['consumption_charge'])->toBe('4150.00')->and($bill['standing_fee'])->toBe('400.00')
        ->and(array_column($bill['water_bands'], 'from'))->toBe(['0.0000', '8.0000', '14.0000', '22.0000']);
});

it('tops a small bill up to the minimum charge, for each month it covers, as its own line', function () {
    $tariff = ($this->tariff)('WHOLE', '300');
    // 0.5 m³ × 95 = 47.50, plus 200 standing: 247.50, topped up by 52.50 to 300.
    $one = ($this->charge)($tariff, '0.5');
    expect($one['minimum_top_up'])->toBe('52.50')->and($one['total_charges'])->toBe('300.00');
    // Two months: at least 600; 47.50 + 400 is 447.50, topped up by 152.50.
    expect(($this->charge)($tariff, '0.5', 2)['minimum_top_up'])->toBe('152.50');
    // Above the minimum: nothing added. No water at all: the standing fee, topped up.
    expect(($this->charge)($tariff, '2')['minimum_top_up'])->toBe('0.00')
        ->and(($this->charge)($tariff, '0')['total_charges'])->toBe('300.00');
});

it('bills no water on a stepped tariff with no bands, and the standing fee', function () {
    $bill = ($this->charge)(($this->tariff)(), '0');

    expect($bill['water_bands'])->toBe([])->and($bill['consumption_charge'])->toBe('0.00')->and($bill['total_charges'])->toBe('200.00')
        ->and($bill['rate_per_m3'])->toBe('95.00');
});

it('refuses a stepped tariff whose bands do not start at 0, a minimum of 0, and an unknown band mode', function () {
    // (Every tariff's bands must cover all water from 0, so a stepped tariff can never leave the first m³ unpriced.)
    $this->bands[0]['min_consumption'] = '1';
    expect(fn () => ($this->tariff)())->toThrow(ValidationException::class, 'contiguously from zero');
    $this->bands[0]['min_consumption'] = '0';
    expect(fn () => ($this->tariff)('WHOLE', '0'))->toThrow(ValidationException::class, 'more than 0')
        ->and(fn () => ($this->tariff)('SOMETIMES'))->toThrow(ValidationException::class, 'how the bands charge');
});

it('keeps the bands and top-up on a real bill, prints them, and recalculates them on a correction', function () {
    ($this->tariff)('STEPPED', '300');
    $customer = Customer::create(['customer_number' => 'ENG-1', 'name' => 'Engine Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'ENG-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'ENG-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
    $bill = app(ReadingService::class)->record($meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '108', $this->admin);

    // 8 m³: 4×95 + 3×125 + 1×155 = 380 + 375 + 155 = 910; + 200.
    expect($bill->consumption_charge)->toBe('910.00')->and($bill->total_charges)->toBe('1110.00')
        ->and(array_column($bill->water_bands, 'charge'))->toBe(['380.00', '375.00', '155.00']);
    $printed = BillPrintout::of(['bill' => $bill, 'paid' => '0.00', 'outstanding' => '1110.00', 'accountBalance' => '1110.00']);
    expect($printed['water_line'])->toBe('Water: 8 m³, band by band')
        ->and(array_column($printed['water_bands'], 'line'))->toBe(['4 m³ (0 to 4 m³) × KES 95.00/m³', '3 m³ (4 to 7 m³) × KES 125.00/m³', '1 m³ (7 to 11 m³) × KES 155.00/m³'])
        ->and($printed['minimum_line'])->toBeNull();

    // Corrected to 100.5: 0.5 × 95 = 47.50 + 200 = 247.50, topped up to the minimum 300.
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '100.5', $this->admin, 'Misread dial');
    $bill = Bill::query()->findOrFail($bill->id);
    expect($bill->minimum_top_up)->toBe('52.50')->and($bill->total_charges)->toBe('300.00')
        ->and(BillPrintout::of(['bill' => $bill, 'paid' => '0.00', 'outstanding' => '300.00', 'accountBalance' => '300.00'])['minimum_line'])
        ->toBe('Minimum charge (bills are at least KES 300.00 a month)');
});

it('does not take a correctly calculated stepped or topped-up bill for a software fault', function () {
    ($this->tariff)('STEPPED', '1500');
    $customer = Customer::create(['customer_number' => 'ENG-2', 'name' => 'Engine Two', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'ENG-CON-2', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'ENG-M-2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
    $bill = app(ReadingService::class)->record($meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '108', $this->admin);
    $check = app(DataHealth::class)->get('bill_reading_mismatch');

    expect($bill->minimum_top_up)->toBe('390.00')->and($check->query()->count())->toBe(0);
    // A band charge altered behind the app's back is found.
    $bill->update(['water_bands' => [...array_slice($bill->water_bands, 0, 2), ['from' => '7.0000', 'to' => '11.0000', 'm3' => '1.0000', 'rate' => '155.00', 'charge' => '1.00']]]);
    expect($check->query()->pluck('record_id')->all())->toBe([$bill->id]);
});

it('creates a step-by-step tariff with a minimum charge from the Tariffs page, and lists them', function () {
    Livewire\Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->set('name', 'Stepped 2027')->set('effectiveFrom', '2027-01-01')
        ->set('bandMode', 'STEPPED')->set('minimumCharge', '300')
        ->call('createTariff')->assertHasNoErrors()
        ->assertSee('Bands step by step')->assertSee('minimum');
    $tariff = TariffSchedule::query()->where('name', 'Stepped 2027')->sole();
    expect($tariff->band_mode)->toBe('STEPPED')->and($tariff->minimum_charge)->toBe('300.00');

    // An empty minimum is none; a negative one is refused before saving.
    Livewire\Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->set('name', 'Bad')->set('effectiveFrom', '2028-01-01')->set('minimumCharge', '-5')
        ->call('createTariff')->assertHasErrors(['minimumCharge']);
});

it('starts Try a change from the tariff in force, with its band mode and minimum', function () {
    ($this->tariff)('STEPPED', '300');

    expect(app(TariffSimulation::class)->inForce('DOMESTIC'))
        ->toMatchArray(['band_mode' => 'STEPPED', 'minimum_charge' => '300.00']);
});

// Part 2: levies, each a percentage of the water charge only, as its own line.

it('charges each levy as a percentage of the water charge, to the cent, on its own line', function () {
    $tariff = ($this->tariff)('STEPPED', null, '2026-01-01', [['name' => 'Sewerage levy', 'percent' => '10'], ['name' => 'Conservation levy', 'percent' => '2.5']]);
    $bill = ($this->charge)($tariff, '15');

    // Water 2,075.00: 10% = 207.50; 2.5% = 51.875, halves away from zero, 51.88. Not on the 200 standing fee.
    expect($bill['levies'])->toBe([
        ['name' => 'Sewerage levy', 'percent' => '10.0000', 'amount' => '207.50'],
        ['name' => 'Conservation levy', 'percent' => '2.5000', 'amount' => '51.88'],
    ])->and($bill['levies_total'])->toBe('259.38')->and($bill['total_charges'])->toBe('2534.38');
});

it('leaves levies off the standing fee and the minimum top-up', function () {
    $tariff = ($this->tariff)('WHOLE', '300', '2026-01-01', [['name' => 'Sewerage levy', 'percent' => '10']]);
    // 0.5 m³ × 95 = 47.50 + 200 = 247.50, topped up by 52.50 to 300; the levy is 10% of 47.50 only: 4.75.
    $bill = ($this->charge)($tariff, '0.5');
    expect($bill['minimum_top_up'])->toBe('52.50')->and($bill['levies_total'])->toBe('4.75')->and($bill['total_charges'])->toBe('304.75');
});

it('adds no levies on a tariff without them', function () {
    $plain = ($this->charge)(($this->tariff)('WHOLE'), '15');

    expect($plain['levies'])->toBeNull()->and($plain['levies_total'])->toBe('0.00')->and($plain['total_charges'])->toBe('2825.00');
});

it('refuses more than five levies, a levy named twice, and a levy of 0% or over 100%, and drops empty rows', function () {
    $levy = fn (string $name, string $percent = '5') => ['name' => $name, 'percent' => $percent];
    expect(fn () => ($this->tariff)('WHOLE', null, '2026-01-01', array_map($levy, ['A', 'B', 'C', 'D', 'E', 'F'])))->toThrow(ValidationException::class, 'at most five')
        ->and(fn () => ($this->tariff)('WHOLE', null, '2026-01-01', [$levy('Sewerage'), $levy('sewerage')]))->toThrow(ValidationException::class, 'its own name')
        ->and(fn () => ($this->tariff)('WHOLE', null, '2026-01-01', [$levy('Sewerage', '0')]))->toThrow(ValidationException::class, 'more than 0%')
        ->and(fn () => ($this->tariff)('WHOLE', null, '2026-01-01', [$levy('Sewerage', '100.0001')]))->toThrow(ValidationException::class, 'at most 100%');
    $tariff = ($this->tariff)('WHOLE', null, '2026-01-01', [['name' => '', 'percent' => ''], $levy('Sewerage', '7.5')]);
    expect($tariff->levies->map->only(['name', 'percent', 'position'])->all())->toBe([['name' => 'Sewerage', 'percent' => '7.5000', 'position' => 1]]);
});

it('keeps, prints, checks and recalculates a real bill\'s levies, and reports them by month', function () {
    ($this->tariff)('STEPPED', null, '2026-01-01', [['name' => 'Sewerage levy', 'percent' => '10']]);
    $customer = Customer::create(['customer_number' => 'ENG-3', 'name' => 'Engine Three', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'ENG-CON-3', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $meter = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'ENG-M-3', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '100.0000', 'created_by' => $this->admin->id]);
    // 8 m³: water 910.00, levy 91.00, + 200 standing.
    $bill = app(ReadingService::class)->record($meter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-28'), '108', $this->admin);
    expect($bill->levies_total)->toBe('91.00')->and($bill->total_charges)->toBe('1201.00');
    expect(BillPrintout::of(['bill' => $bill, 'paid' => '0.00', 'outstanding' => '1201.00', 'accountBalance' => '1201.00'])['levies'])
        ->toBe([['line' => 'Sewerage levy (10% of the water charge)', 'amount' => 'KES 91.00']]);

    $check = app(DataHealth::class)->get('bill_reading_mismatch');
    expect($check->query()->count())->toBe(0);
    // A levy amount altered, or a levy dropped, is a fault.
    $bill->update(['levies' => [['name' => 'Sewerage levy', 'percent' => '10.0000', 'amount' => '90.00']], 'levies_total' => '90.00', 'total_charges' => '1200.00']);
    expect($check->query()->pluck('record_id')->all())->toBe([$bill->id]);
    $bill->update(['levies' => null, 'levies_total' => '0.00', 'total_charges' => '1110.00']);
    expect($check->query()->pluck('record_id')->all())->toBe([$bill->id]);

    // A correction works the levy out again (and puts it back): 10 m³ = 380 + 375 + 465 = 1,220; levy 122.
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '110', $this->admin, 'Misread dial');
    $bill = Bill::query()->findOrFail($bill->id);
    expect($bill->levies_total)->toBe('122.00')->and($bill->total_charges)->toBe('1542.00')->and($check->query()->count())->toBe(0);

    // The finance report: the month's water bills, of which levies.
    $month = collect(app(FinancialReports::class)->billingAndCollections(1))->last();
    expect($month['levies'])->toBe('122.00')->and($month['water'])->toBe('1542.00');
});

it('adds levies on the Tariffs page', function () {
    Livewire\Livewire::actingAs($this->admin)->test('admin.billing.tariffs')
        ->set('name', 'Levied 2027')->set('effectiveFrom', '2027-01-01')
        ->call('addLevy')->set('levies.0.name', 'Sewerage levy')->set('levies.0.percent', '10')
        ->call('createTariff')->assertHasNoErrors()->assertSee('Sewerage levy 10%');
    expect(TariffSchedule::query()->where('name', 'Levied 2027')->sole()->levies->pluck('name')->all())->toBe(['Sewerage levy']);
});
