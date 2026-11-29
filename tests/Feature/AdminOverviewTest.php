<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\AdminOverview;
use App\Queries\CustomerSnapshot;
use App\Queries\TodayChecklist;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Support\MaskedMoney;
use Carbon\Carbon;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-11 09:00:00', 'Africa/Nairobi'));
    // These tests are about what is shown, not the reading convention: read the current month (reading day the 1st).
    config(['billing.reading_cutoff_day' => 1]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Overview', 'effective_from' => '2026-01-01', 'standing_fee' => 100, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);

    $this->install = function (string $suffix, string $name): MeterInstallation {
        $customer = Customer::create(['customer_number' => "CUS-OV{$suffix}", 'name' => $name, 'status' => 'ACTIVE']);
        $connection = Connection::create(['connection_number' => "CON-OV{$suffix}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'zone' => 'East', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "M-OV{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
});

it('shows this month\'s progress and the work still to do', function () {
    $read = ($this->install)('1', 'Read This Month');
    $unread = ($this->install)('2', 'Still To Read');
    $late = ($this->install)('3', 'Late Payer');
    $readings = app(ReadingService::class);
    // September bill for the late payer (10 m³ = 600.00) is long overdue.
    $readings->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->whereDate('billing_period', '2026-09-01')->update(['due_date' => '2026-09-16']); // as if issued 1 Sep
    // November: one meter read and billed (20 m³ = 1,100.00); the other two still to read.
    $readings->record($read, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '20', $this->admin);
    app(PaymentService::class)->recordAndAllocate($read->connection->customer, null, '250.00', 'CASH', now(), $this->admin);

    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSee('Business overview')->assertSee('November 2026')
        ->assertSeeInOrder(['Meters read for November', '1', 'of 3', '2 still to read'])
        // November's bills (1,100) and how much of them is paid (the 250 went to it): 23%; September's beside it.
        ->assertSeeInOrder(['Collections', '23%', 'paid', 'November bills', 'KES 1,100', 'Collected in November', 'KES 250', 'September bills: 0% paid'])
        ->assertSeeInOrder(['Bills and how much is paid, last 6 months', 'Nov', 'so far'])
        ->assertSeeInOrder(['Customers overdue', '1', 'customer', '0 under 30 days', '1 for 30+ days', 'Overdue water', 'KES 600'])
        ->assertSeeInOrder(['Meters still to read', 'Still To Read', 'CON-OV2'])
        ->assertSeeInOrder(['Overdue accounts', 'Late Payer', '56 days overdue', 'KES 600']);
});

it('gives meter agents the walk list of meters still to read and the usual water use for a meter', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $read = ($this->install)('1', 'Already Read');
    $unread = ($this->install)('2', 'Next Stop');
    $readings = app(ReadingService::class);
    $readings->record($unread, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    $readings->record($unread, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-31'), '30', $this->admin);
    $readings->record($read, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), '5', $this->admin);

    $this->actingAs($agent);
    Livewire\Livewire::test('meter-readings.record-reading')
        ->assertSee('Still to read for November')->assertSee('Next Stop')->assertDontSee('Already Read')
        ->call('selectConnection', $unread->connection_id)
        ->assertViewHas('typicalUse', '15.0000')
        ->assertViewHas('previousReading', '30.0000')
        ->assertSee('Water used since last bill');
});

it('counts only unpaid and part-paid bills as overdue', function () {
    $readings = app(ReadingService::class);
    $partPaid = ($this->install)('4', 'Part Payer');
    $void = ($this->install)('5', 'Voided Bill');
    $readings->record($partPaid, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    $readings->record($void, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->whereDate('billing_period', '2026-09-01')->update(['due_date' => '2026-09-16']); // as if issued 1 Sep
    app(PaymentService::class)->recordAndAllocate($partPaid->connection->customer, null, '100.00', 'CASH', now(), $this->admin);
    Bill::query()->where('connection_id', $void->connection_id)->update(['status' => 'VOID']);

    $data = app(AdminOverview::class)->data();

    expect($data['overdueCount'])->toBe(1)
        ->and($data['overdueTotal'])->toBe('500.00')
        ->and($data['overdueAccounts']->pluck('name')->all())->toBe(['Part Payer'])
        ->and(array_keys((array) $data['overdueAccounts']->first()))->not->toContain('overdue_count');
    expect(app(CustomerSnapshot::class)->for($void->connection->customer)['overdue'])->toBe('0.00')
        ->and(app(CustomerSnapshot::class)->for($partPaid->connection->customer)['overdue'])->toBe('500.00');
});

it('hides money amounts behind the eye button until the administrator shows them, and remembers the choice', function () {
    $late = ($this->install)('1', 'Late Payer');
    app(ReadingService::class)->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->update(['due_date' => '2026-09-16']);

    // Hidden by default: the body class masks every amount, and each amount carries its masked twin.
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
        ->assertSee('class="ba-admin ba-amounts-hidden"', false)
        ->assertSee('Show amounts')
        ->assertSee('<span data-money-value>KES 600</span><span data-money-mask="KES"></span>', false);

    $this->postJson(route('preferences.amounts'), ['hidden' => false])->assertNoContent();
    expect($this->admin->fresh()->hide_amounts)->toBeFalse();
    $this->get(route('dashboard'))->assertOk()->assertSee('class="ba-admin"', false);

    $this->postJson(route('preferences.amounts'), ['hidden' => true])->assertNoContent();
    expect($this->admin->fresh()->hide_amounts)->toBeTrue();
});

it('keeps the amounts preference to administrators', function () {
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);

    $this->actingAs($agent)->postJson(route('preferences.amounts'), ['hidden' => false])->assertForbidden();
    expect($agent->fresh()->hide_amounts)->toBeTrue();
});

it('hides amounts written into the Today list behind the eye button too', function () {
    expect((string) MaskedMoney::html('KES 76,453.59 cash <b>received</b>, and KES 500 more'))
        ->toBe('<span class="whitespace-nowrap tabular-nums"><span data-money-value>KES 76,453.59</span><span data-money-mask="KES"></span></span> cash &lt;b&gt;received&lt;/b&gt;, and <span class="whitespace-nowrap tabular-nums"><span data-money-value>KES 500</span><span data-money-mask="KES"></span></span> more');
});

it('keeps server, backup and cash notices off the overview\'s Today list, which still has the day\'s business', function () {
    $payer = ($this->install)('1', 'Cash Payer');
    app(PaymentService::class)->recordAndAllocate($payer->connection->customer, null, '6000.00', 'CASH', now(), $this->admin);
    $checklist = app(TodayChecklist::class);

    expect(array_column($checklist->items(), 'key'))->toContain('cash')
        ->and(array_column($checklist->forOverview(), 'key'))->not->toContain('cash');
    foreach ($checklist->forOverview() as $item) {
        expect(in_array($item['key'], TodayChecklist::NOT_ON_OVERVIEW, true) || str_starts_with($item['key'], 'system-'))->toBeFalse();
    }
    $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertDontSee('cash received is not recorded as banked');
});

it('folds the three work lists until they are opened, with a count on each', function () {
    $late = ($this->install)('1', 'Late Payer');
    app(ReadingService::class)->record($late, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), '10', $this->admin);
    Bill::query()->update(['due_date' => '2026-09-16']);
    ($this->install)('2', 'Still To Read');

    $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();
    expect(substr_count($html, '<details class="group min-w-0 rounded-xl'))->toBe(3)
        ->and($html)->not->toContain('<details class="group min-w-0 rounded-xl border border-line bg-white shadow-sm open:shadow-md" open');
    $this->get(route('dashboard'))->assertSeeInOrder(['Meters still to read', '2 for November', 'Overdue accounts', '1 customer, largest first', 'Late Payer', 'Reconnections', 'None waiting to be turned on']);
});
