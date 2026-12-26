<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\CollectionsWorklist;
use App\Queries\CustomerSnapshot;
use App\Queries\FinancialReports;
use App\Services\AccountAdjustmentService;
use App\Services\AccountSettlementService;
use App\Services\CollectionAgreementService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ServiceFeeService;
use App\Sms\CustomerNotifications;
use Carbon\Carbon;

// Fixes from the launch audit: credit adjustments, the 30-day rule, due dates and payment plans.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.send.payment_received' => false, 'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00',
        'billing.collections.reminder_after_days' => 7, 'billing.collections.reminder_window_days' => 30]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $this->tariff = TariffSchedule::create(['name' => 'Audit', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $this->tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    // A customer with one open water bill of $amount, due on $due.
    $this->owing = function (string $amount, string $due) use (&$n): Customer {
        $n++;
        $customer = Customer::create(['customer_number' => "CA-{$n}", 'name' => "Owing {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "CA-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "CA-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
        $reading = MeterReading::create(['meter_installation_id' => $installation->id, 'billing_period' => '2026-08-01', 'reading_date' => '2026-08-02', 'reading_value' => '10.0000', 'recorded_by' => $this->admin->id]);
        Bill::create(['bill_number' => "CA-B-{$n}", 'connection_id' => $connection->id, 'meter_reading_id' => $reading->id, 'tariff_schedule_id' => $this->tariff->id,
            'billing_period' => '2026-08-01', 'previous_reading' => '0.0000', 'current_reading' => '10.0000', 'consumption' => '10.0000', 'rate_per_m3' => '100.00',
            'consumption_charge' => $amount, 'standing_fee' => '0.00', 'total_charges' => $amount, 'due_date' => $due, 'status' => 'UNPAID']);

        return $customer;
    };
});

it('drops written-off debt and refunded credit from aged debt, and does not count refunds as billed', function () {
    $writtenOff = ($this->owing)('5000.00', '2026-05-01');
    app(AccountSettlementService::class)->writeOff($writtenOff, '5000.00', 'Uncollectable, customer left', $this->admin);
    $partly = ($this->owing)('3000.00', '2026-06-01');
    app(AccountAdjustmentService::class)->record($partly, 'CREDIT_ADJUSTMENT', '1000.00', Carbon::parse('2026-11-01'), $this->admin, 'Goodwill for a leak');

    $refunded = Customer::create(['customer_number' => 'CA-R', 'name' => 'Refunded', 'status' => 'ACTIVE']);
    app(PaymentService::class)->recordAndAllocate($refunded, null, '800.00', 'CASH', now(), $this->admin);
    app(AccountSettlementService::class)->refundCredit($refunded, '800.00', 'MPESA', 'RFND1', 'Moved away', $this->admin);

    $rows = app(FinancialReports::class)->agedDebt()->get()->keyBy('customer_number');
    expect($rows->keys()->all())->toBe(['CA-2'])
        // 3,000 over 90 days, less the 1,000 credit taken off the oldest band first.
        ->and((string) $rows['CA-2']->total)->toBe('2000.00')
        ->and((string) $rows['CA-2']->days_90_plus)->toBe('2000.00')
        ->and(app(FinancialReports::class)->agedDebtTotals()['total'])->toBe('2000.00');

    $november = collect(app(FinancialReports::class)->billingAndCollections(1))->last();
    // The refund is not billing; the goodwill credit is a billing correction and takes 1,000 off.
    expect($november['adjustments'])->toBe('-1000.00');
});

it('caps the customer page overdue figure at what is owed, and agrees with the Disconnections list', function () {
    $customer = ($this->owing)('1500.00', '2026-09-01');
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '600.00', Carbon::parse('2026-11-01'), $this->admin, 'Opening credit');

    expect(app(CustomerSnapshot::class)->for($customer)['overdue'])->toBe('900.00')
        ->and(app(CollectionsWorklist::class)->isDue($customer->id))->toBeFalse();
    $this->get(route('admin.billing.accounts.show', $customer))->assertOk()->assertDontSee('Due for disconnection');
});

it('does not count a new-service fee as water debt when deciding who is due for disconnection', function () {
    $customer = ($this->owing)('1500.00', '2026-09-01');
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '600.00', Carbon::parse('2026-11-01'), $this->admin, 'Opening credit');
    app(ServiceFeeService::class)->create($customer->connections()->first(), '2000.00', '0.00', Carbon::parse('2026-11-01'), $this->admin);

    // Balance 2,900 (fee included) but only 900 of it is water.
    expect(app(CollectionsWorklist::class)->isDue($customer->id))->toBeFalse();
});

it('counts a bill overdue by exactly 30 days as due for disconnection', function () {
    $exactly = ($this->owing)('1500.00', '2026-10-21'); // 30 days before 20 Nov
    $notYet = ($this->owing)('1500.00', '2026-10-22'); // 29 days

    expect(app(CollectionsWorklist::class)->isDue($exactly->id))->toBeTrue()
        ->and(app(CollectionsWorklist::class)->isDue($notYet->id))->toBeFalse();
});

it('never reminds a customer of more than they owe overall', function () {
    $customer = ($this->owing)('1500.00', '2026-11-10');
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '600.00', Carbon::parse('2026-11-01'), $this->admin, 'Opening credit');

    $row = app(CollectionsWorklist::class)->dueForReminder()->sole();
    expect((string) $row->outstanding)->toBe('900.00');
    app(CustomerNotifications::class)->overdueReminder(Bill::query()->findOrFail($row->id), (string) $row->outstanding);
    expect(SmsMessage::query()->where('kind', 'overdue_reminder')->sole()->body)->toContain('KES 900 ')->not->toContain('KES 1,500');
});

it('makes a bill due 15 days after it is issued, not after the 1st of its month', function () {
    $customer = Customer::create(['customer_number' => 'CA-D', 'name' => 'Due Date', 'status' => 'ACTIVE']);
    $connection = Connection::create(['connection_number' => 'CA-CON-D', 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
    $installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'CA-M-D', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));

    $bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-26'), '12', $this->admin);

    expect($bill->due_date->toDateString())->toBe('2026-12-11')
        ->and(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->all())->not->toContain($bill->id);
});

it('keeps a water payment plan open when the money paid went to a new-service fee', function () {
    $customer = ($this->owing)('3000.00', '2026-09-01');
    $plan = app(CollectionAgreementService::class)->createPlan($customer, '3000.00', 3, Carbon::parse('2026-12-01'), 'MONTHLY', $this->admin, notify: false);
    $fee = app(ServiceFeeService::class)->create($customer->connections()->first(), '3000.00', '0.00', Carbon::parse('2026-11-01'), $this->admin);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '3000.00', 'CASH', now(), $this->admin, null,
        serviceFee: $fee, allocationReason: 'Customer is paying the connection fee');

    $progress = app(CollectionAgreementService::class)->progress($plan->fresh());
    expect($progress['paid'])->toBe('0.00')->and($progress['complete'])->toBeFalse();
});
