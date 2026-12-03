<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\ReadingService;
use Carbon\Carbon;

// Tariffs → Try a change: the data it works from (the arithmetic is tested in tests/Browser/tariff-simulator.spec.js).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 09:00:00', 'Africa/Nairobi'));
    config(['billing.reading_cutoff_day' => 25, 'sms.send.payment_received' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Domestic 2026', 'effective_from' => '2026-01-01', 'standing_fee' => 50, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => '13.9999', 'rate_per_m3' => 100]);
    $tariff->brackets()->create(['min_consumption' => 14, 'max_consumption' => null, 'rate_per_m3' => 150]);
    $customer = Customer::create(['customer_number' => 'SIM-1', 'name' => 'Sim Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'SIM-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2025-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'SIM-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2025-01-01', 'initial_reading_on' => null, 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    foreach (['2026-03' => '8', '2026-08' => '20', '2026-09' => '30', '2026-10' => '42'] as $month => $value) {
        app(ReadingService::class)->record($installation, Carbon::parse($month.'-01'), Carbon::parse($month.'-28'), $value, $this->admin);
    }
});

it('gives the last months\' bills of a category and the tariff in force to start from', function () {
    Bill::query()->whereDate('billing_period', '2026-09-01')->update(['status' => 'VOID']);

    $data = $this->actingAs($this->admin)->getJson(route('admin.billing.tariffs.try.data', ['category' => 'DOMESTIC']))->assertOk()->json();

    expect($data['tariff'])->toBe(['name' => 'Domestic 2026', 'standing_fee' => '50.00', 'band_mode' => 'WHOLE', 'minimum_charge' => null, 'early_discount_percent' => null, 'early_discount_days' => null, 'levies' => [], 'brackets' => [
        ['min' => '0.0000', 'max' => '13.9999', 'rate' => '100.00'], ['min' => '14.0000', 'max' => null, 'rate' => '150.00'],
    ]])
        // October's round now: May to October. March is too old; September was voided.
        ->and(collect($data['bills'])->pluck('period')->all())->toBe(['2026-08-01', '2026-10-01'])
        ->and($data['bills'][1])->toMatchArray(['previous' => '30.0000', 'current' => '42.0000', 'months' => 1, 'charged' => '1250.00', 'connection' => 'SIM-CON-1']);

    $this->actingAs($this->admin)->getJson(route('admin.billing.tariffs.try.data', ['category' => 'KIOSK']))->assertOk()->assertJson(['tariff' => null, 'bills' => []]);
    $this->actingAs($this->admin)->getJson(route('admin.billing.tariffs.try.data', ['category' => 'NOPE']))->assertNotFound();
});

it('is for administrators only, and is reached from the Tariffs page', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.billing.tariffs.try'))->assertForbidden();
    $this->actingAs($agent)->getJson(route('admin.billing.tariffs.try.data'))->assertForbidden();

    $this->actingAs($this->admin)->get(route('admin.billing.tariffs'))->assertSee(route('admin.billing.tariffs.try'));
    $this->actingAs($this->admin)->get(route('admin.billing.tariffs.try'))->assertOk()->assertSee('Try a tariff change')->assertSee('belburTariffSimulator');
});
