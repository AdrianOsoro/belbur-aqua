<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Mpesa\MpesaPayments;
use App\Queries\AdminOverview;
use App\Queries\BillingDocuments;
use App\Queries\CashUp;
use App\Queries\CollectionsWorklist;
use App\Queries\CustomerSnapshot;
use App\Queries\TodayChecklist;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\CollectionAgreementService;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Services\WorkOrderService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

// Money and collections fixes from the pre-launch deep test on the real data.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'billing.reconnection_fee' => '1000.00',
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00']);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'F2', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function (string $phone = '0712345678') use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "F2-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => $phone]);
        $connection = Connection::create(['connection_number' => "F2-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "F2-M-{$n}", 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    };
    $this->billOn = function (MeterInstallation $installation, string $month, string $value, string $issued): Bill {
        $now = now();
        $this->travelTo(Carbon::parse($issued.' 09:00:00', 'Africa/Nairobi'));
        $bill = app(ReadingService::class)->record($installation, Carbon::parse($month), Carbon::parse($issued), $value, $this->admin);
        $this->travelTo($now);

        return $bill;
    };
    $this->opening = fn (Customer $customer, string $amount, string $date = '2026-05-31') => AccountAdjustment::create([
        'customer_id' => $customer->id, 'type' => str_starts_with($amount, '-') ? 'CREDIT_ADJUSTMENT' : 'OPENING_BALANCE',
        'amount' => ltrim($amount, '-'), 'adjustment_date' => $date, 'reason' => 'Go-live', 'created_by' => $this->admin->id,
    ]);
    $this->onList = fn (Customer $customer) => app(CollectionsWorklist::class)->dueForDisconnection()->get()->pluck('id')->map(fn ($id) => (int) $id)->contains($customer->id);
});

it('counts unpaid opening balances as overdue on the list, the customer page and the dashboard', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->opening)($customer, '644.42');
    ($this->billOn)($installation, '2026-08-01', '8', '2026-09-01'); // 800, due 16 Sep

    expect(($this->onList)($customer))->toBeTrue()
        ->and(app(CustomerSnapshot::class)->for($customer)['overdue'])->toBe('1444.42')
        ->and(collect(app(AdminOverview::class)->data()['overdueAccounts'])->firstWhere('id', $customer->id)?->overdue)->toEqual('1444.42');
});

it('never lists a customer in credit as overdue on the dashboard', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '8', '2026-09-01');
    ($this->opening)($customer, '-900.00');

    expect(collect(app(AdminOverview::class)->data()['overdueAccounts'])->firstWhere('id', $customer->id))->toBeNull();
});

it('counts account credit towards the reconnection fee, and drops the fee when the request is cancelled', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->opening)($customer, '-1200.00');
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $service = app(ReconnectionService::class);
    $request = $service->request($installation->connection, $this->admin);

    // KES 1,200 of opening credit covers the KES 1,000 fee.
    expect($service->feeOutstanding($request))->toBe('0.00')
        ->and($service->approve($request, $this->admin)->status)->toBe('APPROVED');

    $other = ($this->installation)();
    $other->connection->update(['status' => 'DISCONNECTED']);
    $second = $service->request($other->connection, $this->admin);
    app(PaymentService::class)->recordAndAllocate($other->connection->customer, null, '1000.00', 'CASH', now(), $this->admin, null,
        reconnectionRequest: $second, allocationReason: 'Fee');
    $service->cancel($second, $this->admin, 'Customer moved away');

    expect($second->fresh()->status)->toBe('CANCELLED')
        ->and(app(AccountService::class)->accountBalance($other->connection->customer))->toBe('-1000.00');
});

it('withdraws an approval in the daily review once it stops qualifying', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-10-01', '6', '2026-11-12'); // 600, due 27 Nov
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, null, reconnectionRequest: $request, allocationReason: 'Fee');
    app(ReconnectionService::class)->approve($request, $this->admin);

    $this->travelTo(Carbon::parse('2026-11-28 08:30:00', 'Africa/Nairobi')); // the bill is now overdue
    $this->artisan('collections:review-plans')->assertSuccessful();

    expect($request->fresh()->status)->toBe('PENDING')
        ->and(WorkOrder::query()->where('type', 'RECONNECTION')->open()->count())->toBe(0);
});

it('lists a reconnection request the customer has paid in full on the Today list', function () {
    $installation = ($this->installation)();
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '1000.00', 'MPESA', now(), $this->admin, 'RF12AB34CD');

    expect(collect(app(TodayChecklist::class)->items())->pluck('key'))->toContain('reconnect-paid')
        ->and($request->fresh()->status)->toBe('PENDING');
});

it('pays an excused reconnection fee only after water, so it never becomes overdue water', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);
    app(ReconnectionService::class)->approve($request, $this->admin, allowUnpaidFee: true, reason: 'Hardship');
    $installation->connection->update(['status' => 'ACTIVE']);
    $bill = ($this->billOn)($installation, '2026-11-01', '5', '2026-11-20'); // 500

    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);

    expect($bill->fresh()->status)->toBe('PAID')->and(app(ReconnectionService::class)->feeOutstanding($request->fresh()))->toBe('1000.00');
});

it('closes a hand-made disconnection job taken over for arrears once the customer pays', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '15', '2026-09-01'); // 1,500 overdue
    $manual = app(WorkOrderService::class)->create(['type' => 'DISCONNECTION', 'connection_id' => $installation->connection_id, 'title' => 'Cut off'], $this->admin);
    $job = app(WorkOrderService::class)->raise('disconnection:'.$installation->connection_id, ['type' => 'DISCONNECTION', 'connection_id' => $installation->connection_id, 'title' => 'Disconnect for arrears'], $this->admin);
    expect($job->id)->toBe($manual->id);

    app(PaymentService::class)->recordAndAllocate($customer, null, '1500.00', 'CASH', now(), $this->admin);

    expect($manual->fresh()->status)->toBe('CANCELLED');
});

it('refuses to complete a disconnection job that has not been recorded as a disconnection', function () {
    $installation = ($this->installation)();
    $job = app(WorkOrderService::class)->create(['type' => 'DISCONNECTION', 'connection_id' => $installation->connection_id, 'title' => 'Cut off'], $this->admin);

    expect(fn () => app(WorkOrderService::class)->complete($job, 'Water off', $this->admin))
        ->toThrow(ValidationException::class, 'Record the disconnection on the Disconnections page');
});

it('only counts a disconnection warning that could have reached the customer', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '15', '2026-09-01');
    SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'w1', 'phone' => null, 'body' => 'x', 'status' => SmsMessage::SKIPPED]);

    expect(app(CollectionsWorklist::class)->dueForDisconnection()->first()->warned_at)->toBeNull();
});

it('reminds the next instalment of a plan even when a new bill is not due yet', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '30', '2026-09-01'); // 3,000
    $service = app(CollectionAgreementService::class);
    $plan = $service->createPlan($customer, '3000.00', 3, Carbon::parse('2026-11-25'), 'MONTHLY', $this->admin, notify: false);
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin);
    ($this->billOn)($installation, '2026-11-01', '35', '2026-11-26'); // a new 500 bill, due 11 Dec

    $this->travelTo(Carbon::parse('2026-11-27 09:00:00', 'Africa/Nairobi'));
    expect($service->progress($plan->fresh())['nextDue']?->due_date->toDateString())->toBe('2026-12-25');
});

it('gives a bill raised by a correction a fresh due date instead of making it overdue at once', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $bill = ($this->billOn)($installation, '2026-09-01', '5', '2026-10-01'); // 500, due 16 Oct
    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', Carbon::parse('2026-10-05 10:00', 'Africa/Nairobi'), $this->admin);

    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '20', $this->admin, 'Misread');

    expect($bill->fresh()->due_date->toDateString())->toBe('2026-12-05')->and(($this->onList)($customer))->toBeFalse();
});

it('re-applies payments oldest first after one is moved, so an old bill does not look unpaid', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $august = ($this->billOn)($installation, '2026-08-01', '24', '2026-09-01'); // 2,400, due 16 Sep
    $september = ($this->billOn)($installation, '2026-09-01', '50', '2026-10-01'); // 2,600, due 16 Oct
    $first = app(PaymentService::class)->recordAndAllocate($customer, null, '2400.00', 'CASH', Carbon::parse('2026-09-10 10:00', 'Africa/Nairobi'), $this->admin, 'C1');
    app(PaymentService::class)->recordAndAllocate($customer, null, '2600.00', 'CASH', Carbon::parse('2026-10-10 10:00', 'Africa/Nairobi'), $this->admin, 'C2');

    app(PaymentReversalService::class)->transfer($first, ($this->installation)()->connection->customer, $this->admin, 'Belongs to a neighbour');

    // The later payment now pays the oldest bill first: only September is unpaid, 28 days overdue on
    // 13 Nov, so not yet due for disconnection (August, had it stayed unpaid, would be 58 days).
    $this->travelTo(Carbon::parse('2026-11-13 09:00:00', 'Africa/Nairobi'));
    expect($august->fresh()->status)->toBe('PAID')->and($september->fresh()->status)->toBe('PARTIALLY_PAID')
        ->and(($this->onList)($customer))->toBeFalse();
});

it('reviews a statement receipt recorded with a different amount, and reopens one whose payment is reversed', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $typo = app(PaymentService::class)->recordAndAllocate($customer, null, '1500.00', 'MPESA', now()->subDay(), $this->admin, 'TKD0000001');
    app(PaymentService::class)->recordAndAllocate($customer, null, '200.00', 'MPESA', now()->subDay(), $this->admin, 'TKD0000002');
    $path = (string) tempnam(sys_get_temp_dir(), 'stmt-');
    file_put_contents($path, "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n"
        ."TKD0000001,19/11/2026 10:00:00,Pay Bill,Completed,150.00,,2547****678 - X,8104670\n"
        ."TKD0000002,19/11/2026 11:00:00,Pay Bill,Completed,200.00,,2547****678 - X,8104670\n");
    app(MpesaPayments::class)->stageStatement(new UploadedFile($path, 'statement.csv', 'text/csv', null, true), $this->admin);

    expect(MpesaTransaction::query()->where('trans_id', 'TKD0000001')->value('note'))->toContain('recorded in the app as KES 1,500.00')
        ->and(MpesaTransaction::query()->where('trans_id', 'TKD0000002')->value('status'))->toBe(MpesaTransaction::ALREADY_RECORDED);

    app(PaymentReversalService::class)->reverse(Payment::query()->where('transaction_reference', 'TKD0000002')->sole(), $this->admin, 'Wrong customer entered');
    expect(MpesaTransaction::query()->where('trans_id', 'TKD0000002')->value('status'))->toBe(MpesaTransaction::NEEDS_REVIEW)
        ->and($typo->fresh()->reversed_at)->toBeNull();
});

it('reverses only the wrong one of two payments typed with the same code', function () {
    $a = ($this->installation)()->connection->customer;
    $b = ($this->installation)()->connection->customer;
    $real = app(PaymentService::class)->recordAndAllocate($a, null, '500.00', 'MPESA', now(), $this->admin, 'TKA1B2C3D4');
    $wrong = app(PaymentService::class)->recordAndAllocate($b, null, '500.00', 'MPESA', now(), $this->admin, 'TKA1B2C3D4', allowRepeatedReference: true);

    app(PaymentReversalService::class)->reverse($wrong, $this->admin, 'Entered twice by mistake');

    expect($real->fresh()->reversed_at)->toBeNull()->and($wrong->fresh()->reversed_at)->not->toBeNull();
});

it('sets aside a receipt the statement shows M-Pesa reversed', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'stmt-');
    file_put_contents($path, "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.,Linked Transaction ID\n"
        ."TKA0000006,19/11/2026 10:00:00,Pay Bill,Completed,650.00,,2547****678 - X,8104670,\n"
        ."TKA0000007,19/11/2026 12:00:00,Reversal for TKA0000006,Completed,,-650.00,,,TKA0000006\n");
    app(MpesaPayments::class)->stageStatement(new UploadedFile($path, 'statement.csv', 'text/csv', null, true), $this->admin);

    expect(MpesaTransaction::query()->where('trans_id', 'TKA0000006')->value('status'))->toBe(MpesaTransaction::IGNORED);
});

it('takes a cash refund off cash on hand', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin);
    app(AccountSettlementService::class)->refundCredit($customer, '400.00', 'cash', 'R-1', 'Overpaid', $this->admin);

    expect(app(CashUp::class)->day(now())['cashOnHand'])->toBe('600.00');
});

it('refuses to deactivate a customer who still owes or is owed money', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->opening)($customer, '300.00');
    $installation->connection->update(['status' => 'CLOSED']);

    expect(fn () => app(CustomerConnectionLifecycleService::class)->saveCustomer($customer->id, ['status' => 'INACTIVE'], $this->admin))
        ->toThrow(ValidationException::class, 'still owes KES 300.00');
});

it('never asks a customer in credit to pay a printed bill', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $bill = ($this->billOn)($installation, '2026-10-01', '7.62', '2026-11-10'); // 762.00
    ($this->opening)($customer, '-1000.00', '2026-11-15');

    $document = app(BillingDocuments::class)->bill($bill);
    expect($document['outstanding'])->toBe('0.00')->and($document['creditCovers'])->toBe('762.00');
});

it('keeps matched statement rows that were never confirmed in the queue', function () {
    $customer = ($this->installation)()->connection->customer;
    $path = (string) tempnam(sys_get_temp_dir(), 'stmt-');
    file_put_contents($path, "Receipt No.,Completion Time,Details,Transaction Status,Paid In,Withdrawn,Other Party Info,A/C No.\n"
        ."TKB1000001,19/11/2026 10:00:00,Pay Bill,Completed,800.00,,2547****678 - X,{$customer->customer_number}\n");
    app(MpesaPayments::class)->stageStatement(new UploadedFile($path, 'statement.csv', 'text/csv', null, true), $this->admin);

    // The admin left the page without confirming: the matched row still shows under Needs attention.
    Livewire\Livewire::test('admin.payments.mpesa')->assertSee('TKB1000001');
});
