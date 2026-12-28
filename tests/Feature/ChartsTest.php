<?php

use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Queries\MoneyFlow;
use App\Services\ExpenseService;
use App\Services\PaymentService;
use App\Support\ChartScale;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;

$waterfall = fn (array $rows, string $unit = 'm3'): string => Blade::render('<x-chart.waterfall :rows="$rows" :unit="$unit" caption="Steps" />', ['rows' => $rows, 'unit' => $unit]);

it('steps each part down from where the last one ended', function () use ($waterfall) {
    $html = $waterfall([
        ['label' => 'Pumped', 'kind' => 'total', 'value' => 100.0, 'color' => 'blue'],
        ['label' => 'Lost', 'kind' => 'minus', 'value' => 25.0, 'color' => 'red'],
        ['label' => 'Billed', 'kind' => 'left', 'value' => 75.0, 'color' => 'teal'],
    ]);

    expect($html)->toContain('left: 0%; width: max(3px, 100%)')   // the whole
        ->toContain('left: 75%; width: max(3px, 25%)')            // taken off its right-hand end
        ->toContain('left: 0%; width: max(3px, 75%)')             // what is left
        ->toContain('−25.0 m³')
        ->not->toContain('Past the upright line');
});

it('crosses the "nothing left" line, in red, when more was spent than came in', function () use ($waterfall) {
    $html = $waterfall([
        ['label' => 'Money in', 'kind' => 'total', 'value' => 60.0, 'amount' => '60.00', 'color' => 'green'],
        ['label' => 'Repairs', 'kind' => 'minus', 'value' => 100.0, 'amount' => '100.00', 'color' => 'navy'],
        ['label' => 'Short by', 'kind' => 'left', 'value' => -40.0, 'amount' => '40.00', 'color' => 'red'],
    ], 'kes');

    expect($html)->toContain('Past the upright line')
        ->toContain('flex: 40 1 0%; background: var(--color-danger)')   // the part that was not there
        ->toContain('flex: 60 1 0%; background: navy')
        ->toContain('data-money-value');                                // follows the eye button
});

it('draws ranked bars in proportion', function () {
    // The value used to share the bar's space, so a zone with half the largest's water was drawn far shorter than half.
    $html = Blade::render('<x-chart.bars :rows="$rows" color="teal" caption="Zones" />', ['rows' => [['label' => 'A', 'value' => 200.0], ['label' => 'B', 'value' => 100.0]]]);

    expect($html)->toContain('width: max(2px, 100%)')->toContain('width: max(2px, 50%)')->toContain('67%')->toContain('33%');
});

it('says how a figure differs from the one before it', function () {
    expect(ChartScale::change(112.0, 100.0, 'kes', 'Oct'))->toBe('12% more than Oct')
        ->and(ChartScale::change(20.5, 26.0, 'pct', 'Oct'))->toBe('5.5 points less than Oct')
        ->and(ChartScale::change(100.0, 100.0, 'm3', 'Oct'))->toBe('Same as Oct')
        ->and(ChartScale::change(5.0, 0.0, 'm3', 'Oct'))->toBeNull()
        ->and(ChartScale::change(null, 5.0, 'm3', 'Oct'))->toBeNull();
});

it('hides a price per cubic metre with the other amounts', function () {
    expect((string) ChartScale::html(48.76, 'kes_each'))->toContain('data-money-value')->toContain('KES 48.76')->toContain('data-money-mask');
});

it('lists what each kind of spending cost month by month, without cancelled expenses', function () {
    $this->travelTo(Carbon::parse('2026-11-19 09:00:00', 'Africa/Nairobi'));
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    $expenses = app(ExpenseService::class);
    [$electricity, $repairs] = [ExpenseCategory::query()->where('name', 'Electricity')->sole(), ExpenseCategory::query()->where('name', 'Repairs and parts')->sole()];
    $expenses->record(Carbon::parse('2026-09-30'), $electricity->id, '100', 'CASH', [], $admin);
    $expenses->record(Carbon::parse('2026-11-01'), $electricity->id, '250.50', 'CASH', [], $admin);
    $expenses->record(Carbon::parse('2026-10-15'), $repairs->id, '900', 'CASH', [], $admin);
    $expenses->cancel($expenses->record(Carbon::parse('2026-10-16'), $repairs->id, '5000', 'CASH', [], $admin), 'Recorded twice', $admin);

    expect(app(MoneyFlow::class)->spendingByKind(CarbonImmutable::parse('2026-11-01'), 3))->toBe([
        ['key' => 'category-'.$repairs->id, 'label' => 'Repairs and parts', 'amounts' => ['0.00', '900.00', '0.00']],
        ['key' => 'category-'.$electricity->id, 'label' => 'Electricity', 'amounts' => ['100.00', '0.00', '250.50']],
    ]);
});

it('does not compare a month still running with a finished one, and says when a month fell short', function () {
    $this->travelTo(Carbon::parse('2026-11-19 09:00:00', 'Africa/Nairobi'));
    $admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($admin);
    $electricity = ExpenseCategory::query()->where('name', 'Electricity')->sole();
    $customer = Customer::create(['customer_number' => 'CUS-CHART', 'name' => 'Chart Customer', 'status' => 'ACTIVE']);
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'MPESA', Carbon::parse('2026-10-10 09:00'), $admin, 'QCHART0001');
    foreach (['2026-09-10' => '700', '2026-10-10' => '1500', '2026-11-10' => '200'] as $day => $amount) {
        app(ExpenseService::class)->record(Carbon::parse($day), $electricity->id, $amount, 'CASH', [], $admin);
    }

    $this->get(route('admin.money-flow', ['month' => '2026-10']))->assertOk()
        ->assertSeeText('Spending was KES 500 more than the money that came in.')
        ->assertSeeText('KES 800 more than September')->assertSee('Short by');
    $this->get(route('admin.money-flow', ['month' => '2026-11']))->assertOk()
        ->assertSee('November 2026 so far')->assertDontSeeText('less than October');
});

it('does not set a month still running against a finished one in the tooltip', function () {
    $chart = fn (bool $partial): string => Blade::render('<x-chart.columns :labels="[\'Oct\', \'Nov\']" unit="count" caption="Bills" compare :partial="$partial" :series="[[\'name\' => \'Bills\', \'color\' => \'teal\', \'values\' => [100.0, 40.0]]]" />', ['partial' => $partial]);

    expect($chart(false))->toContain('60% less than Oct')->not->toContain('so far')
        ->and($chart(true))->not->toContain('less than Oct')->toContain('Nov so far');
});
