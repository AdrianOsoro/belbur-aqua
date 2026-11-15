<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillTextInbox;
use App\Services\ConsumptionCheck;
use App\Services\ReadingService;
use Carbon\Carbon;

/*
 * One rule for every place a billing reading is typed (ConsumptionCheck), and the bill-text inbox comparing a
 * catch-up bill with the usual use for as many months.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.bill_issued' => false]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'CC', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $customer = Customer::create(['customer_number' => 'CC-1', 'name' => 'Check Customer', 'status' => 'ACTIVE', 'phone' => '0712345678']);
    $connection = Connection::create(['connection_number' => 'CC-CON-1', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $this->installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'CC-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $this->read = fn (string $month, string $value): ?Bill => app(ReadingService::class)->record($this->installation, Carbon::parse($month), Carbon::parse($month)->addDays(27), $value, $this->admin);
    $this->check = app(ConsumptionCheck::class);
});

it('stops a new meter only above the per-month ceiling', function () {
    expect($this->check->tooHigh($this->installation, '30', '0', 1))->toBeNull()
        ->and($this->check->tooHigh($this->installation, '31', '0', 1))->toContain('more than the 30 m³ expected of a meter with no usual use yet')
        ->and($this->check->tooHigh($this->installation, '55', '0', 2))->toBeNull();
});

it('stops a reading above three times the usual use, scaled by the months covered, and never for a few m³', function () {
    ($this->read)('2026-06-01', '10');
    ($this->read)('2026-07-01', '20');
    ($this->read)('2026-08-01', '30'); // usual 10 m³ a month

    expect($this->check->previousReading($this->installation, Carbon::parse('2026-09-01')))->toBe('30.0000')
        ->and($this->check->tooHigh($this->installation, '60', '30', 1))->toBeNull()          // 30 m³: three times, not more
        ->and($this->check->tooHigh($this->installation, '61', '30', 1))->toContain('more than three times the usual 10.00 m³.')
        ->and($this->check->tooHigh($this->installation, '91', '30', 2))->toContain('the usual 20.00 m³ for 2 months')
        ->and($this->check->tooHigh($this->installation, '61', '30', 1, 'review again'))->toEndWith('and review again.')
        ->and($this->check->tooHigh($this->installation, 'abc', '30', 1))->toBeNull();
});

it('does not flag a catch-up bill as unusually high for covering two months', function () {
    ($this->read)('2026-06-01', '10');
    ($this->read)('2026-07-01', '20');
    ($this->read)('2026-08-01', '30'); // usual 10 m³ a month
    // September was missed: October's reading covers two months of normal use.
    $bill = ($this->read)('2026-10-01', '50');

    expect($bill->months_covered)->toBe(2)
        ->and(app(BillTextInbox::class)->needsReview($bill))->toBeFalse();
});
