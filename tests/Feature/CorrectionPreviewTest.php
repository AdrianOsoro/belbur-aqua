<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\MeterReadingCorrectionService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

// Before a reading is corrected, the confirmation shows each bill that changes, before and after,
// and the explanation matches the current money rules (FINANCIAL-SAFETY.md → Billing corrections).

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'Preview', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $customer = Customer::create(['customer_number' => 'CP-1', 'name' => 'Preview Customer', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CP-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'CP-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    // 10 m³ a month: each bill KES 600 (100 standing + 10 × 50).
    foreach (['2026-07-01' => '10', '2026-08-01' => '20', '2026-09-01' => '30'] as $month => $value) {
        app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->addDays(20), $value, $this->admin);
    }
    $this->august = MeterReading::query()->whereDate('billing_period', '2026-08-01')->sole();
});

it('previews the changed bill and the next month\'s, exactly as the correction applies them', function () {
    $preview = app(MeterReadingCorrectionService::class)->previewBills($this->august, '18');

    expect($preview)->toBe([
        ['bill_id' => $this->august->bill->id, 'bill_number' => $this->august->bill->bill_number, 'month' => 'August 2026', 'before' => '600.00', 'after' => '500.00'],
        ['bill_id' => (int) Bill::query()->whereDate('billing_period', '2026-09-01')->value('id'), 'bill_number' => Bill::query()->whereDate('billing_period', '2026-09-01')->value('bill_number'), 'month' => 'September 2026', 'before' => '600.00', 'after' => '700.00'],
    ]);

    app(MeterReadingCorrectionService::class)->correct($this->august, '18', $this->admin, 'Misread digit');
    expect(Bill::query()->orderBy('billing_period')->pluck('total_charges')->all())->toBe(['600.00', '500.00', '700.00']);
});

it('shows the bill changes and the current money rules on the confirmation', function () {
    Livewire::test('admin.readings.correct-reading')->call('selectReading', $this->august->id)
        ->assertDontSee('will become unallocated customer credit')
        ->set('correctedValue', '18')->set('reason', 'Misread digit')
        ->call('review')->assertHasNoErrors()->assertDispatched('modal-show', name: 'confirm-correction')
        ->assertSee('August 2026')->assertSee('September 2026')->assertSee('500.00')->assertSee('700.00')
        ->assertSeeText("first pays the customer's other unpaid charges", escape: false);
});
