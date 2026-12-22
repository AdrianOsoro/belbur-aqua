<?php

use App\Health\Checks\Integrity\AllocationCheckerFindings;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\AllocationCheckExport;
use App\Services\AllocationCheckService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * allocation-checker (belbur-aqua-rust) replays every customer's payments and how they were spread over the
 * charges, nightly (billing:check-allocations), and the data health page lists what it finds. The bills and
 * payments here are made by the real ReadingService and PaymentService.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-10 09:00:00', 'Africa/Nairobi'));
    config(['billing.allocation_check_since' => null]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Allocation', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->customer = Customer::create(['customer_number' => 'AC-1', 'name' => 'Allocation Check Customer', 'status' => 'ACTIVE']);
    $connection = $this->customer->connections()->create(['connection_number' => 'AC-CON-1', 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create([
        'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'AC-M-1', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
    ]);
    // Two bills of KES 1,000, October's older.
    foreach (['2026-10-01' => '10', '2026-11-01' => '20'] as $month => $value) {
        $this->bills[] = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($month)->addDays(2), $value, $this->admin);
    }
    $this->pay = fn (string $amount, string $at) => app(PaymentService::class)
        ->recordAndAllocate($this->customer, null, $amount, 'CASH', Carbon::parse($at, 'Africa/Nairobi'), $this->admin);
    $this->good = ['format' => 1, 'customers_checked' => 1, 'steps_checked' => 2, 'skipped' => [['reason' => 'Some of the money is from before the current oldest-first rules.', 'count' => 3]],
        'findings' => [['customer_id' => $this->customer->id, 'kind' => 'charge_ahead', 'at' => '2026-12-10T06:00:00.000000Z', 'payment_id' => null, 'allocation_id' => null,
            'charge' => ['type' => 'bill_id', 'id' => $this->bills[1]->id], 'detail' => 'Check KES 1,000.00 put on bill #2 oldest first while bill #1 still had KES 1,000.00 open: it comes first in the order.']]];
});

it('exports ids, amounts and times only, with each allocation\'s history', function () {
    ($this->pay)('1500', '2026-12-09 10:00');
    $stream = fopen('php://memory', 'w+b');
    expect(app(AllocationCheckExport::class)->write($stream))->toBe(1);
    rewind($stream);
    $text = (string) stream_get_contents($stream);
    $export = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

    expect($export['format'])->toBe(1)
        ->and($export['check_since'])->toBeNull()
        ->and($export['payments'][0])->toMatchArray(['amount' => '1500.00', 'reversed_at' => null])
        ->and(collect($export['charges'])->pluck('amount')->all())->toBe(['1000.00', '1000.00'])
        ->and(collect($export['allocations'])->pluck('amount')->all())->toBe(['1000.00', '500.00'])
        ->and(collect($export['increases'])->pluck('mode')->unique()->all())->toBe(['FIFO'])
        ->and($export['decreases'])->toBe([])
        ->and($text)->not->toContain('Allocation Check Customer')
        ->and($export['payments'][0]['paid_at'])->toMatch('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/');
});

it('keeps what it found and shows it on the data health page', function () {
    expect(app(AllocationCheckService::class)->keep($this->good))->toBe(['customers' => 1, 'steps' => 2, 'found' => 1, 'skipped' => 3]);

    $found = (new AllocationCheckerFindings)->query()->get();
    expect($found)->toHaveCount(1)
        ->and($found[0]->expected)->toBe('Oldest first')
        ->and($found[0]->actual)->toStartWith('Check KES 1,000.00 put on bill #2');
});

it('leaves out a customer gone since the export', function () {
    $good = $this->good;
    $good['findings'][0]['customer_id'] = $this->customer->id + 1000;

    expect(app(AllocationCheckService::class)->keep($good)['found'])->toBe(0);
});

it('refuses a report with anything out of place, and keeps the last good one', function (Closure $spoil) {
    app(AllocationCheckService::class)->keep($this->good);

    expect(fn () => app(AllocationCheckService::class)->keep($spoil($this->good)))->toThrow(RuntimeException::class, 'allocation-checker gave a report this app cannot read')
        ->and(DB::table('allocation_check_findings')->count())->toBe(1);
})->with([
    'another format' => [fn (array $r) => ['format' => 2] + $r],
    'no count' => [fn (array $r) => ['steps_checked' => null] + $r],
    'an unknown kind' => [function (array $r) {
        $r['findings'][0]['kind'] = 'odd';

        return $r;
    }],
    'an unknown charge' => [function (array $r) {
        $r['findings'][0]['charge']['type'] = 'meter_id';

        return $r;
    }],
    'an empty detail' => [function (array $r) {
        $r['findings'][0]['detail'] = ' ';

        return $r;
    }],
    'not a time' => [function (array $r) {
        $r['findings'][0]['at'] = 'yesterday-ish';

        return $r;
    }],
    'a skip without a count' => [function (array $r) {
        $r['skipped'][0]['count'] = -1;

        return $r;
    }],
]);

it('does nothing without the binary', function () {
    config(['billing.allocation_checker_binary' => '/nonexistent/allocation-checker']);

    $this->artisan('billing:check-allocations')->expectsOutputToContain('allocation-checker is not installed')->assertSuccessful();
});

it('agrees with the app\'s oldest-first steps and finds money moved outside them, with the real allocation-checker', function () {
    $binary = getenv('ALLOCATION_CHECKER_BINARY');
    if (! is_string($binary) || ! is_executable($binary)) {
        $this->markTestSkipped('Set ALLOCATION_CHECKER_BINARY to run against the real allocation-checker.');
    }
    config(['billing.allocation_checker_binary' => $binary]);
    ($this->pay)('600', '2026-12-08 10:00');
    ($this->pay)('900', '2026-12-09 10:00');

    $this->artisan('billing:check-allocations')->expectsOutputToContain('Allocation check: 1 customers, 3 oldest-first steps, 0 to look at')->assertSuccessful();

    // Changed in the database, outside the app: KES 100 more on November's bill, with no step to show for it.
    DB::table('payment_allocations')->where('bill_id', $this->bills[1]->id)->increment('amount', 100);
    $this->artisan('billing:check-allocations')->expectsOutputToContain('1 to look at')->assertSuccessful();

    expect(DB::table('allocation_check_findings')->pluck('kind')->all())->toBe(['history']);
});
