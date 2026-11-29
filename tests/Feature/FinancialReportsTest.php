<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\FinancialReports;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Reports', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->metered = function (string $suffix, ?string $zone = 'North'): MeterInstallation {
        $customer = Customer::create(['customer_number' => "FIN-{$suffix}", 'name' => "Finance {$suffix}", 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "FIN-CON-{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => $zone, 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "FIN-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
    $this->read = fn (MeterInstallation $i, string $month, string $value) => app(ReadingService::class)
        ->record($i, Carbon::parse($month), Carbon::parse($month)->addDays(20)->min(now()), $value, $this->admin);
    $this->reports = app(FinancialReports::class);
});

it('ages each unpaid charge from its due date into the right band', function () {
    $meter = ($this->metered)('1');
    ($this->read)($meter, '2026-07-01', '10'); // 1,000.00 due 16 Jul: 127 days → over 90
    ($this->read)($meter, '2026-09-01', '15'); //   500.00 due 16 Sep:  65 days → 61–90
    ($this->read)($meter, '2026-10-01', '17'); //   200.00 due 16 Oct:  35 days → 31–60
    ($this->read)($meter, '2026-11-01', '20'); //   300.00 due 16 Nov:   4 days → 1–30
    // Each bill as if issued on the 1st of its month (bills are due 15 days after they are issued).
    foreach (['2026-07-01' => '2026-07-16', '2026-09-01' => '2026-09-16', '2026-10-01' => '2026-10-16', '2026-11-01' => '2026-11-16'] as $month => $due) {
        Bill::query()->whereDate('billing_period', $month)->update(['due_date' => $due]);
    }
    $customer = $meter->connection->customer;
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '50.00', 'adjustment_date' => '2026-11-25', 'reason' => 'Future-dated', 'created_by' => $this->admin->id]);
    // 400.00 received settles July oldest first, leaving 600.00 of it.
    app(PaymentService::class)->recordAndAllocate($customer, null, '400.00', 'CASH', now(), $this->admin);

    $row = $this->reports->agedDebt()->first();
    expect([$row->current, $row->days_1_30, $row->days_31_60, $row->days_61_90, $row->days_90_plus, $row->total])
        ->toBe(['50.00', '300.00', '200.00', '500.00', '600.00', '1650.00'])
        ->and($row->balance)->toBe('1650.00')
        ->and($this->reports->agedDebtTotals())->toMatchArray(['total' => '1650.00', 'customers' => '1']);
});

it('compares each month\'s billing with what was collected, by Nairobi date', function () {
    $meter = ($this->metered)('2');
    // 1,000.00 issued in October (bills count in the month they are issued, like money when received).
    $this->travelTo(Carbon::parse('2026-10-25 10:00', 'Africa/Nairobi'));
    ($this->read)($meter, '2026-10-01', '10');
    $this->travelTo(Carbon::parse('2026-11-20 09:00', 'Africa/Nairobi'));
    $customer = $meter->connection->customer;
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'OPENING_BALANCE', 'amount' => '999.00', 'adjustment_date' => '2026-10-01', 'reason' => 'Cutover', 'created_by' => $this->admin->id]);
    // 00:30 on 1 November in Nairobi is still 31 October in UTC: it counts as November.
    Payment::create(['payment_number' => 'FIN-P1', 'customer_id' => $customer->id, 'amount' => '750.00', 'method' => 'CASH', 'paid_at' => Carbon::parse('2026-11-01 00:30', 'Africa/Nairobi'), 'recorded_by' => $this->admin->id]);
    Payment::create(['payment_number' => 'FIN-P2', 'customer_id' => $customer->id, 'amount' => '250.00', 'method' => 'CASH', 'paid_at' => Carbon::parse('2026-10-20 10:00', 'Africa/Nairobi'), 'recorded_by' => $this->admin->id]);

    $months = collect($this->reports->billingAndCollections(2))->keyBy(fn ($row) => $row['month']->format('Y-m'));

    // Money is counted in the month it came in; the bill's own "paid" share counts only what was allocated to it
    // (none here: the payments were entered directly, without allocations).
    expect($months['2026-10'])->toMatchArray(['billed' => '1000.00', 'collected' => '250.00', 'billsPaid' => '0.0', 'billsDue' => true, 'partial' => false])
        ->and($months['2026-11'])->toMatchArray(['billed' => '0.00', 'collected' => '750.00', 'billsPaid' => null, 'partial' => true]);
});

it('shows both reports to administrators with CSV exports', function () {
    $meter = ($this->metered)('3');
    $this->travelTo(Carbon::parse('2026-08-25 10:00', 'Africa/Nairobi')); // issued in August
    ($this->read)($meter, '2026-08-01', '10');
    $this->travelTo(Carbon::parse('2026-11-20 09:00', 'Africa/Nairobi'));
    $this->actingAs($this->admin);

    $page = Livewire::test('admin.reports.finance')->assertSee('Finance 3')->assertSee('Over 90 days');
    $page->call('exportAged')->assertFileDownloaded('aged-debt-2026-11-20.csv');
    $page->set('tab', 'collections')->assertSee('August 2026')->call('exportCollections')->assertFileDownloaded('billing-and-collections-2026-11.csv');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent)->get(route('admin.reports.finance'))->assertForbidden();
});

it('prints and exports a whole month of bills, optionally one zone', function () {
    ($this->read)(($this->metered)('4', 'North'), '2026-10-01', '10');
    ($this->read)(($this->metered)('5', 'South'), '2026-10-01', '12');
    $this->actingAs($this->admin);

    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-10']))
        ->assertOk()->assertSee('2 bills')->assertSeeInOrder(['FIN-CON-4', 'FIN-CON-5']);
    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-10', 'zone' => 'South']))
        ->assertOk()->assertSee('1 bill')->assertSee('FIN-CON-5')->assertDontSee('FIN-CON-4');
    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-13']))->assertNotFound();

    // In parts (150 bills each in use): each part is its own document, with the others linked.
    config(['billing.print_part' => 1]);
    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-10']))
        ->assertOk()->assertSee('1 bill · part 1 of 2')->assertSee('FIN-CON-4')->assertDontSee('FIN-CON-5')->assertSee('Part 2');
    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-10', 'part' => 2]))
        ->assertOk()->assertSee('part 2 of 2')->assertSee('FIN-CON-5')->assertDontSee('FIN-CON-4');
    $this->get(route('admin.billing.run.bills.print', ['month' => '2026-10', 'part' => 9]))->assertOk()->assertSee('part 2 of 2');
    config(['billing.print_part' => 150]);

    Livewire::test('admin.billing.billing-run')->set('month', '2026-10')->assertSee('Print all bills')
        ->call('exportBills')->assertFileDownloaded('bills-2026-10.csv');
});

it('rates each month by how much of its own bills is paid, not by the money that came in that month', function () {
    // Bills go out at the end of a month and are paid in the next: October's bill paid in full in November.
    $meter = ($this->metered)('9');
    $this->travelTo(Carbon::parse('2026-10-27 10:00', 'Africa/Nairobi'));
    $bill = ($this->read)($meter, '2026-10-01', '10');
    $this->travelTo(Carbon::parse('2026-11-25 10:00', 'Africa/Nairobi'));
    app(PaymentService::class)->recordAndAllocate($meter->connection->customer, null, (string) Bill::query()->sole()->total_charges, 'CASH', now(), $this->admin);

    $months = collect($this->reports->billingAndCollections(2))->keyBy(fn ($row) => $row['month']->format('Y-m'));

    // October's money in was nothing, yet its bills are all paid; November's money in was all of it.
    expect($months['2026-10']['collected'])->toBe('0.00')->and($months['2026-10']['billsPaid'])->toBe('100.0')
        ->and($months['2026-11']['billsPaid'])->toBeNull();
});
