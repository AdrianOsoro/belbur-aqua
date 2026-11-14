<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\CollectionsWorklist;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// Fixes from the fourth round of the pre-launch deep test.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'billing.reading_cutoff_day' => 25,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00', 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'R3', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function () use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "R4-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R4-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R4-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    $this->billOn = function (MeterInstallation $installation, string $month, string $value, string $issued): Bill {
        $now = now();
        $this->travelTo(Carbon::parse($issued.' 09:00:00', 'Africa/Nairobi'));
        $bill = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($issued), $value, $this->admin);
        $this->travelTo($now);

        return $bill;
    };
});

it('lets credit pay the oldest debt across every overdue charge, not just the ones past the disconnection days', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '12', '2026-09-01'); // 1,200 due 16 Sep
    ($this->billOn)($installation, '2026-09-01', '24', '2026-10-25'); // 1,200 due 9 Nov: overdue, under 30 days
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '1200.00', 'adjustment_date' => '2026-11-10',
        'reason' => 'Written off', 'created_by' => $this->admin->id]);

    expect(app(CollectionsWorklist::class)->isDue($customer->id))->toBeFalse();
});

it('refuses to approve or confirm a request another admin cancelled', function () {
    $installation = ($this->installation)();
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $service = app(ReconnectionService::class);
    $request = $service->request($installation->connection, $this->admin);
    $stale = $request->replicate()->forceFill(['id' => $request->id]);
    $service->cancel($request, $this->admin, 'Customer moved away');

    expect(fn () => $service->approve($stale, $this->admin))->toThrow(ValidationException::class)
        ->and($request->fresh()->status)->toBe('CANCELLED');
});

it('does not send a paused warning to a customer who paid meanwhile, and dates a released one when it goes', function () {
    config(['sms.paused' => true]);
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '12', '2026-09-01'); // 1,200 due 16 Sep
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '16 Sep 2026');
    $warning = SmsMessage::query()->where('kind', 'disconnection_warning')->sole();
    expect($warning->status)->toBe(SmsMessage::PAUSED);

    $this->travel(1)->days();
    app(PaymentService::class)->recordAndAllocate($customer, null, '1200.00', 'CASH', now(), $this->admin);
    config(['sms.paused' => false]);
    app(Messenger::class)->resumePaused();

    expect($warning->fresh()->status)->toBe(SmsMessage::SKIPPED)->and($warning->fresh()->error)->toContain('no longer');
});

it('does not hold a reconnection fee behind a debit adjustment that is not due yet', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $installation->connection->update(['status' => 'DISCONNECTED']);
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '1000.00', 'adjustment_date' => '2026-11-01',
        'reason' => 'Opening credit', 'created_by' => $this->admin->id]);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '1500.00', 'adjustment_date' => '2026-11-20',
        'reason' => 'Meter repair', 'created_by' => $this->admin->id]);

    expect(app(ReconnectionService::class)->feeOutstanding($request->fresh()))->toBe('0.00');
});

it('bills a new meter missed on its first round for every month since it was fitted', function () {
    $this->travelTo(Carbon::parse('2026-10-05 09:00:00', 'Africa/Nairobi'));
    $installation = ($this->installation)();
    $installation->forceFill(['installed_at' => '2026-10-05'])->save();
    $installation->connection->update(['connected_at' => '2026-10-05']);
    $this->travelTo(Carbon::parse('2026-12-10 09:00:00', 'Africa/Nairobi'));

    $bill = app(ReadingService::class)->record($installation->fresh(), Carbon::parse('2026-11-01'), Carbon::parse('2026-12-10'), '14', $this->admin);

    expect($bill->months_covered)->toBe(2);
    expect(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-10-01'))->items())->pluck('id'))->not->toContain($installation->connection_id);
});
