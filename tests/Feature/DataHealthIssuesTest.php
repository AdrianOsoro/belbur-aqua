<?php

use App\Health\DataHealth;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\CutoverEvent;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ServiceFee;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\DataHealthService;
use App\Services\EstimationService;
use App\Services\ReadingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'Africa/Nairobi'));
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->tariff = TariffSchedule::create(['name' => 'Issues', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 50]);
    $this->health = app(DataHealthService::class);
    $this->found = fn (string $check): array => collect($this->health->findings($check, 100)->items())->pluck('reference')->all();

    $this->metered = function (string $suffix, array $customer = []): MeterInstallation {
        $owner = Customer::create(array_replace(['customer_number' => "ISS-{$suffix}", 'name' => "Issue {$suffix}", 'status' => 'ACTIVE', 'phone' => '07000000'.$suffix], $customer));
        $connection = Connection::create(['connection_number' => "ISS-CON-{$suffix}", 'customer_id' => $owner->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create([
            'connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "ISS-M-{$suffix}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id,
        ]);
    };
    // Bill a meter for consecutive months from June, one cumulative reading per month.
    $this->billMonths = function (MeterInstallation $installation, array $usage, string $from = '2026-06-01'): void {
        $reading = 0;
        foreach ($usage as $index => $used) {
            $reading += $used;
            $month = Carbon::parse($from)->addMonths($index);
            app(ReadingService::class)->record($installation, $month, $month->copy()->addDays(27), (string) $reading, $this->admin);
        }
    };
});

it('flags a receipt reference used twice, but not placeholders like M-PESA', function () {
    $owner = ($this->metered)('01')->connection->customer;
    foreach (['QK7HX2LP9A', 'qk7hx2lp9a ', 'M-PESA', 'M-PESA', 'RB12XY34ZQ'] as $index => $reference) {
        Payment::create(['payment_number' => "ISS-PAY-{$index}", 'customer_id' => $owner->id, 'amount' => '10.00', 'method' => 'MPESA', 'paid_at' => now(), 'recorded_by' => $this->admin->id, 'transaction_reference' => $reference]);
    }

    expect(($this->found)('duplicate_payment_reference'))->toBe(['ISS-PAY-0 / QK7HX2LP9A', 'ISS-PAY-1 / qk7hx2lp9a ']);
});

it('flags an active metered connection with no bill in the last two completed months', function () {
    $billed = ($this->metered)('01');
    ($this->billMonths)($billed, [5, 5, 5, 5, 5]); // June to October
    $stale = ($this->metered)('02');
    ($this->billMonths)($stale, [5, 5, 5]); // June to August only
    ($this->metered)('03'); // never billed

    expect(($this->found)('unbilled_connection'))->toBe(['ISS-CON-02', 'ISS-CON-03'])
        ->and(collect($this->health->findings('unbilled_connection')->items())->pluck('actual')->all())->toBe(['Last bill: Aug 2026', 'Never billed']);
});

it('does not call an imported customer unbilled for months the Sheet billed', function () {
    // Fitted long ago, but the app's first bill starts from the opening reading taken in October.
    $imported = ($this->metered)('01', ['legacy_customer_id' => '9100000001']);
    $imported->update(['initial_reading_on' => '2026-10-02']);
    expect(($this->found)('unbilled_connection'))->toBe([]);

    // Two whole months after that reading with no bill: now it is missed.
    $this->travelTo(Carbon::parse('2027-01-15 09:00:00', 'Africa/Nairobi'));
    expect(($this->found)('unbilled_connection'))->toBe(['ISS-CON-01']);
});

it('flags this month or next when no tariff covers it', function () {
    expect(($this->found)('tariff_gap'))->toBe([]);

    $this->tariff->update(['effective_to' => '2026-11-30']);

    expect(($this->found)('tariff_gap'))->toBe(['December 2026']);
});

it('flags recent water use far above the meter\'s own average, ignoring small or older changes', function () {
    ($this->billMonths)(($this->metered)('01'), [10, 10, 10, 10, 45]); // October spike: 45 vs 10
    ($this->billMonths)(($this->metered)('02'), [2, 2, 2, 2, 9]); // 4.5x, but only 7 m³ more
    ($this->billMonths)(($this->metered)('03'), [10, 10, 10, 10, 25]); // 2.5x
    ($this->billMonths)(($this->metered)('04'), [10, 10, 10, 60, 10], '2026-03-01'); // a spike in June, outside the window

    expect(($this->found)('reading_spike'))->toBe(['BILL-202610-'.MeterInstallation::query()->where('meter_id', Meter::query()->where('meter_number', 'ISS-M-01')->value('id'))->value('connection_id')]);
});

it('flags a meter whose last three bills used no water', function () {
    ($this->billMonths)(($this->metered)('01'), [5, 0, 0, 0]);
    ($this->billMonths)(($this->metered)('02'), [0, 0, 3]);

    expect(($this->found)('zero_consumption'))->toBe(['ISS-CON-01 / meter ISS-M-01']);
});

it('lists a meter estimated for as long as allowed, until it is read', function () {
    $installation = ($this->metered)('01');
    ($this->billMonths)($installation, [5, 5, 5]); // June to August
    $estimates = app(EstimationService::class);
    $estimates->estimate($installation->connection, Carbon::parse('2026-09-01'), $this->admin);
    expect(($this->found)('estimated_reading'))->toBe([]);

    $estimates->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin);
    expect(($this->found)('estimated_reading'))->toBe(['ISS-CON-01 / Oct 2026'])
        ->and($this->health->findings('estimated_reading')->items()[0]->actual)->toBe('2 months estimated in a row');

    $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Africa/Nairobi'));
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01'), '40', $this->admin);
    expect(($this->found)('estimated_reading'))->toBe([]);
});

it('says once that a round was not billed, instead of naming every customer', function () {
    $installations = collect(range(10, 21))->map(fn (int $n) => ($this->metered)((string) $n));
    $finding = $this->health->findings('unbilled_connection')->items();

    expect($finding)->toHaveCount(1)
        ->and($finding[0]->record_id)->toBe('round:2026-10')
        ->and($finding[0]->reference)->toBe('Up to October 2026')
        ->and($finding[0]->actual)->toBe('12 active connections not billed')
        ->and(app(DataHealth::class)->get('unbilled_connection')->link($finding[0]))->toBe(['label' => 'Billing run', 'url' => route('admin.billing.run', ['month' => '2026-10'])]);

    // Exactly half billed: the rest were missed one by one, and each is named again.
    $installations->take(6)->each(fn (MeterInstallation $installation) => ($this->billMonths)($installation, [5, 5, 5, 5, 5]));
    expect(($this->found)('unbilled_connection'))->toHaveCount(6)->toContain('ISS-CON-16');
});

it('flags imported customers with go-live steps left', function () {
    $done = ($this->metered)('01', ['legacy_customer_id' => '9100000001']);
    $balanceOnly = ($this->metered)('02', ['legacy_customer_id' => '9100000002']);
    ($this->metered)('03'); // not imported
    foreach ([$done, $balanceOnly] as $installation) {
        CutoverEvent::query()->create(['customer_id' => $installation->connection->customer_id, 'type' => 'OPENING_BALANCE', 'confirmed_value' => '0', 'reason' => 'x', 'recorded_by' => $this->admin->id]);
    }
    CutoverEvent::query()->create(['customer_id' => $done->connection->customer_id, 'meter_installation_id' => $done->id, 'type' => 'OPENING_READING', 'confirmed_value' => '0', 'recorded_by' => $this->admin->id]);

    expect(($this->found)('go_live_incomplete'))->toBe(['ISS-02'])
        ->and($this->health->findings('go_live_incomplete')->items()[0]->actual)->toBe('Opening reading not verified');
});

it('lists a shared phone number once, however it is written, with who has it', function () {
    ($this->metered)('01', ['phone' => '0712 345 678']);
    ($this->metered)('02', ['phone' => '+254712345678']);
    ($this->metered)('03', ['phone' => '0712345679']);
    ($this->metered)('04', ['phone' => '0712345678', 'status' => 'INACTIVE']);

    expect(($this->found)('duplicate_customer_phone'))->toBe(['0712 345 678'])
        ->and($this->health->findings('duplicate_customer_phone')->items()[0]->actual)->toBe('Issue 01 (ISS-01), Issue 02 (ISS-02)');
});

it('leaves a shared phone to the same-person check when the pair is listed there, until a third customer has it', function () {
    $first = ($this->metered)('01', ['phone' => '0712345678'])->connection->customer_id;
    $second = ($this->metered)('02', ['phone' => '0712345678'])->connection->customer_id;
    DB::table('likely_duplicate_customers')->insert(['customer_id' => $first, 'other_customer_id' => $second, 'confidence' => 'likely', 'reasons' => '["They have the same phone number."]', 'found_at' => now()]);
    expect(($this->found)('duplicate_customer_phone'))->toBe([])
        ->and(($this->found)('likely_duplicate_customers'))->toHaveCount(1);

    ($this->metered)('03', ['phone' => '0712345678']);
    expect(($this->found)('duplicate_customer_phone'))->toBe(['0712345678']);
});

it('flags active customers without a phone number', function () {
    ($this->metered)('01', ['phone' => null]);
    ($this->metered)('02', ['phone' => '  ']);
    ($this->metered)('03', ['phone' => null, 'status' => 'INACTIVE']);

    expect(($this->found)('missing_phone'))->toBe(['ISS-01', 'ISS-02']);
});

it('checks new-service fee allocations for overallocation and the wrong customer', function () {
    $installation = ($this->metered)('01');
    $other = ($this->metered)('02')->connection->customer;
    $fee = ServiceFee::create(['connection_id' => $installation->connection_id, 'standard_fee' => '100.00', 'piping_fee' => '20.00', 'assessed_at' => '2026-01-01', 'created_by' => $this->admin->id]);
    $payment = Payment::create(['payment_number' => 'ISS-SF', 'customer_id' => $other->id, 'amount' => '130.00', 'method' => 'CASH', 'paid_at' => now(), 'recorded_by' => $this->admin->id]);
    PaymentAllocation::create(['payment_id' => $payment->id, 'service_fee_id' => $fee->id, 'amount' => '130.00']);

    expect($this->health->count('service_fee_overallocated'))->toBe(1)
        ->and($this->health->findings('service_fee_overallocated')->items()[0]->actual)->toBe('130.00')
        ->and($this->health->count('allocation_customer_mismatch'))->toBe(1);
});
