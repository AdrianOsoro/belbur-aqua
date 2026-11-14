<?php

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
use App\Mpesa\MpesaPayments;
use App\Queries\CollectionsWorklist;
use App\Services\AccountSettlementService;
use App\Services\ConnectionChangeService;
use App\Services\ConnectionStatusService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Fixes from the fifth round of the pre-launch deep test.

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
        $customer = Customer::create(['customer_number' => "R5-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R5-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R5-M-{$n}", 'status' => 'INSTALLED'])->id,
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

it('sends a flagged edited bill text when an administrator sends it on its own', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['body' => 'Edited: KES 500.00', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '200.00', 'CASH', now(), $this->admin);

    expect(app(Messenger::class)->release([$text->fresh()], oneByOne: true))->toBe(1)
        ->and($text->fresh()->status)->not->toBe(SmsMessage::SKIPPED);
});

it('does not retry a warning the network reported blacklisted', function () {
    $customer = ($this->installation)()->connection->customer;
    $warning = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':2026-10-16',
        'phone' => '254712345678', 'body' => 'old', 'status' => SmsMessage::SENT, 'provider_message_id' => 'ATX-9']);
    $this->post('/sms/delivery/'.str_repeat('t', 40), ['id' => 'ATX-9', 'status' => 'Failed', 'failureReason' => 'UserInBlacklist'])->assertOk();
    expect($warning->fresh()->status)->toBe(SmsMessage::FAILED);

    app(CustomerNotifications::class)->disconnectionWarning($customer, '1500.00', '16 Oct 2026');

    expect($warning->fresh()->status)->toBe(SmsMessage::FAILED)->and($warning->fresh()->body)->toBe('old');
});

it('offers an overdue reminder again once a missing phone is added', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-01'); // 500 due 16 Nov
    SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:'.$bill->id,
        'phone' => null, 'body' => 'old', 'status' => SmsMessage::SKIPPED, 'error' => 'No valid mobile number on the customer\'s account.']);
    $this->travelTo(Carbon::parse('2026-11-25 09:00:00', 'Africa/Nairobi'));

    expect(app(CollectionsWorklist::class)->dueForReminder()->pluck('id')->map(fn ($id) => (int) $id))->toContain($bill->id);
});

it('does not send a second STOP confirmation to a phone already opted out', function () {
    ($this->installation)();
    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'STOP'])->assertOk();
    $this->travel(11)->minutes();
    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'S.T.O.P'])->assertOk();

    expect(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(1);
});

it('does not resend an older corrected text once a later correction went out', function () {
    config(['sms.bill_review' => false]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    $first = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();
    // A later correction that went out (since round 9 a failed one is re-used by the next correction, so the
    // later one is made directly here).
    SmsMessage::query()->create(['customer_id' => $first->customer_id, 'kind' => 'bill_issued', 'subject' => 'bill:'.$bill->id.':corrected:999999',
        'phone' => $first->phone, 'body' => 'Corrected again', 'status' => SmsMessage::SENT, 'sent_at' => now()]);
    $first->update(['status' => SmsMessage::FAILED]);

    app(Messenger::class)->retry($first->fresh());

    expect($first->fresh()->status)->toBe(SmsMessage::SKIPPED);
});

it('reverses only the M-Pesa shares of a split receipt, never a bank payment with the same reference', function () {
    $a = ($this->installation)()->connection->customer;
    $b = ($this->installation)()->connection->customer;
    $c = ($this->installation)()->connection->customer;
    $receipt = app(MpesaPayments::class)->receiveNotification(['TransID' => 'SKA1B2C3D4', 'TransAmount' => '1000.00', 'TransTime' => '20261119100000']);
    app(MpesaPayments::class)->split($receipt, [['customer' => $a, 'amount' => '600.00'], ['customer' => $b, 'amount' => '400.00']], $this->admin);
    // A bank reference equal to a known M-Pesa code needs confirming.
    expect(fn () => app(PaymentService::class)->recordAndAllocate($c, null, '2500.00', 'BANK', now(), $this->admin, 'SKA1B2C3D4'))->toThrow(ValidationException::class);
    $bank = app(PaymentService::class)->recordAndAllocate($c, null, '2500.00', 'BANK', now(), $this->admin, 'SKA1B2C3D4', allowRepeatedReference: true);

    $share = Payment::query()->where('customer_id', $a->id)->sole();
    app(PaymentReversalService::class)->reverse($share, $this->admin, 'Split on the wrong accounts');

    expect($bank->fresh()->reversed_at)->toBeNull();
});

it('lets a receipt reported again with another amount be kept as recorded or corrected', function () {
    $customer = ($this->installation)()->connection->customer;
    $mpesa = app(MpesaPayments::class);
    $payload = ['TransID' => 'SKB1B2C3D4', 'TransAmount' => '1000.00', 'TransTime' => '20261119100000'];
    $mpesa->assign($mpesa->receiveNotification($payload), $customer, $this->admin);
    $row = $mpesa->receiveNotification(array_replace($payload, ['TransAmount' => '1500.00']));
    expect($row->status)->toBe(MpesaTransaction::NEEDS_REVIEW);

    $corrected = $mpesa->correctAmount($row, '1500.00', $this->admin, 'Statement line checked');
    expect($corrected->status)->toBe(MpesaTransaction::NEEDS_REVIEW)->and($corrected->amount)->toBe('1500.00');
    $mpesa->assign($corrected, $customer, $this->admin);
    expect(MpesaPayments::liveTotal('SKB1B2C3D4'))->toBe('1500.00');
});

it('closes a connection the same day its meter was read', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-20');

    app(ConnectionChangeService::class)->close($installation->connection, '5.5', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);

    expect($installation->connection->fresh()->status)->toBe('CLOSED');
});

it('bills water used before a disconnection when the connection is closed with a higher reading', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-10-02');
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-10-19'), 'Arrears', $this->admin);

    app(ConnectionChangeService::class)->close($installation->connection->fresh(), '12', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);

    expect(Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', '2026-10-01')->value('consumption'))->toBe('7.0000');
});

it('refuses a disconnection dated before the meter was last read', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-10-01');

    expect(fn () => app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-09-15'), 'Arrears', $this->admin))
        ->toThrow(ValidationException::class);
});

it('takes a cash refund without an M-Pesa or bank reference', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);

    $refund = app(AccountSettlementService::class)->refundCredit($customer, '200.00', 'cash', '', 'Moving away', $this->admin);

    expect($refund->refund_method)->toBe('CASH');
});

it('records the rest of a receipt after a second correction instead of replaying the first rest', function () {
    $customer = ($this->installation)()->connection->customer;
    $mpesa = app(MpesaPayments::class);
    $payload = ['TransID' => 'SKQ1000001', 'TransAmount' => '1000.00', 'TransTime' => '20261119100000'];
    $mpesa->assign($mpesa->receiveNotification($payload), $customer, $this->admin);
    $row = $mpesa->receiveNotification(array_replace($payload, ['TransAmount' => '1500.00']));
    $mpesa->assign($mpesa->correctAmount($row, '1500.00', $this->admin, 'Statement'), $customer, $this->admin);
    $row = $mpesa->receiveNotification(array_replace($payload, ['TransAmount' => '2000.00']));
    $mpesa->assign($mpesa->correctAmount($row, '2000.00', $this->admin, 'Statement again'), $customer, $this->admin);

    expect(MpesaPayments::liveTotal('SKQ1000001'))->toBe('2000.00');
});

it('sends the bill text when it and its correction are both waiting in the queue', function () {
    config(['sms.bill_review' => false, 'sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.test_mode' => false]);
    Queue::fake();
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    $original = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $correction = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();
    $correction->update(['status' => SmsMessage::QUEUED]);

    expect(app(Messenger::class)->checkBeforeSend($original->fresh()))->toBeTrue();
});

it('closes a connection with a real reading below an estimate, lowering the estimate', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin); // 15

    app(ConnectionChangeService::class)->close($installation->connection, '12', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);

    expect($installation->connection->fresh()->status)->toBe('CLOSED')
        ->and(Bill::query()->whereDate('billing_period', '2026-10-01')->value('current_reading'))->toBe('12.0000');
});
