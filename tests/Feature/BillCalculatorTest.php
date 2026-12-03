<?php

use App\Models\User;
use App\Services\TariffService;
use Carbon\Carbon;
use Livewire\Livewire;

// Billing → Bill calculator: the tariffs in force, for working a bill out in the browser (bill-calculator.js).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
});

it('gives the page each category\'s tariff in force, with everything a bill needs', function () {
    app(TariffService::class)->create('Domestic 2026', Carbon::parse('2026-01-01'), null, '200', 15,
        [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '100']], $this->admin, 'DOMESTIC', 'STEPPED', '300',
        [['name' => 'Sewerage levy', 'percent' => '10']], '2', 7);

    Livewire::actingAs($this->admin)->test('admin.billing.bill-calculator')->assertOk()
        ->assertViewHas('tariffs', fn (array $tariffs): bool => array_keys($tariffs) === ['DOMESTIC']
            && $tariffs['DOMESTIC']['label'] === 'Domestic' && $tariffs['DOMESTIC']['band_mode'] === 'STEPPED'
            && $tariffs['DOMESTIC']['minimum_charge'] === '300.00' && $tariffs['DOMESTIC']['early_discount_percent'] === '2.0000'
            && $tariffs['DOMESTIC']['early_discount_days'] === 7 && $tariffs['DOMESTIC']['levies'] === [['name' => 'Sewerage levy', 'percent' => '10.0000']]);
});

it('says so when no tariff is in force', function () {
    Livewire::actingAs($this->admin)->test('admin.billing.bill-calculator')->assertSee('No tariff is in force yet');
});

it('is for office staff only, and listed under Billing', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.billing.calculator'))->assertForbidden();

    $this->actingAs($this->admin)->get(route('admin.billing.tariffs'))->assertOk()->assertSee(route('admin.billing.calculator'), false);
});
