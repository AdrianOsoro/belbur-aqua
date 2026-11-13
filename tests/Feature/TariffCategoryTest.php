<?php

use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\User;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\DataHealthService;
use App\Services\ReadingService;
use App\Services\TariffService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    app(TariffService::class)->create('Domestic 2026', Carbon::parse('2026-01-01'), null, '100', 15, [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '100']], $this->admin);
    $this->connection = function (string $category) {
        $customer = Customer::create(['customer_number' => 'TC-'.$category, 'name' => 'Tariff '.$category, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => 'TC-CON-'.$category, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01', 'tariff_category' => $category]);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'TC-M-'.$category, 'status' => 'INSTALLED'])->id, 'installed_at' => '2026-01-01', 'initial_reading' => '0', 'created_by' => $this->admin->id]);
    };
});

it('bills each connection on its own category\'s tariff', function () {
    app(TariffService::class)->create('Commercial 2026', Carbon::parse('2026-01-01'), null, '500', 10, [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '150']], $this->admin, 'COMMERCIAL');
    $home = ($this->connection)('DOMESTIC');
    $shop = ($this->connection)('COMMERCIAL');

    $homeBill = app(ReadingService::class)->record($home, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '10', $this->admin);
    $shopBill = app(ReadingService::class)->record($shop, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '10', $this->admin);

    expect((string) $homeBill->total_charges)->toBe('1100.00')->and((string) $shopBill->total_charges)->toBe('2000.00')
        ->and($shopBill->due_date->toDateString())->toBe('2026-11-25'); // issued 15 Nov + the commercial tariff's 10 days
});

it('refuses to bill a category without a tariff rather than using the domestic one', function () {
    $kiosk = ($this->connection)('KIOSK');

    expect(fn () => app(ReadingService::class)->record($kiosk, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '10', $this->admin))
        ->toThrow(ValidationException::class, 'No water kiosk tariff');
    $references = collect(app(DataHealthService::class)->findings('tariff_gap', 50)->items())->pluck('reference')->all();
    expect($references)->toContain('November 2026 (Kiosk)');
});

it('lets tariff periods overlap across categories but not within one', function () {
    app(TariffService::class)->create('Commercial', Carbon::parse('2026-01-01'), null, '0', 10, [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '150']], $this->admin, 'COMMERCIAL');
    expect(fn () => app(TariffService::class)->create('Commercial again', Carbon::parse('2026-06-01'), null, '0', 10, [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '150']], $this->admin, 'COMMERCIAL'))
        ->toThrow(ValidationException::class);
});

it('creates a commercial tariff and switches a connection to it from the screens', function () {
    Livewire::test('admin.billing.tariffs')->assertSee('Domestic');
    $installation = ($this->connection)('DOMESTIC');
    // No commercial tariff yet: the change is refused, or every reading would fail to bill.
    expect(fn () => app(CustomerConnectionLifecycleService::class)->updateConnectionDetails($installation->connection, null, null, $this->admin, 'COMMERCIAL'))
        ->toThrow(ValidationException::class, 'There is no commercial tariff');

    app(TariffService::class)->create('Commercial', Carbon::parse('2026-01-01'), null, '300.00', 15,
        [['min_consumption' => '0', 'max_consumption' => null, 'rate_per_m3' => '150']], $this->admin, 'COMMERCIAL');
    app(CustomerConnectionLifecycleService::class)->updateConnectionDetails($installation->connection, null, null, $this->admin, 'COMMERCIAL');
    expect($installation->connection->fresh()->tariff_category)->toBe('COMMERCIAL');
});
