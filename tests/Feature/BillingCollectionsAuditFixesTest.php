<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\ReconnectionRequest;
use App\Models\SmsMessage;
use App\Models\SourceMeter;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Zone;
use App\Queries\WaterBalance;
use App\Services\ConnectionChangeService;
use App\Services\EstimationService;
use App\Services\InterruptionService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Services\SourceReadingService;
use App\Services\WorkOrderService;
use App\Services\ZoneService;
use App\Sms\CustomerNotifications;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

// Fixes from the launch audit: reconnection, estimates, readings, zones, field jobs and warnings.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false, 'billing.reconnection_fee' => '1000.00', 'billing.estimation.history_bills' => 3, 'billing.estimation.max_consecutive' => 2]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->tariff = TariffSchedule::create(['name' => 'Audit B', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->connection = function (string $status = 'ACTIVE', string $installed = '2026-01-01') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "BB-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "BB-CON-{$n}", 'customer_id' => $customer->id, 'status' => $status, 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "BB-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => $installed, 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    // A bill issued on the given day (so due 15 days later).
    $this->billOn = function (MeterInstallation $installation, string $month, string $value, string $issued): Bill {
        $now = now();
        $this->travelTo(Carbon::parse($issued.' 09:00:00', 'Africa/Nairobi'));
        $bill = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($issued), $value, $this->admin);
        $this->travelTo($now);

        return $bill;
    };
});

describe('reconnection needs only overdue water paid', function () {
    it('is not blocked by a bill that is not due yet, but is by an overdue bill or opening arrears', function () {
        $installation = ($this->connection)();
        $customer = $installation->connection->customer;
        ($this->billOn)($installation, '2026-11-01', '5', '2026-11-15'); // 500, due 30 Nov: not yet due
        $installation->connection->update(['status' => 'DISCONNECTED']);
        $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
        app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, null,
            reconnectionRequest: $request, allocationReason: 'Reconnection fee');

        expect(app(ReconnectionService::class)->approve($request, $this->admin)->status)->toBe('APPROVED');

        // Opening arrears from the cutover always block.
        $other = ($this->connection)('DISCONNECTED');
        AccountAdjustment::create(['customer_id' => $other->connection->customer_id, 'type' => 'OPENING_BALANCE', 'amount' => '300.00', 'adjustment_date' => '2026-10-01', 'reason' => 'Cutover', 'created_by' => $this->admin->id]);
        $otherRequest = app(ReconnectionService::class)->request($other->connection, $this->admin);
        app(PaymentService::class)->recordAndAllocate($other->connection->customer, null, '1000.00', 'CASH', now(), $this->admin, null,
            reconnectionRequest: $otherRequest, allocationReason: 'Reconnection fee');
        expect(fn () => app(ReconnectionService::class)->approve($otherRequest, $this->admin))->toThrow(ValidationException::class, 'overdue water bills');
    });

    it('withdraws an approval, and closes its field job, when the fee payment is reversed', function () {
        $installation = ($this->connection)('DISCONNECTED');
        $customer = $installation->connection->customer;
        $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
        $fee = app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, null,
            reconnectionRequest: $request, allocationReason: 'Reconnection fee');
        app(ReconnectionService::class)->approve($request, $this->admin);
        expect(WorkOrder::query()->open()->where('type', 'RECONNECTION')->count())->toBe(1);

        app(PaymentReversalService::class)->reverse($fee, $this->admin, 'Cheque bounced');

        expect($request->fresh()->status)->toBe('PENDING')
            ->and(WorkOrder::query()->open()->where('type', 'RECONNECTION')->count())->toBe(0)
            ->and(WorkOrder::query()->where('type', 'RECONNECTION')->sole()->outcome)->toContain('do not reconnect');
    });

    it('cancels the open reconnection and its job when the connection is closed for good', function () {
        $installation = ($this->connection)('DISCONNECTED');
        $customer = $installation->connection->customer;
        $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
        app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, null,
            reconnectionRequest: $request, allocationReason: 'Reconnection fee');
        app(ReconnectionService::class)->approve($request, $this->admin);

        app(ConnectionChangeService::class)->close($installation->connection, null, Carbon::parse('2026-11-20'), 'Customer moved away', $this->admin);

        expect($request->fresh()->status)->toBe('CANCELLED')
            ->and(WorkOrder::query()->open()->where('connection_id', $installation->connection_id)->count())->toBe(0)
            ->and(ReconnectionRequest::query()->whereIn('status', ['PENDING', 'APPROVED'])->count())->toBe(0);
    });
});

describe('estimates', function () {
    it('averages per month when a bill covers several months', function () {
        $installation = ($this->connection)();
        ($this->billOn)($installation, '2026-03-01', '10', '2026-03-25');
        ($this->billOn)($installation, '2026-04-01', '20', '2026-04-25');
        ($this->billOn)($installation, '2026-09-01', '60', '2026-09-25'); // 40 m³ over five months

        $preview = app(EstimationService::class)->preview($installation->connection, Carbon::parse('2026-10-01'));
        // (10 + 10 + 40) m³ over (1 + 1 + 5) months: the first bill counts as one month.
        expect($preview['basis'])->toContain('(7 months)')->toContain('a month')
            ->and(round((float) $preview['value'] - 60, 2))->toBe(round(60 / 7, 2));
    });

    it('records an administrator\'s correction of an estimate as an actual reading', function () {
        $installation = ($this->connection)();
        ($this->billOn)($installation, '2026-07-01', '10', '2026-07-25');
        ($this->billOn)($installation, '2026-08-01', '20', '2026-08-25');
        $this->travelTo(Carbon::parse('2026-09-28 09:00:00', 'Africa/Nairobi'));
        $estimate = app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-09-01'), $this->admin);

        app(MeterReadingCorrectionService::class)->correct($estimate->meterReading, '28', $this->admin, 'Customer photo shows 28');

        expect($estimate->meterReading->fresh())->is_estimated->toBeFalse()->estimate_basis->toBeNull();
    });

    it('is not blocked by a check reading on the same day, and is dated in its own month just after midnight', function () {
        $installation = ($this->connection)();
        ($this->billOn)($installation, '2026-08-01', '10', '2026-08-25');
        ($this->billOn)($installation, '2026-09-01', '20', '2026-09-25');
        MeterReading::create(['meter_installation_id' => $installation->id, 'reading_purpose' => 'MONITORING', 'billing_period' => '2026-10-01', 'reading_date' => '2026-10-31', 'reading_value' => '25.0000', 'recorded_by' => $this->admin->id]);
        $this->travelTo(Carbon::parse('2026-11-01 01:00:00', 'Africa/Nairobi'));

        $bill = app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin);

        expect($bill->meterReading->reading_date->toDateString())->toBe('2026-10-31');
    });
});

it('refuses to bill a month before the meter was installed, or a reading dated before its month', function () {
    $installation = ($this->connection)('ACTIVE', '2026-11-10');

    expect(fn () => app(ReadingService::class)->record($installation, Carbon::parse('2026-09-01'), Carbon::parse('2026-11-20'), '3', $this->admin))
        ->toThrow(ValidationException::class, 'nothing to bill for September 2026');

    $older = ($this->connection)();
    expect(fn () => app(ReadingService::class)->record($older, Carbon::parse('2026-11-01'), Carbon::parse('2026-08-03'), '3', $this->admin))
        ->toThrow(ValidationException::class, 'cannot be before November 2026 starts');
});

it('keeps an open interruption on its zones when a zone is renamed or merged', function () {
    $north = app(ZoneService::class)->create('North', $this->admin);
    $south = app(ZoneService::class)->create('South', $this->admin);
    $interruption = app(InterruptionService::class)->announce('UNPLANNED', 'burst pipe', ['North', 'South'], CarbonImmutable::now(), null, false, $this->admin);

    app(ZoneService::class)->rename($north, 'Upper North', $this->admin);
    expect($interruption->fresh()->zones)->toBe(['Upper North', 'South']);

    app(ZoneService::class)->merge($south, Zone::query()->where('name', 'Upper North')->firstOrFail(), $this->admin);
    expect($interruption->fresh()->zones)->toBe(['Upper North']);
});

it('warns when a source meter month was skipped', function () {
    SourceMeter::where('code', 'EXTRACTION')->first()->update(['opening_reading' => '1000.0000']);
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '2000'], Carbon::parse('2026-07-01'), Carbon::parse('2026-07-31'), $agent);
    app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '4000'], Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), $agent);

    $september = app(WaterBalance::class)->month(Carbon::parse('2026-09-01'));
    expect($september['warnings'])->toContain("The borehole meter's reading covers 2 months of water (no reading for August 2026 or since it was fitted), so no loss is worked out for this month.")
        ->and($september['nrw'])->toBeNull()->and($september['totalLoss'])->toBeNull();
});

it('does not add a second disconnection job when one was added by hand', function () {
    $installation = ($this->connection)();
    app(WorkOrderService::class)->create(['type' => 'DISCONNECTION', 'title' => 'Disconnect (by hand)', 'connection_id' => $installation->connection_id], $this->admin);

    $job = app(WorkOrderService::class)->raise('disconnection:'.$installation->connection_id, ['type' => 'DISCONNECTION', 'connection_id' => $installation->connection_id, 'title' => 'Auto'], $this->admin);

    expect(WorkOrder::query()->open()->count())->toBe(1)->and($job->title)->toBe('Disconnect (by hand)');
});

it('warns again about a new debt in the same month', function () {
    $installation = ($this->connection)();
    $customer = $installation->connection->customer;
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1500.00', '3 Oct 2026');
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1500.00', '3 Oct 2026'); // same debt: once
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '1 Nov 2026'); // a new debt

    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(2);
});

it('rebuilds a hand-edited bill text when its reading is corrected, and says so', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->connection)();
    ($this->billOn)($installation, '2026-09-01', '10', '2026-09-25');
    $bill = ($this->billOn)($installation, '2026-10-01', '20', '2026-10-25');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['body' => 'Edited by hand: KES 1,000.00', 'edited_at' => now()]);

    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '18', $this->admin, 'Misread digit');

    expect($text->fresh())->edited_at->toBeNull()->body->not->toContain('Edited by hand')->body->toContain('800.00')
        ->error->toContain('edited wording was replaced');
});
