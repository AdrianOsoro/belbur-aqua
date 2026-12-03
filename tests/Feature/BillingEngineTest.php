<?php

use App\Health\DataHealth;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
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
    $this->tariff = fn (string $mode = 'STEPPED', ?string $minimum = null, string $from = '2026-01-01') => app(TariffService::class)
        ->create('Engine', Carbon::parse($from), null, '200', 15, $this->bands, $this->admin, 'DOMESTIC', $mode, $minimum);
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
