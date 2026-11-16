<?php

use App\Health\Checks\Issues\IgnoredReceiptRecorded;
use App\Models\AccountAdjustment;
use App\Models\Activity;
use App\Models\Bill;
use App\Models\BillingPeriod;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MeterReading;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentArrangement;
use App\Models\SmsCampaign;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Models\WorkOrder;
use App\Mpesa\MpesaPayments;
use App\Queries\BillTextInbox;
use App\Queries\CollectionsWorklist;
use App\Queries\FinancialReports;
use App\Services\AccountAdjustmentService;
use App\Services\AccountService;
use App\Services\AccountSettlementService;
use App\Services\BillingPeriodService;
use App\Services\CashDepositService;
use App\Services\CollectionAgreementService;
use App\Services\ConnectionChangeService;
use App\Services\ConnectionStatusService;
use App\Services\CustomerConnectionLifecycleService;
use App\Services\CutoverService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\MeterService;
use App\Services\MeterStockService;
use App\Services\MissedReadingService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Services\ServiceFeeService;
use App\Services\WorkOrderService;
use App\Sms\CustomerNotifications;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Sms\SelfService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Fixes from the seventh round of the pre-launch deep test.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'billing.reading_cutoff_day' => 25,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00', 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'R7', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function () use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "R7-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R7-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R7-M-{$n}", 'status' => 'INSTALLED'])->id,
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

it('builds a queued bill text again with corrected figures before it is sent', function () {
    config(['sms.bill_review' => false, 'sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    $original = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    expect($original->status)->toBe(SmsMessage::QUEUED);
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');

    expect(app(Messenger::class)->checkBeforeSend($original->fresh()))->toBeTrue()
        ->and($original->fresh()->body)->toContain('600.00')->not->toContain('700.00');
});

it('sends a correction of an older bill after a later bill was issued', function () {
    config(['sms.bill_review' => false]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-09-01', '5', '2026-10-02');
    SmsMessage::query()->where('subject', 'bill:'.$bill->id)->update(['status' => SmsMessage::SENT, 'sent_at' => now()->subMonth()]);
    ($this->billOn)($installation, '2026-10-01', '9', '2026-11-02');
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    $correction = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();

    app(Messenger::class)->release([$correction], oneByOne: true);

    expect($correction->fresh()->status)->not->toBe(SmsMessage::SKIPPED);
});

it('puts an edited test-week bill text back for review when the account changed', function () {
    config(['sms.bill_review' => false]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::LOGGED, 'body' => 'Edited bill', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '200.00', 'CASH', now(), $this->admin);
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();

    app(Messenger::class)->sendLogged([$text->fresh()]);

    expect($text->fresh()->status)->toBe(SmsMessage::HELD);
});

it('cuts whole lines from the end of a text that is too long', function () {
    $body = str_repeat('Amount line with figures. ', 14)."\n".str_repeat('More figures here. ', 4)."\nQueries: call 0712345678";

    expect(Messenger::plain($body))->not->toContain('Queries')->and(Messenger::plain($body))->toEndWith('here.');
});

it('bills the standing fee for the disconnection month when a disconnected connection closes with no more use', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-10-02');
    ($this->billOn)($installation, '2026-10-01', '9', '2026-11-02');
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-10'), 'Arrears', $this->admin);

    app(ConnectionChangeService::class)->close($installation->connection->fresh(), '9', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);

    $november = Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', '2026-11-01')->sole();
    expect($november->consumption)->toBe('0.0000')->and($november->total_charges)->toBe('200.00');
});

it('says to reopen a closed estimated month when a disconnected close is above its estimate', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin); // 15
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    app(BillingPeriodService::class)->close(Carbon::parse('2026-10-01'), $this->admin);
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-01'), 'Arrears', $this->admin);

    try {
        app(ConnectionChangeService::class)->close($installation->connection->fresh(), '18', Carbon::parse('2026-11-26'), 'Moved out', $this->admin);
        $this->fail('Expected a refusal');
    } catch (ValidationException $e) {
        expect(collect($e->errors())->flatten()->first())->toContain('Reopen October 2026');
    }
});

it('closes in the estimated month itself with the real reading', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00', 'Africa/Nairobi'));
    $estimate = app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin); // 15, dated in October
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));

    app(ConnectionChangeService::class)->close($installation->connection, '13', Carbon::parse('2026-10-31'), 'Moved out', $this->admin);

    expect($installation->connection->fresh()->status)->toBe('CLOSED')
        ->and(Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', '2026-10-01')->where('status', '!=', 'VOID')->value('current_reading'))->toBe('13.0000');
});

it('treats a meter typed with spaces, lower case or leading zeros as the one already registered', function () {
    Meter::create(['meter_number' => '23103112', 'status' => 'INSTALLED']);
    Meter::create(['meter_number' => 'AB77', 'status' => 'AVAILABLE']);

    expect(fn () => Meter::takeForInstall('2310 3112'))->toThrow(ValidationException::class)
        ->and(fn () => Meter::takeForInstall('023103112'))->toThrow(ValidationException::class)
        ->and(Meter::takeForInstall('ab 77')->meter_number)->toBe('AB77')
        ->and(Meter::query()->count())->toBe(2);
});

it('refuses a hand-typed M-Pesa payment under a receipt M-Pesa reversed, and asks to confirm one set aside', function () {
    $customer = ($this->installation)()->connection->customer;
    $row = fn (string $code, string $note, string $status = MpesaTransaction::IGNORED, bool $reversed = false) => MpesaTransaction::query()->create(['trans_id' => $code, 'amount' => '1000.00',
        'paid_at' => now(), 'source' => 'STATEMENT', 'status' => $status, 'note' => $note, 'mpesa_reversed_at' => $reversed ? now() : null]);
    $row('SKI7000001', 'M-Pesa reversed this receipt (statement row 3): no money was received.', reversed: true);
    $row('SKI7000002', 'Staff test payment, refunded');
    // The reversal is data: a note rewritten since (a move, a repeat notification) does not undo it (round 8).
    $row('SKI7000003', 'Moved from C1 to C2: wrong account', MpesaTransaction::NEEDS_REVIEW, reversed: true);
    $record = fn (string $code, bool $confirm = false) => app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'MPESA', now(), $this->admin, $code, allowRepeatedReference: $confirm);

    expect(fn () => $record('SKI7000001', true))->toThrow(ValidationException::class)
        ->and(fn () => $record('SKI7000002'))->toThrow(ValidationException::class)
        ->and(fn () => $record('SKI7000003', true))->toThrow(ValidationException::class)
        ->and($record('SKI7000002', true)->amount)->toBe('1000.00')
        // Confirmed as this customer's: no longer set aside.
        ->and(MpesaTransaction::query()->where('trans_id', 'SKI7000002')->value('status'))->toBe(MpesaTransaction::RECORDED)
        ->and(app(IgnoredReceiptRecorded::class)->query()->count())->toBe(0);
});

it('does not close a matched receipt quietly when it was typed in by hand for another customer', function () {
    $sender = ($this->installation)()->connection->customer;
    $other = ($this->installation)()->connection->customer;
    $row = MpesaTransaction::query()->create(['trans_id' => 'SKM7000003', 'amount' => '700.00', 'paid_at' => now(), 'source' => 'C2B',
        'status' => MpesaTransaction::MATCHED, 'customer_id' => $sender->id]);
    app(PaymentService::class)->recordAndAllocate($other, null, '700.00', 'MPESA', now(), $this->admin, 'SKM7000003');

    expect(fn () => app(MpesaPayments::class)->assign($row, $sender, $this->admin))->toThrow(ValidationException::class);
    expect(app(MpesaPayments::class)->keepAsRecorded($row->fresh(), $this->admin)->status)->toBe(MpesaTransaction::ALREADY_RECORDED);
});

it('skips bill texts waiting for approval once their bill is past its due date', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-09-01', '5', '2026-10-02'); // due 17 Oct
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    expect($text->status)->toBe(SmsMessage::HELD);

    expect(Messenger::skipPastDueHeld())->toBe(1)
        ->and($text->fresh()->status)->toBe(SmsMessage::SKIPPED);
});

it('refuses to save customer details someone else changed since the form opened', function () {
    $customer = ($this->installation)()->connection->customer;
    $form = Livewire::test('admin.customers.manage-customers')->call('editCustomer', $customer->id);
    $this->travel(1)->seconds();
    $customer->update(['phone' => '0711222333']);

    $form->set('name', 'Renamed')->call('saveCustomer')->assertHasErrors('name');
    expect($customer->fresh()->phone)->toBe('0711222333');
});

// Round 8.

it('writes letters with marks plainly so a text keeps the cheap alphabet', function () {
    expect(Messenger::plain('Dear Wanjirũ Mũthoni Kĩmani, é'))->toBe('Dear Wanjiru Muthoni Kimani, e');
});

it('keeps the amounts, how to pay and the due date of a bill text for a very long name', function () {
    config(['billing.business.phone' => '0700000000', 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670']);
    $installation = ($this->installation)();
    $installation->connection->customer->update(['name' => mb_substr(str_repeat('Stanley Kipkurui Koskei Catherine Chelangat ', 4), 0, 150)]);
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');

    $body = Messenger::plain(app(CustomerNotifications::class)->billBody($bill->fresh()));

    expect($body)->toContain('TOTAL DUE')->toContain('Paybill 522533')->toContain('Pay by ')
        ->and(MessageTemplate::parts($body))->toBeLessThanOrEqual(2);
});

it('keeps a correction on Bill texts while its bill text is being sent, instead of dropping it', function () {
    config(['sms.bill_review' => false, 'sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    $correction = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();

    $correction->update(['status' => SmsMessage::QUEUED]);

    expect(app(Messenger::class)->checkBeforeSend($correction->fresh()))->toBeFalse()
        ->and($correction->fresh()->status)->toBe(SmsMessage::HELD)->and($correction->fresh()->error)->toStartWith('Waiting:');
});

it('tries the failed texts again together, but not numbers the network refuses for good', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $make = fn (string $error) => SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello',
        'status' => SmsMessage::FAILED, 'error' => $error]);
    $credit = $make('Not enough SMS credit (InsufficientBalance)');
    $blocked = $make('Not delivered: the customer has blocked promotional texts (UserInBlacklist)');

    expect(app(Messenger::class)->retryFailed())->toBe(1)
        ->and($credit->fresh()->status)->toBe(SmsMessage::QUEUED)->and($blocked->fresh()->status)->toBe(SmsMessage::FAILED);
});

it('adds a meter typed with a space to stock as one meter', function () {
    $result = app(MeterStockService::class)->addToStock("2310 3325, AB 77\n4455", $this->admin);

    expect($result['added'])->toBe(['23103325', 'AB77', '4455']);
});

it('sends a matched receipt partly typed in by hand for another customer to review', function () {
    $sender = ($this->installation)()->connection->customer;
    $other = ($this->installation)()->connection->customer;
    $row = MpesaTransaction::query()->create(['trans_id' => 'SKM8000001', 'amount' => '1000.00', 'paid_at' => now(), 'source' => 'C2B',
        'status' => MpesaTransaction::MATCHED, 'customer_id' => $sender->id]);
    app(PaymentService::class)->recordAndAllocate($other, null, '500.00', 'MPESA', now(), $this->admin, 'SKM8000001');

    expect(fn () => app(MpesaPayments::class)->assign($row, $sender, $this->admin))->toThrow(ValidationException::class);
    expect(MpesaPayments::liveTotal('SKM8000001'))->toBe('500.00');
});

it('refuses a close for the rest of a month billed on a meter replaced in it, with a clear message', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    ($this->billOn)($installation, '2026-11-01', '9', '2026-11-19');
    $installation->update(['removed_at' => now()]);
    $new = MeterInstallation::create(['connection_id' => $installation->connection_id, 'meter_id' => Meter::create(['meter_number' => 'R8-NEW', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-11-19', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);

    try {
        app(ConnectionChangeService::class)->close($installation->connection->fresh(), '2', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);
        $this->fail('Expected a refusal');
    } catch (ValidationException $e) {
        expect(collect($e->errors())->flatten()->first())->toContain('already billed on the meter replaced this month');
    }
});

// Round 9.

it('splits meters pasted with tabs or spaces between full numbers, and keeps a grouped number together', function () {
    $result = app(MeterStockService::class)->addToStock("91000001\t91000002\n91000004 91000005\n2310 3399", $this->admin);

    expect($result['added'])->toBe(['91000001', '91000002', '91000004', '91000005', '23103399']);
});

it('does not send a second disconnection warning when two waited while paused', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19'); // owes something
    $customer = $installation->connection->customer;
    $make = fn (string $subject) => SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => $subject,
        'phone' => '+254712345678', 'body' => 'Warning', 'status' => SmsMessage::QUEUED]);
    $first = $make('customer:'.$customer->id.':2026-09-16');
    $second = $make('customer:'.$customer->id.':2026-10-16');

    expect(app(Messenger::class)->checkBeforeSend($second->fresh()))->toBeFalse()
        ->and($second->fresh()->error)->toContain('already warned recently');
});

it('re-uses a failed corrected text for the next correction instead of adding another', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    SmsMessage::query()->where('subject', 'bill:'.$bill->id)->update(['status' => SmsMessage::SENT, 'sent_at' => now()]);
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread');
    SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->update(['status' => SmsMessage::FAILED, 'error' => 'Not enough SMS credit (InsufficientBalance)']);
    app(MeterReadingCorrectionService::class)->correct($bill->meterReading->fresh(), '3', $this->admin, 'Misread again');

    $corrections = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->get();
    expect($corrections)->toHaveCount(1)->and($corrections[0]->status)->toBe(SmsMessage::HELD);
});

it('does not bill a month with no supply when a connection is closed on the 1st', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'Africa/Nairobi'));
    ($this->billOn)($installation, '2026-11-01', '9', '2026-12-01');

    app(ConnectionChangeService::class)->close($installation->connection->fresh(), '9', Carbon::parse('2026-12-01'), 'Moved out', $this->admin);

    expect(Bill::query()->where('connection_id', $installation->connection_id)->whereDate('billing_period', '2026-12-01')->exists())->toBeFalse();
});

it('corrects a mistyped final reading after a change of owner, moving the new owner\'s start with it', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $newOwner = Customer::create(['customer_number' => 'R9-NEW', 'name' => 'New owner', 'status' => 'ACTIVE', 'phone' => '0712345679']);
    $new = app(ConnectionChangeService::class)->changeOwner($installation->connection, $newOwner, '45', Carbon::parse('2026-11-20'), $this->admin);
    $final = MeterReading::query()->where('meter_installation_id', $installation->id)->latest('id')->first();

    app(MeterReadingCorrectionService::class)->correct($final, '9', $this->admin, 'Typed 45 for 9');

    expect((string) $installation->fresh()->final_reading)->toBe('9.0000')
        ->and((string) $new->meterInstallations()->first()->initial_reading)->toBe('9.0000');
});

it('refuses an account adjustment dated in the future or in a closed month', function () {
    $customer = ($this->installation)()->connection->customer;
    $record = fn (string $date) => app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '100', Carbon::parse($date), $this->admin, 'Test');
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    app(BillingPeriodService::class)->close(Carbon::parse('2026-10-01'), $this->admin, 'Test: meter not read');

    expect(fn () => $record('2026-12-05'))->toThrow(ValidationException::class)
        ->and(fn () => $record('2026-10-15'))->toThrow(ValidationException::class)
        ->and($record('2026-11-26')->amount)->toBe('100.00');
});

// Round 10.

it('does not record M-Pesa money already typed in as a bank payment again', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'BANK', now(), $this->admin, 'SZB1000001');
    $row = MpesaTransaction::query()->create(['trans_id' => 'SZB1000001', 'amount' => '1000.00', 'paid_at' => now(), 'source' => 'C2B',
        'status' => MpesaTransaction::MATCHED, 'customer_id' => $customer->id]);

    expect(fn () => app(MpesaPayments::class)->assign($row, $customer, $this->admin))->toThrow(ValidationException::class);
    expect(Payment::query()->where('transaction_reference', 'SZB1000001')->count())->toBe(1);
});

it('refuses a second opening balance for a customer', function () {
    $customer = ($this->installation)()->connection->customer;
    $service = app(AccountAdjustmentService::class);
    $service->record($customer, 'OPENING_BALANCE', '1500', now(), $this->admin, 'Opening');

    expect(fn () => $service->record($customer, 'OPENING_BALANCE', '1500', now(), $this->admin, 'Again'))->toThrow(ValidationException::class);
});

it('closes a connection on the 1st with no water since the last bill without billing the new month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-27');
    $this->travelTo(Carbon::parse('2026-11-01 10:00:00', 'Africa/Nairobi'));

    app(ConnectionChangeService::class)->close($installation->connection->fresh(), '5', Carbon::parse('2026-11-01'), 'Moved out', $this->admin);

    expect($installation->connection->fresh()->status)->toBe('CLOSED')
        ->and(Bill::query()->where('connection_id', $installation->connection_id)->count())->toBe(1);
});

// Round 11.

it('asks to confirm a bank payment under a code already recorded as M-Pesa', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'MPESA', now(), $this->admin, 'SA91000001');

    expect(fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'BANK', now(), $this->admin, 'SA91000001'))->toThrow(ValidationException::class);
});

it('does not send a plan text once the plan is cancelled', function () {
    $customer = ($this->installation)()->connection->customer;
    $plan = PaymentArrangement::query()->create(['customer_id' => $customer->id, 'status' => 'CANCELLED', 'total_amount' => '1000.00', 'created_by' => $this->admin->id]);
    $text = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'arrangement_agreed', 'subject' => 'plan:'.$plan->id,
        'phone' => '+254712345678', 'body' => 'Plan agreed', 'status' => SmsMessage::QUEUED]);

    expect(app(Messenger::class)->checkBeforeSend($text->fresh()))->toBeFalse()
        ->and($text->fresh()->error)->toContain('no longer active');
});

it('refuses a refund cent fractions', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);

    expect(fn () => app(AccountSettlementService::class)->refundCredit($customer, '100.005', 'cash', '', 'Test', $this->admin))->toThrow(ValidationException::class);
});

// Round 13.

it('ends a payment plan as done when the debt is written off, without reminding', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $customer = $installation->connection->customer;
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '700', 2, now()->addDays(2), 'WEEKLY', $this->admin, notify: false);
    app(AccountSettlementService::class)->writeOff($customer, '700', 'Hardship case agreed by the office', $this->admin);

    expect($agreements->remindUpcoming())->toBe(0)
        ->and($agreements->review($plan))->toBe('completed');
});

it('refuses a payment onto an inactive customer', function () {
    $customer = Customer::create(['customer_number' => 'R13-INACT', 'name' => 'Gone', 'status' => 'INACTIVE', 'phone' => '0712345670']);

    expect(fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '100.00', 'CASH', now(), $this->admin))->toThrow(ValidationException::class);
});

it('takes a little water read on the 1st into the previous month instead of billing a new month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-28');
    $this->travelTo(Carbon::parse('2026-11-01 10:00:00', 'Africa/Nairobi'));

    app(ConnectionChangeService::class)->close($installation->connection->fresh(), '5.5', Carbon::parse('2026-11-01'), 'Moved out', $this->admin);

    expect(Bill::query()->where('connection_id', $installation->connection_id)->where('status', '!=', 'VOID')->pluck('billing_period')->map(fn ($d) => $d->format('Y-m'))->all())->toBe(['2026-10'])
        ->and(Bill::query()->where('connection_id', $installation->connection_id)->where('status', '!=', 'VOID')->value('current_reading'))->toBe('5.5000');
});

// Round 14.

it('asks before recording the same cash payment twice, even from two screens at once', function () {
    $customer = ($this->installation)()->connection->customer;
    $pay = fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '1100.00', 'CASH', now(), $this->admin, askIfRepeated: true);
    $pay();

    expect($pay)->toThrow(ValidationException::class);
    expect(Payment::query()->where('customer_id', $customer->id)->count())->toBe(1);
});

it('refuses a new service fee on an inactive customer', function () {
    $installation = ($this->installation)();
    $installation->connection->customer->update(['status' => 'INACTIVE']);

    expect(fn () => app(ServiceFeeService::class)->create($installation->connection->fresh(), '2500', '0', now(), $this->admin))->toThrow(ValidationException::class);
});

// Round 15.

it('does not refund credit that only came from a write-off', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Customer moved away, untraceable', $this->admin);
    AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '300.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Bill corrected', 'created_by' => $this->admin->id]);

    expect(fn () => $settle->refundCredit($customer, '300', 'cash', '', 'Moving away', $this->admin))->toThrow(ValidationException::class);
});

// Round 16.

it('refunds money paid after a write-off', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Customer moved away, untraceable', $this->admin);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);

    expect($settle->refundCredit($customer, '500', 'cash', '', 'Overpaid', $this->admin)->amount)->toBe('500.00');
});

it('asks which hand adjustment is the opening balance instead of guessing', function () {
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['legacy_customer_id' => 'R16-1']);
    $tap = AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '200.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Tap replaced: parts', 'created_by' => $this->admin->id]);
    $cutover = app(CutoverService::class);

    expect(fn () => $cutover->confirmOpeningBalance($customer, '200.00', now(), $this->admin, 'Sheet'))->toThrow(ValidationException::class);
    $cutover->confirmOpeningBalance($customer, '200.00', now(), $this->admin, 'Sheet', postOverHandAdjustments: true);

    expect(app(AccountService::class)->accountBalance($customer))->toBe('400.00')
        ->and($tap->fresh()->type)->toBe('DEBIT_ADJUSTMENT');
});

it('does not count a warning about one debt for a different one that fell due the next day', function () {
    Queue::fake();
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-02'); // KES 1,200 due 17 Sep
    $customer = $installation->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-17 09:00:00', 'Africa/Nairobi'));
    $warning = fn (string $utc) => SmsMessage::query()->forceCreate(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':x'.$utc,
        'phone' => '+254712345678', 'body' => 'Warning', 'status' => SmsMessage::SENT, 'created_at' => $utc, 'updated_at' => $utc]);
    $warnedAt = fn () => app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first()?->warned_at;

    // 16 Oct 09:00 in Nairobi: about a debt due 16 Sep (paid since), before this one was due for disconnection.
    $warning('2026-10-16 06:00:00');
    expect($warnedAt())->toBeNull();
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '17 Sep 2026');
    expect(SmsMessage::query()->where('subject', 'customer:'.$customer->id.':2026-09-17')->exists())->toBeTrue();
    // Counted for the field list once it has gone out (one still in the queue has reached nobody).
    SmsMessage::query()->where('subject', 'customer:'.$customer->id.':2026-09-17')->update(['status' => SmsMessage::SENT, 'sent_at' => now()]);

    // Just after midnight on 17 Oct in Nairobi it is about this debt.
    $warning('2026-10-16 21:30:00');
    expect((string) $warnedAt())->toBe('2026-10-17 06:00:00');
});

it('warns again after collections resume a second time on the day of a warning', function () {
    Queue::fake();
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-01'); // due 16 Sep
    $customer = $installation->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-20 10:00:00', 'Africa/Nairobi'));
    app(CollectionAgreementService::class)->hold($customer, Carbon::parse('2026-10-28'), 'Checking a cash claim', $this->admin);
    $warnings = fn () => SmsMessage::query()->where('customer_id', $customer->id)->where('kind', 'disconnection_warning')->pluck('subject');

    $this->travelTo(Carbon::parse('2026-10-29 09:00:00', 'Africa/Nairobi'));
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '16 Sep 2026');
    SmsMessage::query()->where('customer_id', $customer->id)->update(['status' => SmsMessage::SENT]);
    $this->travelTo(Carbon::parse('2026-10-29 15:00:00', 'Africa/Nairobi'));
    $hold = app(CollectionAgreementService::class)->hold($customer, Carbon::parse('2026-11-05'), 'Another cash claim', $this->admin);
    app(CollectionAgreementService::class)->releaseHold($hold, $this->admin);
    expect(app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first()?->warned_at)->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-30 09:00:00', 'Africa/Nairobi'));
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '16 Sep 2026');

    expect($warnings())->toHaveCount(2)
        ->and($warnings()->unique())->toHaveCount(2);
});

it('moves an open meter-fault job to the new owner with the meter', function () {
    $installation = ($this->installation)();
    $job = app(WorkOrderService::class)->raise('meter-fault:'.$installation->connection_id, ['type' => 'METER_FAULT', 'connection_id' => $installation->connection_id, 'title' => 'Meter broken'], $this->admin);
    $newOwner = Customer::create(['customer_number' => 'R17-NEW', 'name' => 'New owner', 'status' => 'ACTIVE', 'phone' => '0712345679']);

    $new = app(ConnectionChangeService::class)->changeOwner($installation->connection, $newOwner, '5', Carbon::parse('2026-11-20'), $this->admin);

    $job->refresh();
    expect($job->isOpen())->toBeTrue()
        ->and($job->connection_id)->toBe($new->id)
        ->and($job->customer_id)->toBe($newOwner->id)
        ->and($job->source)->toBe('meter-fault:'.$new->id);
});

it('cancels a meter-fault job when the connection closes and keeps the faulty meter out of stock', function () {
    $installation = ($this->installation)();
    $job = app(WorkOrderService::class)->raise('meter-fault:'.$installation->connection_id, ['type' => 'METER_FAULT', 'connection_id' => $installation->connection_id, 'title' => 'Meter broken'], $this->admin);

    app(ConnectionChangeService::class)->close($installation->connection, '5', Carbon::parse('2026-11-20'), 'Moved out', $this->admin);

    expect($job->fresh()->status)->toBe('CANCELLED')
        ->and(Meter::query()->whereKey($installation->meter_id)->value('status'))->toBe('FAULTY');
});

it('warns again under a new key when the days setting was raised after a warning', function () {
    Queue::fake();
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-01'); // due 16 Sep
    $customer = $installation->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-17 09:00:00', 'Africa/Nairobi'));
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '16 Sep 2026');
    SmsMessage::query()->where('customer_id', $customer->id)->update(['status' => SmsMessage::SENT]);

    config(['billing.collections.disconnect_after_days' => 35]);
    $this->travelTo(Carbon::parse('2026-10-21 09:00:00', 'Africa/Nairobi'));
    expect(app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first()?->warned_at)->toBeNull();
    app(CustomerNotifications::class)->disconnectionWarning($customer, '1200.00', '16 Sep 2026');

    expect(SmsMessage::query()->where('customer_id', $customer->id)->where('kind', 'disconnection_warning')->pluck('subject')->all())
        ->toContain('customer:'.$customer->id.':2026-09-16:w20261021');
});

it('does not count a warning older than a warning stands', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-01');
    $customer = $installation->connection->customer;
    SmsMessage::query()->forceCreate(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':2026-09-16',
        'phone' => '+254712345678', 'body' => 'Warning', 'status' => SmsMessage::SENT, 'created_at' => '2026-10-17 06:00:00', 'updated_at' => '2026-10-17 06:00:00']);
    $warnedAt = fn () => app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first()?->warned_at;

    $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'Africa/Nairobi'));
    expect($warnedAt())->not->toBeNull();
    $this->travelTo(Carbon::parse('2026-11-25 09:00:00', 'Africa/Nairobi'));
    expect($warnedAt())->toBeNull();
});

it('ends a hold at midnight in Nairobi, so a warning just after it counts', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-01');
    $customer = $installation->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-20 10:00:00', 'Africa/Nairobi'));
    app(CollectionAgreementService::class)->hold($customer, Carbon::parse('2026-10-28'), 'Checking a cash claim', $this->admin);
    SmsMessage::query()->forceCreate(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':night',
        'phone' => '+254712345678', 'body' => 'Warning', 'status' => SmsMessage::SENT, 'created_at' => '2026-10-28 22:30:00', 'updated_at' => '2026-10-28 22:30:00']);

    $this->travelTo(Carbon::parse('2026-10-29 09:00:00', 'Africa/Nairobi'));

    expect((string) app(CollectionsWorklist::class)->dueForDisconnection([$customer->id])->first()?->warned_at)->toBe('2026-10-28 22:30:00');
});

it('leaves a hold that already ran out alone when it is lifted from an old page', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-20 10:00:00', 'Africa/Nairobi'));
    $hold = app(CollectionAgreementService::class)->hold($customer, Carbon::parse('2026-10-28'), 'Checking a cash claim', $this->admin);
    $this->travelTo(Carbon::parse('2026-11-03 11:00:00', 'Africa/Nairobi'));

    app(CollectionAgreementService::class)->releaseHold($hold, $this->admin);

    expect($hold->fresh()->released_at)->toBeNull();
});

it('does not refund the same money twice after a write-off', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Customer moved away, untraceable', $this->admin);
    AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '800.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Bill corrected', 'created_by' => $this->admin->id]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin);
    $settle->refundCredit($customer, '1000', 'cash', '', 'Overpaid', $this->admin);
    $this->travel(5)->minutes();

    // 800 credit left: 100 beyond the write-off is theirs, the rest is written-off debt.
    expect(fn () => $settle->refundCredit($customer, '800', 'M-Pesa', 'RFD17A0001', 'Moving away', $this->admin))->toThrow(ValidationException::class)
        ->and($settle->refundCredit($customer, '100', 'M-Pesa', 'RFD17A0002', 'Moving away', $this->admin)->amount)->toBe('100.00');
});

it('does not refund a payment after a write-off that went on a new charge', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Customer moved away, untraceable', $this->admin);
    AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '500.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Bill corrected', 'created_by' => $this->admin->id]);
    $this->travel(1)->minutes();
    AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'DEBIT_ADJUSTMENT', 'amount' => '1000.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Meter tampering', 'created_by' => $this->admin->id]);
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin);

    expect(AccountSettlementService::refundableCredit($customer, '500.00'))->toBe('0.00');
});

it('does not make written-off debt refundable when a payment from before the write-off is corrected', function (string $how) {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700
    $customer = $installation->connection->customer;
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '300.00', 'CASH', now(), $this->admin, 'R18-1');
    $this->travel(1)->hours();
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '400', 'Hardship case agreed by the office', $this->admin);
    AccountAdjustment::query()->create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '200.00', 'adjustment_date' => now()->toDateString(),
        'reason' => 'Bill corrected', 'created_by' => $this->admin->id]);
    expect(AccountSettlementService::refundableCredit($customer, '200.00'))->toBe('0.00');
    $this->travel(1)->hours();

    $reversals = app(PaymentReversalService::class);
    match ($how) {
        're-recorded' => [$reversals->reverse($payment, $this->admin, 'Wrong receipt number typed'),
            app(PaymentService::class)->recordAndAllocate($customer, null, '300.00', 'CASH', now(), $this->admin, 'R18-1B')],
        'moved away and back' => $reversals->transfer(
            $reversals->transfer($payment, Customer::create(['customer_number' => 'R18-O', 'name' => 'Other', 'status' => 'ACTIVE']), $this->admin, 'Recorded on the wrong account'),
            $customer, $this->admin, 'Moved back: it was right'),
    };

    expect(app(AccountService::class)->accountBalance($customer))->toBe('-200.00')
        ->and(AccountSettlementService::refundableCredit($customer, '200.00'))->toBe('0.00')
        ->and(fn () => $settle->refundCredit($customer, '200', 'cash', '', 'Moving out', $this->admin))->toThrow(ValidationException::class);
})->with(['re-recorded', 'moved away and back']);

it('returns a meter reported broken as faulty when the connection is closed after the customer was deactivated', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $connection = $installation->connection;
    $customer = $connection->customer;
    $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Africa/Nairobi'));
    app(MissedReadingService::class)->report($installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->admin);
    app(ReadingService::class)->record($installation, Carbon::parse('2026-11-01'), now(), '7', $this->admin);
    $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Africa/Nairobi'));
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-12-01'), 'Leaving', $this->admin);
    $this->travel(1)->days();
    app(PaymentService::class)->recordAndAllocate($customer, null, app(AccountService::class)->accountBalance($customer), 'CASH', now(), $this->admin, 'R18-D');
    app(CustomerConnectionLifecycleService::class)->saveCustomer($customer->id, ['status' => 'INACTIVE'], $this->admin);
    $job = WorkOrder::query()->where('type', 'METER_FAULT')->sole();
    expect($job->status)->toBe('CANCELLED')
        ->and(fn () => app(WorkOrderService::class)->reopen($job, $this->admin))->toThrow(ValidationException::class, 'inactive');

    app(ConnectionChangeService::class)->close($connection->fresh(), null, Carbon::parse('2026-12-02'), 'Customer left', $this->admin);

    expect($installation->meter->fresh()->status)->toBe('FAULTY');
});

it('estimates a new owner from the meter\'s history before the change of owner', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $newOwner = Customer::create(['customer_number' => 'R18-B', 'name' => 'New owner', 'status' => 'ACTIVE', 'phone' => '0712345670']);
    $new = app(ConnectionChangeService::class)->changeOwner($installation->connection, $newOwner, '8', Carbon::parse('2026-11-20'), $this->admin);
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00', 'Africa/Nairobi'));

    $preview = app(EstimationService::class)->preview($new, Carbon::parse('2026-12-01'));

    expect($preview)->not->toHaveKey('error')
        ->and($preview['installation']->connection_id)->toBe($new->id);
});

it('refuses a reading correction when the reading changed after it was reviewed', function () {
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $reading = $bill->meterReading;
    $corrections = app(MeterReadingCorrectionService::class);
    // The other administrator's correction lands first.
    $corrections->correct($reading, '4', $this->admin, 'Misread', reviewedValue: '5');

    expect(fn () => $corrections->correct($reading->fresh(), '4.5', $this->admin, 'Misread', reviewedValue: '5'))
        ->toThrow(ValidationException::class, 'Someone else corrected this reading')
        ->and($reading->fresh()->reading_value)->toBe('4.0000');
});

it('closes nothing silently on the Jobs screen when another administrator closed the job first, and says why Reopen is refused', function () {
    $installation = ($this->installation)();
    $jobs = app(WorkOrderService::class);
    $job = $jobs->create(['type' => 'LEAK', 'connection_id' => $installation->connection_id], $this->admin);
    $page = Livewire::test('admin.jobs.jobs')->call('open', $job->id)->set('outcome', 'Not needed');
    $jobs->complete($job, 'Fixed the joint', $this->admin);

    $page->call('cancel')->assertDispatched('toast', type: 'error');
    expect($job->fresh()->status)->toBe('DONE');

    $installation->connection->customer->update(['status' => 'INACTIVE']);
    $page->call('reopen')->assertDispatched('toast', type: 'error');
});

it('refunds money paid after a write-off once a closed application\'s fee is waived or a mistaken debit undone', function (string $how) {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Customer moved away, untraceable', $this->admin);
    $this->travel(1)->minutes();

    if ($how === 'fee waived') {
        $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 2', $this->admin);
        $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
        app(PaymentService::class)->recordAndAllocate($customer, null, '5000', 'CASH', now(), $this->admin, 'R19-F');
        app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
        // A plain credit typed by hand is not enough (it could be a correction of written-off debt)...
        expect(fn () => $settle->waiveServiceFee($fee, 'x', $this->admin))->not->toThrow(ValidationException::class);
        expect(fn () => $settle->waiveServiceFee($fee, 'x', $this->admin))->toThrow(ValidationException::class, 'already waived');
        $credit = '5000.00';
    } else {
        app(PaymentService::class)->recordAndAllocate($customer, null, '1000', 'CASH', now(), $this->admin, 'R19-P');
        $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed on the wrong account');
        $settle->undoAdjustment($debit, 'Entered by mistake', $this->admin);
        $credit = '1000.00';
    }

    expect(app(AccountService::class)->accountBalance($customer))->toBe('-'.$credit)
        ->and(AccountSettlementService::refundableCredit($customer, $credit))->toBe($credit);
})->with(['fee waived', 'debit undone']);

it('does not refund debt forgiven by a second write-off when a payment reversed between them is recorded again', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700
    $customer = $installation->connection->customer;
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '300.00', 'CASH', now(), $this->admin, 'R19-1');
    $settle = app(AccountSettlementService::class);
    $this->travel(1)->hours();
    $settle->writeOff($customer, '400', 'Hardship case agreed by the office', $this->admin);
    $this->travel(1)->hours();
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Reversed by mistake');
    $this->travel(1)->hours();
    $settle->writeOff($customer, '300', 'Forgiven again by the office', $this->admin);
    $this->travel(1)->hours();
    app(PaymentService::class)->recordAndAllocate($customer, null, '300.00', 'CASH', now(), $this->admin, 'R19-1B');

    expect(app(AccountService::class)->accountBalance($customer))->toBe('-300.00')
        ->and(AccountSettlementService::refundableCredit($customer, '300.00'))->toBe('0.00');
});

it('weights a change of owner\'s short final bill by its days in the new owner\'s estimate', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '4', '2026-09-26');
    ($this->billOn)($installation, '2026-10-01', '8', '2026-10-26');
    $newOwner = Customer::create(['customer_number' => 'R19-B', 'name' => 'New owner', 'status' => 'ACTIVE', 'phone' => '0712345671']);
    // Handed over 8 days after the last reading, with almost no water since.
    $new = app(ConnectionChangeService::class)->changeOwner($installation->connection, $newOwner, '8.1', Carbon::parse('2026-11-03'), $this->admin);
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00', 'Africa/Nairobi'));

    $preview = app(EstimationService::class)->preview($new, Carbon::parse('2026-12-01'));

    // The 8-day final bill counts as the quarter-month it was read over, not as a month (it read 0.1 m³, not 4).
    expect($preview['basis'])->toContain('Average of the last 3 bills (2.3 months): 3.58 m³ a month');
});

it('does not reopen a reconnection job whose request was cancelled', function () {
    $installation = ($this->installation)();
    $job = WorkOrder::query()->create(['type' => 'RECONNECTION', 'status' => 'CANCELLED', 'priority' => 'URGENT', 'title' => 'Reconnect', 'connection_id' => $installation->connection_id,
        'customer_id' => $installation->connection->customer_id, 'source' => 'reconnection:999999', 'created_by' => $this->admin->id]);

    expect(fn () => app(WorkOrderService::class)->reopen($job, $this->admin))->toThrow(ValidationException::class, 'no longer approved');
});

it('reopens a meter-fault job cancelled by deactivation when the customer is reactivated', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $job = WorkOrder::query()->create(['type' => 'METER_FAULT', 'status' => 'CANCELLED', 'priority' => 'NORMAL', 'title' => 'Meter broken', 'connection_id' => $installation->connection_id,
        'customer_id' => $customer->id, 'source' => 'meter-fault:'.$installation->connection_id, 'outcome' => WorkOrderService::CUSTOMER_DEACTIVATED,
        'completed_at' => now()->addMinute(), 'created_by' => $this->admin->id]);
    $customer->update(['status' => 'INACTIVE']);

    app(CustomerConnectionLifecycleService::class)->saveCustomer($customer->id, ['status' => 'ACTIVE'], $this->admin);

    expect($job->fresh()->status)->toBe('OPEN');
});

it('says so when a plan or hold was already ended by the other administrator', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $customer = $installation->connection->customer;
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '700', 2, now()->addDays(2), 'WEEKLY', $this->admin, notify: false);
    $page = Livewire::test('admin.customers.customer-collections', ['customerId' => $customer->id])->set('endReason', 'Customer asked to stop');
    $agreements->cancelPlan($plan, $this->admin, 'Ended by the other admin');
    $page->call('cancelPlan', $plan->id)->assertHasNoErrors()->assertDispatched('toast', type: 'error');

    $hold = $agreements->hold($customer, now()->addDays(10), 'Checking a cash claim', $this->admin);
    expect($agreements->releaseHold($hold, $this->admin))->toBeTrue()
        ->and($agreements->releaseHold($hold->fresh(), $this->admin))->toBeFalse();
    $page->call('askReleaseHold', $hold->id)->call('confirmReleaseHold')->assertDispatched('toast', type: 'error');
});

it('does not reopen the installation job of a connection already installed', function () {
    $installation = ($this->installation)();
    $job = WorkOrder::query()->create(['type' => 'INSTALLATION', 'status' => 'DONE', 'priority' => 'NORMAL', 'title' => 'Install', 'connection_id' => $installation->connection_id,
        'customer_id' => $installation->connection->customer_id, 'source' => 'installation:'.$installation->connection_id, 'created_by' => $this->admin->id]);

    expect(fn () => app(WorkOrderService::class)->reopen($job, $this->admin))->toThrow(ValidationException::class, 'already installed');
});

it('moves one meter-fault job on a change of owner when a second was made by hand', function () {
    $installation = ($this->installation)();
    $connectionId = $installation->connection_id;
    $hand = WorkOrder::query()->create(['type' => 'METER_FAULT', 'status' => 'OPEN', 'priority' => 'NORMAL', 'title' => 'Meter fault', 'connection_id' => $connectionId,
        'customer_id' => $installation->connection->customer_id, 'created_by' => $this->admin->id]);
    WorkOrder::query()->create(['type' => 'METER_FAULT', 'status' => 'OPEN', 'priority' => 'NORMAL', 'title' => 'Meter broken', 'connection_id' => $connectionId,
        'customer_id' => $installation->connection->customer_id, 'source' => 'meter-fault:'.$connectionId, 'created_by' => $this->admin->id]);
    $newOwner = Customer::create(['customer_number' => 'R17-NEW2', 'name' => 'New owner', 'status' => 'ACTIVE', 'phone' => '0712345679']);

    $new = app(ConnectionChangeService::class)->changeOwner($installation->connection, $newOwner, '5', Carbon::parse('2026-11-20'), $this->admin);

    expect(WorkOrder::query()->open()->where('type', 'METER_FAULT')->where('connection_id', $new->id)->count())->toBe(1)
        ->and(WorkOrder::query()->open()->where('type', 'METER_FAULT')->where('connection_id', $connectionId)->count())->toBe(0)
        ->and($hand->fresh()->status)->toBe('CANCELLED');
});

it('takes over a hand-made meter-fault job when the fault is reported', function () {
    $installation = ($this->installation)();
    $hand = WorkOrder::query()->create(['type' => 'METER_FAULT', 'status' => 'OPEN', 'priority' => 'NORMAL', 'title' => 'Meter fault', 'connection_id' => $installation->connection_id,
        'customer_id' => $installation->connection->customer_id, 'created_by' => $this->admin->id]);

    $job = app(WorkOrderService::class)->raise('meter-fault:'.$installation->connection_id, ['type' => 'METER_FAULT', 'connection_id' => $installation->connection_id, 'title' => 'Meter broken'], $this->admin);

    expect($job->id)->toBe($hand->id)
        ->and($hand->fresh()->source)->toBe('meter-fault:'.$installation->connection_id);
});

it('undoes a hand debit from the account statement once', function () {
    $customer = ($this->installation)()->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed on the wrong account');
    $page = Livewire::test('admin.billing.account-statement', ['customerId' => $customer->id])->assertSee('Undo');

    $page->call('ask', 'undo', $debit->id)->assertDispatched('modal-show', name: 'confirm-settlement')
        ->call('confirmSettlement')->assertDispatched('toast', type: 'success');
    $page->call('undo', $debit->id)->assertDispatched('toast', type: 'error');
    expect(app(AccountService::class)->accountBalance($customer))->toBe('0.00');
});

it('estimates the month after a mid-month meter replacement from the meter it replaced', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-09-26');
    ($this->billOn)($installation, '2026-10-01', '10', '2026-10-26');
    $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'Africa/Nairobi'));
    Meter::create(['meter_number' => 'R20-NEW', 'status' => 'AVAILABLE']);
    $new = app(MeterService::class)->replaceMeter($installation->connection, $installation, '10', 'R20-NEW', '0', now(), $this->admin, 'Broken');
    ($this->billOn)($new, '2026-11-01', '3', '2026-11-26');
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00', 'Africa/Nairobi'));

    $preview = app(EstimationService::class)->preview($installation->connection->fresh(), Carbon::parse('2026-12-01'));

    expect($preview)->not->toHaveKey('error');
});

it('refuses Undo and Waive fee for a charge already cancelled another way', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $settle = app(AccountSettlementService::class);
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed on the wrong account');
    $this->travel(1)->minutes();
    $hand = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '500', now(), $this->admin, 'Corrected by hand');
    // Already cancelled by a hand credit: Undo links that credit instead of adding another (no credit never paid in).
    expect(AccountSettlementService::linkableCredit($customer->id, '500.00', $debit->created_at)?->id)->toBe($hand->id)
        ->and($settle->undoAdjustment($debit, 'x', $this->admin, $hand->id)->id)->toBe($hand->id)
        ->and($hand->fresh()->reference)->toBe(AccountSettlementService::UNDO_PREFIX.$debit->id)
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('0.00');

    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 3', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
    $settle->writeOff($customer, '5000', 'Forgiven by the board, agreed', $this->admin);
    expect(fn () => $settle->waiveServiceFee($fee, 'x', $this->admin))->toThrow(ValidationException::class, 'written off');
});

it('treats a waived fee as settled: no payments on it, and no overdue water hidden behind it', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-02'); // 700, due 17 Oct
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 4', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
    app(AccountSettlementService::class)->waiveServiceFee($fee, 'Closed', $this->admin);

    expect(app(ServiceFeeService::class)->status($fee))->toBe('WAIVED')
        ->and(fn () => app(ServiceFeeService::class)->recordPayment($fee, '100', now(), 'CASH', $this->admin))->toThrow(ValidationException::class, 'waived')
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('700.00')
        ->and(app(AccountService::class)->overdueWaterArrears($customer))->toBe('700.00')
        ->and(app(AccountService::class)->waterArrears($customer))->toBe('700.00');
});

it('does not offer an undone debit as the go-live opening balance', function () {
    $customer = ($this->installation)()->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1500', now(), $this->admin, 'Typed on the wrong customer');
    app(AccountSettlementService::class)->undoAdjustment($debit, 'Entered by mistake', $this->admin);

    expect(CutoverService::handAdjustments($customer->id))->toHaveCount(0);
});

it('counts estimates in a row across a meter replacement', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-07-01', '3', '2026-07-26');
    ($this->billOn)($installation, '2026-08-01', '6', '2026-08-26');
    $this->travelTo(Carbon::parse('2026-09-30 09:00:00', 'Africa/Nairobi'));
    app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-09-01'), $this->admin);
    $this->travelTo(Carbon::parse('2026-10-31 09:00:00', 'Africa/Nairobi'));
    app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin);
    $estimated = (string) $installation->readings()->orderByDesc('billing_period')->value('reading_value');
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00', 'Africa/Nairobi'));
    Meter::create(['meter_number' => 'R21-NEW', 'status' => 'AVAILABLE']);
    app(MeterService::class)->replaceMeter($installation->connection, $installation, $estimated, 'R21-NEW', '0', now(), $this->admin, 'Stuck');
    $this->travelTo(Carbon::parse('2026-11-30 09:00:00', 'Africa/Nairobi'));

    $preview = app(EstimationService::class)->preview($installation->connection->fresh(), Carbon::parse('2026-11-01'));

    expect($preview['error'] ?? '')->toContain('Already estimated 2 months in a row');
});

it('does not hold an undone debit back as not yet due, hiding overdue water', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-02'); // 700, overdue since 17 Oct
    $customer = $installation->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed on the wrong account');
    app(AccountSettlementService::class)->undoAdjustment($debit, 'Entered by mistake', $this->admin);

    expect(app(AccountService::class)->overdueWaterArrears($customer))->toBe('700.00');
});

it('waives a fee paid in full before a later write-off, and refunds that money', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02'); // 700 water
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 5', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
    app(ServiceFeeService::class)->recordPayment($fee, '5000', now(), 'CASH', $this->admin);
    $this->travel(1)->hours();
    $settle = app(AccountSettlementService::class);
    $settle->writeOff($customer, '700', 'Board forgave the water arrears', $this->admin);
    $this->travel(1)->hours();
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);

    $settle->waiveServiceFee($fee, 'Closed', $this->admin);

    expect(app(AccountService::class)->accountBalance($customer))->toBe('-5000.00')
        ->and(AccountSettlementService::refundableCredit($customer, '5000.00'))->toBe('5000.00');
});

it('leaves a waived fee out of the aged debt', function () {
    $customer = ($this->installation)()->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 6', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
    expect((string) app(FinancialReports::class)->outstandingCharges()->sum('outstanding'))->toBe('5000.00');

    app(AccountSettlementService::class)->waiveServiceFee($fee, 'Closed', $this->admin);

    expect((float) app(FinancialReports::class)->outstandingCharges()->sum('outstanding'))->toBe(0.0);
});

it('waives a closed application\'s fee already credited by hand by linking that credit', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-02'); // 700 overdue
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 7', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '5000', '0', now(), $this->admin);
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
    $this->travel(1)->minutes();
    $hand = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '5000', now(), $this->admin, 'Fee cancelled');
    expect(app(AccountService::class)->overdueWaterArrears($customer))->toBe('0.00'); // hidden behind the "unpaid" fee

    expect(app(AccountSettlementService::class)->waiveServiceFee($fee, 'Closed', $this->admin, $hand->id)->id)->toBe($hand->id)
        ->and(app(AccountService::class)->overdueWaterArrears($customer))->toBe('700.00')
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('700.00');
});

it('tells the admin who loses a refund race that the account changed meanwhile', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R21-C');
    $form = Livewire::test('admin.customers.account-settlement', ['customerId' => $customer->id])->call('open', 'refund')
        ->set('method', 'cash')->set('reason', 'Moving away');
    app(AccountSettlementService::class)->refundCredit($customer, '1000', 'cash', '', 'Moving away', $this->admin);

    $form->call('save')->assertHasErrors('amount')->assertSee('changed since you opened this');
});

it('never uses up a credit given for something else without the admin choosing it', function () {
    $customer = ($this->installation)()->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Meter box, typed by mistake');
    $this->travel(1)->minutes();
    $goodwill = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '500', now(), $this->admin, 'Outage goodwill', reference: 'GOODWILL-NOV');

    app(AccountSettlementService::class)->undoAdjustment($debit, 'Entered by mistake', $this->admin);

    expect($goodwill->fresh()->reference)->toBe('GOODWILL-NOV')
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('-500.00');
});

it('offers Link beside Undo when a credit of the same amount was typed since', function () {
    $customer = ($this->installation)()->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '300', now(), $this->admin, 'Typed by mistake');
    $this->travel(1)->minutes();
    $hand = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '300', now(), $this->admin, 'Corrected');

    Livewire::test('admin.billing.account-statement', ['customerId' => $customer->id])->assertSee('Link ADJ-'.$hand->id)
        ->call('undo', $debit->id, $hand->id)->assertDispatched('toast', type: 'success');
    expect($hand->fresh()->reference)->toBe(AccountSettlementService::UNDO_PREFIX.$debit->id)
        ->and(app(AccountService::class)->accountBalance($customer))->toBe('0.00');
});

it('asks for a reason on a refund, and keeps a linked credit\'s own reference', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '100.00', 'CASH', now(), $this->admin, 'R22-R');
    expect(fn () => app(AccountSettlementService::class)->refundCredit($customer, '100', 'cash', '', '  ', $this->admin))->toThrow(ValidationException::class, 'Say why');

    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '300', now(), $this->admin, 'Typed by mistake');
    $this->travel(1)->minutes();
    $hand = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '300', now(), $this->admin, 'Corrected', reference: 'RCPT-7781');
    app(AccountSettlementService::class)->undoAdjustment($debit, 'x', $this->admin, $hand->id);

    expect($hand->fresh()->reason)->toContain('RCPT-7781');
});

it('lets the admin link the right credit, not only the oldest, and never one typed after a write-off', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed by mistake');
    $this->travel(1)->minutes();
    $goodwill = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '500', now(), $this->admin, 'Outage goodwill');
    $this->travel(1)->minutes();
    $correction = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '500', now(), $this->admin, 'Corrects the debit');

    app(AccountSettlementService::class)->undoAdjustment($debit, 'x', $this->admin, $correction->id);
    expect($correction->fresh()->reference)->toBe(AccountSettlementService::UNDO_PREFIX.$debit->id)
        ->and($goodwill->fresh()->reference)->toBeNull();

    // A credit typed after a write-off that followed the charge is not offered.
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $second = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '200', now(), $this->admin, 'Another mistake');
    $this->travel(1)->minutes();
    app(AccountSettlementService::class)->writeOff($customer, app(AccountService::class)->accountBalance($customer), 'Board forgave the arrears', $this->admin);
    $this->travel(1)->minutes();
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '200', now(), $this->admin, 'Bill over-read');

    expect(AccountSettlementService::linkableCredits($customer->id, '200.00', $second->created_at))->toHaveCount(0);
});

it('estimates the true rate after a reconnection, counting only the days the water was on', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-07-01', '10', '2026-07-26');
    ($this->billOn)($installation, '2026-08-01', '20', '2026-08-26');
    $connection = $installation->connection;
    $this->travelTo(Carbon::parse('2026-09-03 09:00:00', 'Africa/Nairobi'));
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-09-03'), 'Arrears', $this->admin);
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00', 'Africa/Nairobi'));
    $reconnection = app(ReconnectionService::class);
    $request = $reconnection->approve($reconnection->request($connection->fresh(), $this->admin, null, $connection->statusEvents()->orderByDesc('id')->value('id'), (string) Str::uuid()), $this->admin, allowWaterArrears: true, allowUnpaidFee: true, reason: 'Agreed');
    $reconnection->confirm($request, Carbon::parse('2026-11-05'), $this->admin);
    // 10 m³ a month while supplied: 8 days before the disconnection and 21 after the reconnection.
    ($this->billOn)($installation, '2026-11-01', '29.5', '2026-11-26');
    $this->travelTo(Carbon::parse('2026-12-31 09:00:00', 'Africa/Nairobi'));

    $preview = app(EstimationService::class)->preview($connection->fresh(), Carbon::parse('2026-12-01'));

    expect((float) str($preview['basis'])->after(': ')->before(' m³')->toString())->toBeGreaterThan(9.0)->toBeLessThan(11.0);
});

it('does not offer a credit typed in the same second as a write-off', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');
    $customer = $installation->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '200', now(), $this->admin, 'Typed by mistake');
    $this->travel(1)->minutes();
    app(AccountSettlementService::class)->writeOff($customer, app(AccountService::class)->accountBalance($customer), 'Board forgave the arrears', $this->admin);
    app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '200', now(), $this->admin, 'Bill over-read');

    expect(AccountSettlementService::linkableCredits($customer->id, '200.00', $debit->created_at))->toHaveCount(0);
});

it('refuses a reconnection dated in a closed month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-09-26');
    $connection = $installation->connection;
    $this->travelTo(Carbon::parse('2026-10-01 09:00:00', 'Africa/Nairobi'));
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-10-01'), 'Arrears', $this->admin);
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    $reconnection = app(ReconnectionService::class);
    $request = $reconnection->approve($reconnection->request($connection->fresh(), $this->admin, null, $connection->statusEvents()->orderByDesc('id')->value('id'), (string) Str::uuid()),
        $this->admin, allowWaterArrears: true, allowUnpaidFee: true, reason: 'Agreed');

    expect(fn () => $reconnection->confirm($request, Carbon::parse('2026-10-15'), $this->admin))->toThrow(ValidationException::class, 'October 2026 is closed');
});

it('shows a linked credit\'s own typed reference on the statement', function () {
    $customer = ($this->installation)()->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '300', now(), $this->admin, 'Typed by mistake');
    $this->travel(1)->minutes();
    $hand = app(AccountAdjustmentService::class)->record($customer, 'CREDIT_ADJUSTMENT', '300', now(), $this->admin, 'Corrected', reference: 'RCPT-24');
    app(AccountSettlementService::class)->undoAdjustment($debit, 'x', $this->admin, $hand->id);

    Livewire::test('admin.billing.account-statement', ['customerId' => $customer->id])->assertSee('ref RCPT-24');
});

it('refuses a reconnection or disconnection dated before a closed month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-08-26');
    $connection = $installation->connection;
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    // October closed, September still open: a disconnection dated in September would change October.
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    expect(fn () => app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-09-05'), 'Arrears', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is closed');
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-11-02'), 'Arrears', $this->admin);
});

it('still imports a past disconnection, and a historical connection, once a month is closed', function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    $customer = Customer::create(['customer_number' => 'R26-IMP', 'name' => 'Imported', 'status' => 'ACTIVE']);
    $lifecycle = app(CustomerConnectionLifecycleService::class);
    $attributes = ['connectedAt' => '2026-01-01', 'zone' => null, 'address' => null, 'meterNumber' => 'R26-IMP-M', 'initialReading' => '0'];

    // By hand: refused (it would join the closed month's missing list); from the import: allowed.
    expect(fn () => $lifecycle->createConnectionWithMeter($customer->id, $attributes, $this->admin))->toThrow(ValidationException::class, 'October 2026 is closed');
    $connection = $lifecycle->createConnectionWithMeter($customer->id, $attributes, $this->admin, historical: true);

    // By hand, even never billed: refused (it slipped off closed months' missing lists). From the import: recorded.
    expect(fn () => app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-06-15'), 'By hand', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is closed');
    app(ConnectionStatusService::class)->disconnect($connection, Carbon::parse('2026-06-15'), 'Disconnected before import', $this->admin, historical: true);
    expect($connection->fresh()->status)->toBe('DISCONNECTED');
});

it('refuses closing a connection dated before a closed month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-08-26');
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    expect(fn () => app(ConnectionChangeService::class)->close($installation->connection, '6', Carbon::parse('2026-09-20'), 'Moving out', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is closed');
});

it('does not count money from before a plan, moved away and back, as paid on the plan', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin, 'R27-P');
    $this->travel(1)->hours();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1200', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->hours();
    $reversals = app(PaymentReversalService::class);
    $reversals->transfer($reversals->transfer($payment, Customer::create(['customer_number' => 'R27-O', 'name' => 'Other', 'status' => 'ACTIVE']), $this->admin, 'Wrong account'),
        $customer, $this->admin, 'Moved back');

    // The money that came back pays off its own reversal: nothing counts towards the plan, which is not complete.
    $progress = $agreements->progress($plan->fresh());
    expect($progress['complete'])->toBeFalse()
        ->and(Decimal::subtract($progress['paid'], $progress['newBills']))->toBe('0.00');
});

it('does not break a plan the morning after a cheque from before it bounced', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $cheque = app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin, 'R28-CHQ');
    $this->travel(1)->hours();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1200', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->days();
    app(PaymentReversalService::class)->reverse($cheque, $this->admin, 'Cheque bounced');
    $this->travel(1)->days();

    expect($agreements->progress($plan->fresh())['onTrack'])->toBeTrue();
    // Due like a new bill: still on track a week later, before the first instalment's grace runs out.
    $this->travel(6)->days();
    expect($agreements->progress($plan->fresh())['onTrack'])->toBeTrue();
});

it('refuses a cash payment or deposit dated in a closed month', function () {
    $customer = ($this->installation)()->connection->customer;
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $customer->id)->set('amount', '500')->set('method', 'CASH')
        ->set('paidAt', '2026-10-15T10:00')->call('review')->assertHasErrors('paidAt');
    expect(fn () => app(CashDepositService::class)->record(Carbon::parse('2026-10-20'), '100', 'SLIP-1', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is closed');
});

it('refuses a close dated on the 1st of a closed month with nothing to bill', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-26');
    $this->travelTo(Carbon::parse('2026-12-03 09:00:00', 'Africa/Nairobi'));
    BillingPeriod::query()->updateOrCreate(['period' => '2026-11-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    expect(fn () => app(ConnectionChangeService::class)->close($installation->connection, '5', Carbon::parse('2026-11-01'), 'Moving out', $this->admin))
        ->toThrow(ValidationException::class, 'November 2026 is closed');
});

it('sends no crew for a meter reported broken for an inactive customer, but still returns it as faulty', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-26');
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-02'), 'Leaving', $this->admin);
    $installation->connection->customer->update(['status' => 'INACTIVE']);
    $this->travel(1)->hours();

    app(MissedReadingService::class)->report($installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->admin);
    expect(WorkOrder::query()->where('type', 'METER_FAULT')->open()->count())->toBe(0)
        ->and(WorkOrder::query()->where('type', 'METER_FAULT')->value('outcome'))->toBe(WorkOrderService::CUSTOMER_DEACTIVATED);

    $this->travel(1)->hours();
    app(ConnectionChangeService::class)->close($installation->connection->fresh(), null, now(), 'Moved away', $this->admin);
    expect($installation->meter->fresh()->status)->toBe('FAULTY');
});

it('refuses removing a deposit in a closed month, and names where a payment was already moved', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', Carbon::parse('2026-10-20 10:00', 'Africa/Nairobi'), $this->admin, 'R28-C');
    $deposits = app(CashDepositService::class);
    $deposits->record(Carbon::parse('2026-10-20'), '300', 'R28-SLIP', $this->admin);
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    expect(fn () => $deposits->remove((int) DB::table('cash_deposits')->value('id'), $this->admin, 'Typed twice'))
        ->toThrow(ValidationException::class, 'October 2026 is closed');

    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '200.00', 'CASH', now(), $this->admin, 'R28-M');
    $other = Customer::create(['customer_number' => 'R28-TO', 'name' => 'Real owner', 'status' => 'ACTIVE']);
    app(PaymentReversalService::class)->transfer($payment, $other, $this->admin, 'Wrong account');
    expect(fn () => app(PaymentReversalService::class)->transfer($payment, $other, $this->admin, 'Wrong account'))
        ->toThrow(ValidationException::class, 'already moved to R28-TO');
});

it('does not count a payment recorded before the plan with a later time that day as paid on the plan', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    // Recorded at 09:00 with 17:00 as the time received (a typo), before the plan agreed at 10:00.
    app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now()->setTime(17, 0), $this->admin, 'R29-T');
    $this->travel(1)->hours();
    $plan = app(CollectionAgreementService::class)->createPlan($customer, '1200', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);

    expect(app(CollectionAgreementService::class)->progress($plan->fresh())['paid'])->toBe('0.00');
});

it('counts money paid on a fee that was part of the plan as paid on the plan', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 8', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '2000', '0', now(), $this->admin);
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    // The whole balance, fee included, as the form fills it in.
    $plan = $agreements->createPlan($customer, '3700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '2000.00', 'CASH', now(), $this->admin, 'R30-F', serviceFee: $fee);

    expect($agreements->progress($plan->fresh())['paid'])->toBe('2000.00');
});

it('sends no crew for a fault reported from the meters page for an inactive customer, and logs why', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-26');
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-02'), 'Leaving', $this->admin);
    $installation->connection->customer->update(['status' => 'INACTIVE']);
    $this->travel(1)->hours();

    Livewire::test('admin.meters.meters')->call('reportFault', $installation->id)->assertDispatched('toast', type: 'success');
    $job = WorkOrder::query()->where('type', 'METER_FAULT')->sole();
    expect($job->isOpen())->toBeFalse()->and($job->outcome)->toBe(WorkOrderService::CUSTOMER_DEACTIVATED)
        ->and(Activity::query()->where('subject_type', 'WorkOrder')->where('subject_id', (string) $job->id)->where('action', 'cancelled')->exists())->toBeTrue();

    $this->travel(1)->hours();
    app(ConnectionChangeService::class)->close($installation->connection->fresh(), null, now(), 'Moved away', $this->admin);
    expect($installation->meter->fresh()->status)->toBe('FAULTY');
});

it('does not count a re-sent warning refused for good as reaching the customer, but does one held up by credit', function () {
    $customer = ($this->installation)()->connection->customer;
    $make = fn (string $error) => SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'phone' => '+254712345678',
        'body' => 'Warning', 'status' => SmsMessage::FAILED, 'error' => $error, 'sent_at' => now()->subDays(2)]);
    $refused = $make('Refused by the network: invalid number (InvalidPhoneNumber)');
    $credit = $make('Not enough SMS credit (InsufficientBalance)');

    $reached = SmsMessage::query()->where(fn ($q) => CollectionsWorklist::whereReached($q))->pluck('id')->all();
    expect($reached)->toBe([$credit->id])
        ->and(SmsMessage::query()->whereKey($refused->id)->where(fn ($q) => CollectionsWorklist::whereUnreachable($q))->exists())->toBeTrue();
});

it('leaves a failed re-send that may have reached the customer out of "try again failed", and keeps its first send', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $first = now()->subHours(5)->startOfSecond();
    $maybe = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello',
        'status' => SmsMessage::FAILED, 'error' => 'Not enough SMS credit (InsufficientBalance)', 'sent_at' => $first, 'created_at' => $first]);

    expect(app(Messenger::class)->retryFailed())->toBe(0)->and($maybe->fresh()->status)->toBe(SmsMessage::FAILED);

    // Sent again on purpose, row by row: it keeps its first send, so it still counts while it waits.
    expect(app(Messenger::class)->retry($maybe->fresh()))->toBeTrue();
    expect($maybe->fresh()->status)->toBe(SmsMessage::QUEUED)
        ->and($maybe->fresh()->sent_at?->toDateTimeString())->toBe($first->toDateTimeString())
        ->and($maybe->fresh()->created_at->toDateTimeString())->toBe($first->toDateTimeString());
});

it('adds a bounced payment from before the plan that paid a fee to what the plan must cover, when the fee is paid again', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 8', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '2000', '0', now(), $this->admin);
    $cheque = app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R31-CHQ', serviceFee: $fee);
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '2700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    app(PaymentReversalService::class)->reverse($cheque, $this->admin, 'Cheque bounced');
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R31-AGAIN', serviceFee: $fee);

    $progress = $agreements->progress($plan->fresh());
    expect($progress['paid'])->toBe('1000.00')->and($progress['required'])->toBe('3700.00')->and($progress['complete'])->toBeFalse();
});

it('refuses money dated more than a year back, and a plan starting more than 90 days ahead', function () {
    $customer = ($this->installation)()->connection->customer;
    expect(fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', Carbon::parse('1926-11-14 10:00', 'Africa/Nairobi'), $this->admin, 'R31-OLD'))
        ->toThrow(ValidationException::class, 'more than a year ago')
        ->and(fn () => app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '10', Carbon::parse('1926-11-14'), $this->admin, 'Typo'))
        ->toThrow(ValidationException::class, 'more than a year ago')
        ->and(fn () => app(CashDepositService::class)->record(Carbon::parse('1926-11-14'), '100', 'SLIP-31', $this->admin))
        ->toThrow(ValidationException::class, 'more than a year ago')
        ->and(fn () => app(CollectionAgreementService::class)->createPlan($customer, '500', 2, Carbon::parse('2926-11-21'), 'WEEKLY', $this->admin, notify: false))
        ->toThrow(ValidationException::class, 'within 90 days');

    // A five-figure year on the payment form is a field message, not an error page.
    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $customer->id)->set('amount', '500')->set('method', 'CASH')
        ->set('paidAt', '20266-11-14T10:00')->call('review')->assertHasErrors('paidAt');
});

it('refuses a date not written as forms send it', function (string $value) {
    expect(Validator::make(['d' => $value], ['d' => 'date'])->fails())->toBeTrue();
})->with(['2026-011-14', '20266/05/20', '2026-05-20 +5 years', '@1779000000']);

it('refuses an impossible "do by" date on a job, with a message', function () {
    $customer = ($this->installation)()->connection->customer;
    $job = app(WorkOrderService::class)->create(['type' => 'LEAK', 'title' => 'Leak', 'customer_id' => $customer->id], $this->admin);

    foreach (['20266-05-20', '2026-02-30', 'soon'] as $typed) {
        Livewire::test('admin.jobs.jobs')->set('openId', $job->id)->call('saveDetails', '', $typed, 'NORMAL')->assertDispatched('toast', type: 'error');
    }
    expect($job->fresh()->due_on)->toBeNull();
});

it('keeps one cancelled fault job for an inactive customer however often the fault is reported', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-26');
    app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-02'), 'Leaving', $this->admin);
    $installation->connection->customer->update(['status' => 'INACTIVE']);
    $this->travel(1)->hours();

    Livewire::test('admin.meters.meters')->call('reportFault', $installation->id);
    Livewire::test('admin.meters.meters')->call('reportFault', $installation->id);
    app(MissedReadingService::class)->report($installation, Carbon::parse('2026-11-01'), 'METER_BROKEN', $this->admin);

    expect(WorkOrder::query()->where('type', 'METER_FAULT')->count())->toBe(1);
});

it('does not count a warning whose delivery report failed for a reason on our side as reaching the customer', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $failed = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello',
        'status' => SmsMessage::FAILED, 'error' => Messenger::DELIVERY_FAILED_PREFIX.'not enough SMS credit (InsufficientCredit)', 'sent_at' => now()->subHour()]);

    expect(SmsMessage::query()->whereKey($failed->id)->where(fn ($q) => CollectionsWorklist::whereReached($q))->exists())->toBeFalse()
        // Still tried again with the rest: it reached nobody.
        ->and(app(Messenger::class)->retryFailed())->toBe(1);
});

it('treats a failed text sent again as a new send when it reached nobody, or its phone was corrected', function (string $error, string $phone) {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['phone' => $phone]);
    $first = now()->subHours(5)->startOfSecond();
    $text = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'manual', 'phone' => '+254712345678', 'body' => 'Hello',
        'status' => SmsMessage::FAILED, 'error' => $error, 'sent_at' => $first, 'created_at' => $first]);

    expect(app(Messenger::class)->retry($text->fresh()))->toBeTrue();
    // A new send: no longer counted from the first one.
    expect($text->fresh()->sent_at)->toBeNull();
})->with([
    'phone off' => [Messenger::DELIVERY_FAILED_PREFIX.'the phone was off (AbsentSubscriber)', '0712345678'],
    'refused for good' => ['Refused by the network (InvalidPhoneNumber)', '0712345678'],
    'phone corrected' => ['Not enough SMS credit (InsufficientBalance)', '0711222333'],
]);

it('refuses job details saved from a panel opened before another administrator changed them', function () {
    $customer = ($this->installation)()->connection->customer;
    $job = app(WorkOrderService::class)->create(['type' => 'LEAK', 'title' => 'Leak', 'customer_id' => $customer->id], $this->admin);
    $seen = ['assignee' => '', 'due_on' => '', 'priority' => (string) $job->priority];
    // The other admin assigns a plumber first.
    app(WorkOrderService::class)->update($job, ['assignee' => 'Plumber Kamau'], $this->admin, $seen);

    Livewire::test('admin.jobs.jobs')->set('openId', $job->id)->call('saveDetails', '', now()->toDateString(), (string) $job->priority, $seen)
        ->assertDispatched('toast', type: 'error');
    expect($job->fresh()->assignee)->toBe('Plumber Kamau');
});

it('keeps a plan on track when a fee from before it is waived and the cheque that paid it bounces', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 8', $this->admin);
    $fee = app(ServiceFeeService::class)->create($application, '2000', '0', now(), $this->admin);
    $cheque = app(PaymentService::class)->recordAndAllocate($customer, null, '2000.00', 'CASH', now(), $this->admin, 'R32-CHQ', serviceFee: $fee);
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    // Waived: the 2000 is the customer's again, as water credit. Then the cheque bounces: only the credit goes.
    app(ConnectionChangeService::class)->close($application->fresh(), null, now(), 'Will not go ahead', $this->admin);
    app(AccountSettlementService::class)->waiveServiceFee($fee->fresh(), 'Waived by the manager', $this->admin);
    $this->travel(1)->minutes();
    app(PaymentReversalService::class)->reverse($cheque->fresh(), $this->admin, 'Cheque bounced');

    expect(app(AccountService::class)->accountBalance($customer))->toBe('1700.00')
        ->and($agreements->progress($plan->fresh())['required'])->toBe('1700.00');
});

it('checks a fee\'s assessment date and a typed-in M-Pesa date as it does other money', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 9', $this->admin);
    foreach (['next year' => now()->addYear(), 'long ago' => Carbon::parse('1926-11-20')] as $date) {
        expect(fn () => app(ServiceFeeService::class)->create($application, '2000', '0', $date, $this->admin))->toThrow(ValidationException::class);
    }
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    expect(fn () => app(ServiceFeeService::class)->create($application, '2000', '0', Carbon::parse('2026-10-15'), $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is closed');

    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $customer->id)->set('amount', '500')->set('method', 'MPESA')
        ->set('transactionReference', 'TZA1926XYZ')->set('paidAt', '1926-11-20T09:55')->call('review')->assertHasErrors('paidAt');
});

it('does not send again by itself a reminder whose re-send failed after the first may have reached the customer', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['phone' => '0712345678']);
    $maybe = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'overdue_reminder', 'subject' => 'bill:999', 'phone' => '+254712345678',
        'body' => 'Reminder', 'status' => SmsMessage::FAILED, 'error' => 'Not enough SMS credit (InsufficientBalance)', 'sent_at' => now()->subDay()]);

    // The morning run asks again for the same reminder: it is left as it is.
    expect(app(Messenger::class)->queue($customer, 'overdue_reminder', 'Reminder', 'bill:999'))->toBeNull()
        ->and($maybe->fresh()->status)->toBe(SmsMessage::FAILED)->and($maybe->fresh()->sent_at)->not->toBeNull();

    // One that reached nobody (no send taken before) is still tried again.
    $maybe->update(['sent_at' => null]);
    expect(app(Messenger::class)->queue($customer, 'overdue_reminder', 'Reminder', 'bill:999'))->not->toBeNull();
});

it('keeps a plan on track when a debit from before it is undone and the cheque that paid it bounces', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
    $cheque = app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R33-CHQ',
        allocationReason: 'Pays the meter box', accountAdjustment: $debit);
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    // Undone: the 1000 is the customer's again, as credit. Then the cheque bounces: only the credit goes.
    app(AccountSettlementService::class)->undoAdjustment($debit->fresh(), 'Charged by mistake', $this->admin);
    $this->travel(1)->minutes();
    app(PaymentReversalService::class)->reverse($cheque->fresh(), $this->admin, 'Cheque bounced');

    expect(app(AccountService::class)->accountBalance($customer))->toBe('1700.00')
        ->and($agreements->progress($plan->fresh())['required'])->toBe('1700.00');
});

it('refuses a connection added by staff dated years back, but not one from the import', function () {
    $customer = ($this->installation)()->connection->customer;
    $lifecycle = app(CustomerConnectionLifecycleService::class);
    $old = ['connectedAt' => '2016-11-10', 'zone' => null, 'address' => null, 'meterNumber' => 'R33-OLD', 'initialReading' => '0'];

    expect(fn () => $lifecycle->createConnectionWithMeter($customer->id, $old, $this->admin))->toThrow(ValidationException::class, 'more than a year ago');
    expect($lifecycle->createConnectionWithMeter($customer->id, ['meterNumber' => 'R33-IMP'] + $old, $this->admin, historical: true)->connected_at)
        ->toStartWith('2016-11-10');
});

it('adds a hand debit typed after a plan to what the plan must cover', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '1700.00', 'CASH', now(), $this->admin, 'R34-PAY');

    $progress = $agreements->progress($plan->fresh());
    expect($progress['required'])->toBe('2700.00')->and($progress['complete'])->toBeFalse();

    // Undone: no longer owed, and the plan is done.
    app(AccountSettlementService::class)->undoAdjustment($debit->fresh(), 'Charged by mistake', $this->admin);
    expect($agreements->progress($plan->fresh())['required'])->toBe('1700.00');
});

it('refuses a disconnection dated years back by a typed year, but not one from the import', function () {
    $installation = ($this->installation)();
    expect(fn () => app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2016-11-03'), 'Arrears', $this->admin))
        ->toThrow(ValidationException::class, 'more than a year ago');
});

it('refuses at review a new-service fee of nothing, or for an inactive customer', function () {
    $customer = ($this->installation)()->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 10', $this->admin);
    Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $application->id)
        ->set('standardFee', '0')->set('pipingFee', '0')->call('reviewServiceFee')->assertHasErrors('standardFee')->assertNotDispatched('modal-show');

    $customer->update(['status' => 'INACTIVE']);
    Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $application->id)
        ->set('standardFee', '1000')->call('reviewServiceFee')->assertHasErrors('connection')->assertNotDispatched('modal-show');
});

it('sends a paused announcement with today\'s balance, and not to a customer no longer in its audience', function (string $paid, ?string $expect) {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k']);
    Queue::fake();
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $campaign = SmsCampaign::query()->create(['body' => 'You owe {balance}. Pay to avoid disconnection.', 'audience' => 'owing',
        'audience_label' => 'Owing at least 1,000', 'audience_options' => ['min_balance' => '1000'], 'created_by' => $this->admin->id]);
    $text = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'announcement', 'subject' => 'campaign:'.$campaign->id.':'.$customer->id,
        'phone' => '+254712345678', 'body' => 'You owe KES 1,700.00. Pay to avoid disconnection.', 'status' => SmsMessage::PAUSED]);
    $this->travel(1)->hours();
    app(PaymentService::class)->recordAndAllocate($customer, null, $paid, 'CASH', now(), $this->admin, 'R34-ANN');

    app(Messenger::class)->resumePaused();

    $expect === null
        ? expect($text->fresh()->status)->toBe(SmsMessage::SKIPPED)->and($text->fresh()->error)->toContain('no longer in this announcement')
        : expect($text->fresh()->status)->toBe(SmsMessage::QUEUED)->and($text->fresh()->body)->toContain($expect);
})->with([
    'paid in full' => ['1700.00', null],
    'paid part' => ['500.00', '1,200.00'],
]);

it('starts editing a held bill text from today\'s figures', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '15', '2026-11-19'); // current, not yet due
    $text = SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::HELD, 'edited_at' => null]); // waiting on Bill texts
    $this->travel(1)->hours();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '500.00', 'CASH', now(), $this->admin, 'R34-BT');
    expect($text->fresh()->status)->toBe(SmsMessage::HELD);
    $fresh = Messenger::plain(app(CustomerNotifications::class)->billBody($bill->fresh()));
    expect($fresh)->not->toBe($text->body);

    Livewire::test('admin.messages.bill-texts')->call('edit', $text->id)->assertSet('editBody', $fresh);
});

it('sends a STOP confirmation held by a pause for more than an hour', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.paused' => true]);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['phone' => '0712345678']);
    app(SelfService::class)->handle('+254712345678', 'STOP');
    $confirmation = SmsMessage::query()->where('kind', 'self_service')->sole();
    // (Held by the pause: sent with the rest once it is lifted.)
    SmsMessage::query()->whereKey($confirmation->id)->update(['status' => SmsMessage::PAUSED]);
    $this->travel(3)->hours();
    config(['sms.paused' => false]);

    app(Messenger::class)->resumePaused();
    expect($confirmation->fresh()->status)->toBe(SmsMessage::QUEUED);
});

it('keeps a plan on track when debt raised during it is forgiven, or a mistaken credit is corrected', function (string $case) {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    $adjustments = app(AccountAdjustmentService::class);
    if ($case === 'forgiven') {
        $adjustments->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
        app(AccountSettlementService::class)->writeOff($customer, '1000', 'Board forgave the meter charge', $this->admin);
    } else {
        $adjustments->record($customer, 'CREDIT_ADJUSTMENT', '500', now(), $this->admin, 'Typed by mistake');
        $adjustments->record($customer, 'DEBIT_ADJUSTMENT', '500', now(), $this->admin, 'Correcting the mistaken credit');
    }
    expect(app(AccountService::class)->accountBalance($customer))->toBe('1700.00');

    // The first instalment paid on time; three weeks on, past the second's due date, the second paid too.
    app(PaymentService::class)->recordAndAllocate($customer, null, '850.00', 'CASH', now(), $this->admin, 'R35-1-'.$case);
    $this->travel(8)->days();
    app(PaymentService::class)->recordAndAllocate($customer, null, '850.00', 'CASH', now(), $this->admin, 'R35-2-'.$case);
    $this->travel(20)->days();

    expect($agreements->progress($plan->fresh())['onTrack'])->toBeTrue();
})->with(['forgiven', 'credit corrected']);

it('reminds the first instalment when new debt during a plan is paid on the spot', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R35-SPOT', allocationReason: 'Pays the meter box', accountAdjustment: $debit);

    $progress = $agreements->progress($plan->fresh());
    expect($progress['nextDue']?->id)->toBe($plan->instalments()->orderBy('due_date')->first()->id);
});

it('does not send a held STOP confirmation after the customer texted START', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.paused' => true]);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['phone' => '0712345678']);
    app(SelfService::class)->handle('+254712345678', 'STOP');
    $stop = SmsMessage::query()->where('kind', 'self_service')->sole();
    SmsMessage::query()->whereKey($stop->id)->update(['status' => SmsMessage::PAUSED]);
    $this->travel(11)->minutes();
    config(['sms.paused' => false]);
    app(SelfService::class)->handle('+254712345678', 'START');

    app(Messenger::class)->resumePaused();
    expect($stop->fresh()->status)->toBe(SmsMessage::SKIPPED)->and($stop->fresh()->error)->toContain('changed this since');
});

it('dates an edited bill text when its editor opened, so a payment while it was open is noticed', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '15', '2026-11-19');
    $text = SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::HELD, 'edited_at' => null]);

    $page = Livewire::test('admin.messages.bill-texts')->call('edit', $text->id);
    $opened = now()->copy();
    $this->travel(3)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '500.00', 'CASH', now(), $this->admin, 'R35-OPEN');
    $this->travel(2)->minutes();
    $page->set('editBody', 'Hello. '.$text->fresh()->body)->call('saveEdit');

    expect($text->fresh()->edited_at->lte($opened->addSecond()))->toBeTrue()
        ->and(BillTextInbox::accountChangedSince($installation->connection->customer_id, $text->fresh()->edited_at))->toBeTrue();
});

it('warns before sending on its own an edited bill text the account has moved on from, and reopens it with today\'s figures', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '15', '2026-11-19');
    $text = SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::HELD, 'body' => $text->body.' Thank you.', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '500.00', 'CASH', now(), $this->admin, 'R35-ED');

    $page = Livewire::test('admin.messages.bill-texts')->call('sendOne', $text->id)->assertDispatched('toast', type: 'warning');
    expect($text->fresh()->status)->toBe(SmsMessage::HELD);

    $fresh = Messenger::plain(app(CustomerNotifications::class)->billBody($bill->fresh()));
    Livewire::test('admin.messages.bill-texts')->call('edit', $text->id)->assertSet('editBody', $fresh);

    // Told, and sent anyway as it is: the second Send goes.
    $text->update(['body' => 'Edited: KES 1,700.00', 'edited_at' => now()->subMinute()]);
    $page->call('sendOne', $text->id);
    $page->call('sendOne', $text->id);
    expect($text->fresh()->status)->not->toBe(SmsMessage::HELD);
});

it('checks the bulk disconnection date again when confirming, keeping the ticks', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02');
    Livewire::test('admin.service-management.disconnections')->set('selected', [(string) $installation->connection_id])
        ->set('bulkDate', '2016-11-10')->set('bulkReason', 'Arrears')->call('disconnectSelected')->assertHasErrors('bulkDate')
        ->assertSet('selected', [(string) $installation->connection_id]);
    expect($installation->connection->fresh()->status)->toBe('ACTIVE');
});

it('breaks a plan when an instalment is missed, even after a charge paid on the spot', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now(), $this->admin, 'R36-SPOT', allocationReason: 'Pays the meter box', accountAdjustment: $debit);

    // Nothing paid on the plan: past the first instalment's grace it is behind, not hidden by the charge paid.
    $this->travel(12)->days();
    expect($agreements->progress($plan->fresh())['onTrack'])->toBeFalse();
});

it('does not count money paid on a debit undone since as spent on new debt', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    $debit = app(AccountAdjustmentService::class)->record($customer, 'DEBIT_ADJUSTMENT', '1000', now(), $this->admin, 'Meter box charge');
    app(PaymentService::class)->recordAndAllocate($customer, null, '850.00', 'CASH', now(), $this->admin, 'R36-U', allocationReason: 'Pays the meter box', accountAdjustment: $debit);
    app(AccountSettlementService::class)->undoAdjustment($debit->fresh(), 'Charged by mistake', $this->admin);

    // The 850 is the first instalment's money now: the next one due is the second.
    $instalments = $plan->instalments()->orderBy('due_date')->get();
    expect($agreements->progress($plan->fresh())['nextDue']?->id)->toBe($instalments[1]->id);
});

it('takes money refunded during a plan off what was paid on it', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $agreements = app(CollectionAgreementService::class);
    $plan = $agreements->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($customer, null, '2400.00', 'CASH', now(), $this->admin, 'R36-OVER');
    app(AccountSettlementService::class)->refundCredit($customer, '700', 'CASH', 'R36-REF', 'Overpaid', $this->admin);

    expect($agreements->progress($plan->fresh())['paid'])->toBe('1700.00');
});

it('refuses a fee typed as "1e3" on its field, without an error page', function (string $typed) {
    $customer = ($this->installation)()->connection->customer;
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 11', $this->admin);
    Livewire::test('admin.service-management.new-service-fees')->call('selectConnection', $application->id)
        ->set('standardFee', $typed)->assertOk()->call('reviewServiceFee')->assertHasErrors('standardFee')->assertNotDispatched('modal-show');
})->with(['1e3', ' 500']);

it('reopens a re-edited text on the billing run with today\'s figures after a payment', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '15', '2026-11-19');
    $text = SmsMessage::query()->where('kind', 'bill_issued')->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['status' => SmsMessage::HELD, 'body' => $text->body.' Thank you.', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '500.00', 'CASH', now(), $this->admin, 'R36-BR');

    $fresh = Messenger::plain(app(CustomerNotifications::class)->billBody($bill->fresh()));
    Livewire::test('admin.billing.billing-run')->call('editText', $text->id)->assertSet('textBody', $fresh)->assertDispatched('toast', type: 'info');
});

it('sends only the newest of several STOP and START confirmations held by a pause', function () {
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'k', 'sms.paused' => true]);
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $customer->update(['phone' => '0712345678']);
    foreach (['STOP', 'START', 'STOP'] as $i => $word) {
        $this->travel(11)->minutes();
        app(SelfService::class)->handle('+254712345678', $word);
    }
    SmsMessage::query()->where('kind', 'self_service')->update(['status' => SmsMessage::PAUSED]);
    config(['sms.paused' => false]);

    app(Messenger::class)->resumePaused();
    expect(SmsMessage::query()->where('kind', 'self_service')->where('status', SmsMessage::QUEUED)->count())->toBe(1)
        ->and(SmsMessage::query()->where('kind', 'self_service')->where('status', SmsMessage::QUEUED)->value('subject'))->toStartWith('opt:stop:');
});

it('records an M-Pesa receipt dated in a closed month today, keeping its own time in the note', function () {
    $customer = ($this->installation)()->connection->customer;
    BillingPeriod::query()->updateOrCreate(['period' => '2026-05-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '321.00', 'MPESA', Carbon::parse('2026-05-12 10:15', 'Africa/Nairobi'), $this->admin, 'TK36MAY001');

    expect($payment->paid_at->timezone('Africa/Nairobi')->toDateString())->toBe(now()->timezone('Africa/Nairobi')->toDateString())
        ->and($payment->notes)->toContain('M-Pesa time 12 May 2026 10:15')->toContain('May 2026 was closed');
    // A receipt in an open month keeps its own date.
    $open = app(PaymentService::class)->recordAndAllocate($customer, null, '100.00', 'MPESA', Carbon::parse('2026-11-10 09:00', 'Africa/Nairobi'), $this->admin, 'TK36NOV001');
    expect($open->paid_at->timezone('Africa/Nairobi')->toDateString())->toBe('2026-11-10');
});

it('sends no thank-you text for an M-Pesa receipt re-dated out of a closed month, and keeps a move on its date', function () {
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $other = ($this->installation)()->connection->customer;
    $onTime = app(PaymentService::class)->recordAndAllocate($customer, null, '400.00', 'MPESA', Carbon::parse('2026-10-21 08:00', 'Africa/Nairobi'), $this->admin, 'RD1AB2CD3E');
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    $texts = fn () => SmsMessage::query()->where('kind', 'payment_received')->count();
    $before = $texts();

    $late = app(PaymentService::class)->recordAndAllocate($customer, null, '1300.00', 'MPESA', Carbon::parse('2026-10-21 08:00', 'Africa/Nairobi'), $this->admin, 'RA1AB2CD3E');
    expect($late->paid_at->timezone('Africa/Nairobi')->toDateString())->toBe(now()->timezone('Africa/Nairobi')->toDateString())
        ->and($texts())->toBe($before);

    // Moved to its real owner after October closed: not a new receipt, so it keeps 21 Oct, as a cash move does.
    $moved = app(PaymentReversalService::class)->transfer($onTime->fresh(), $other, $this->admin, 'Paid for the neighbour');
    expect($moved->paid_at->timezone('Africa/Nairobi')->toDateString())->toBe('2026-10-21')
        ->and((string) $moved->notes)->not->toContain('was closed');
});

it('treats a new charge after a bill text was edited as an account change', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $edited = now()->copy();
    $this->travel(1)->hours();
    $application = app(ConnectionChangeService::class)->apply($customer, null, 'Plot 12', $this->admin);
    app(ServiceFeeService::class)->create($application, '2500', '0', now(), $this->admin);

    expect(BillTextInbox::accountChangedSince($customer->id, $edited))->toBeTrue();
});

it('asks an instalment reminder for what is still to pay on it, with today\'s figures', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02'); // 1700
    $customer = $installation->connection->customer;
    $this->travel(1)->minutes();
    $plan = app(CollectionAgreementService::class)->createPlan($customer, '1700', 2, now()->addDays(7), 'WEEKLY', $this->admin, notify: false);
    $this->travel(1)->minutes();
    // The first instalment and half the second paid: 425 is still to pay on the second.
    app(PaymentService::class)->recordAndAllocate($customer, null, '1275.00', 'CASH', now(), $this->admin, 'R37-PART');
    $second = $plan->instalments()->orderBy('due_date')->get()[1];

    expect(app(CustomerNotifications::class)->instalmentReminderBody($customer, $second->fresh()))->toContain('425.00')->not->toContain('850.00');
});

it('says at review and after that a typed-in M-Pesa receipt from a closed month is dated today, and shows its time', function () {
    $customer = ($this->installation)()->connection->customer;
    BillingPeriod::query()->updateOrCreate(['period' => '2026-05-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);

    Livewire::test('admin.payments.record-payment')->call('selectCustomer', $customer->id)->set('amount', '55')->set('method', 'MPESA')
        ->set('transactionReference', 'TK37MANUA1')->set('paidAt', '2026-05-20T10:30')->call('review')->assertHasNoErrors()
        ->assertSee('May 2026 is closed: it is recorded today');
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '55.00', 'MPESA', Carbon::parse('2026-05-20 10:30', 'Africa/Nairobi'), $this->admin, 'TK37MANUA2', 'Typed in');

    expect($payment->notes)->toStartWith('Typed in · M-Pesa time 20 May 2026 10:30')
        ->and(collect(app(AccountService::class)->paginatedLedger($customer, 50)->items())->pluck('reference')->implode(' '))->toContain('TK37MANUA2 · M-Pesa time 20 May 2026 10:30');
});

it('says plainly that a month before the current meter was fitted cannot be estimated', function () {
    $installation = ($this->installation)();
    $installation->update(['installed_at' => '2026-11-20']);

    expect(app(EstimationService::class)->preview($installation->connection->fresh(), Carbon::parse('2026-10-01')))
        ->toBe(['error' => 'The meter fitted now went on in November 2026: October 2026 is billed with its first reading.']);
});

it('keeps the M-Pesa time, and sends no thank-you text, when a re-dated receipt is moved to its real owner', function () {
    Queue::fake();
    $customer = ($this->installation)()->connection->customer;
    $owner = ($this->installation)()->connection->customer;
    BillingPeriod::query()->updateOrCreate(['period' => '2026-10-01'], ['status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
    $late = app(PaymentService::class)->recordAndAllocate($customer, null, '1300.00', 'MPESA', Carbon::parse('2026-10-21 08:00', 'Africa/Nairobi'), $this->admin, 'RA2AB2CD3E');
    $texts = SmsMessage::query()->where('kind', 'payment_received')->count();
    $this->travel(1)->days();

    $moved = app(PaymentReversalService::class)->transfer($late->fresh(), $owner, $this->admin, 'Paid for the neighbour');
    expect($moved->notes)->toContain('M-Pesa time 21 Oct 2026 08:00')
        ->and(SmsMessage::query()->where('kind', 'payment_received')->count())->toBe($texts);
});

it('treats a reconnection cancelled after a bill text was edited as an account change, on the row and in the list', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-10-26');
    $event = app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-02'), 'Arrears', $this->admin);
    $this->travel(1)->hours();
    $request = app(ReconnectionService::class)->request($installation->connection->fresh(), $this->admin, expectedDisconnectionId: $event->id, operationKey: (string) Str::uuid());
    $this->travel(1)->hours();
    $edited = now()->copy();
    $this->travel(1)->hours();
    app(ReconnectionService::class)->cancel($request->fresh(), $this->admin, 'Customer changed their mind');

    expect(BillTextInbox::accountChangedSince($installation->connection->customer_id, $edited))->toBeTrue();
});

it('does not offer "tick and save again" for an M-Pesa code already recorded for the customer', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '89.00', 'MPESA', now(), $this->admin, 'TK38RACE02');

    expect(fn () => app(PaymentService::class)->recordAndAllocate($customer, null, '89.00', 'MPESA', now(), $this->admin, 'TK38RACE02', askIfRepeated: true))
        ->toThrow(ValidationException::class, 'already recorded');
});

it('counts a reconnection with water still owed as collections starting again', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '15', '2026-10-02');
    $event = app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-11-12'), 'Arrears', $this->admin);
    $service = app(ReconnectionService::class);
    $request = $service->request($installation->connection->fresh(), $this->admin, expectedDisconnectionId: $event->id, operationKey: (string) Str::uuid());
    $service->approve($request->fresh(), $this->admin, allowWaterArrears: true, allowUnpaidFee: true, reason: 'Promised to pay at month end');
    $this->travel(1)->hours();
    $service->confirm($request->fresh(), now(), $this->admin);

    $resumed = DB::table('customers')->where('customers.id', $installation->connection->customer_id)
        ->selectRaw(CollectionsWorklist::RESUMED_SQL.' AS r', CollectionsWorklist::resumedBindings())->value('r');
    expect($resumed)->not->toBeNull();
});

it('lets the agent take a replacement meter\'s first reading for the month it went on', function () {
    $old = ($this->installation)();
    ($this->billOn)($old, '2026-09-01', '5', '2026-10-02');
    $old->update(['removed_at' => '2026-11-14']);
    $new = MeterInstallation::create(['connection_id' => $old->connection_id, 'meter_id' => Meter::create(['meter_number' => 'R39-NEW', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-11-14', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $old->connection_id)
        ->set('readingDate', now()->toDateString())->set('currentReading', '3')->call('recordReading')->assertHasNoErrors();
    expect(Bill::query()->where('connection_id', $old->connection_id)->latest('id')->value('billing_period')?->format('Y-m'))->toBe('2026-11');
});

it('says a month already billed on the earlier meter is already billed', function () {
    $old = ($this->installation)();
    ($this->billOn)($old, '2026-10-01', '5', '2026-10-26');
    $old->update(['removed_at' => '2026-11-05']);
    $new = MeterInstallation::create(['connection_id' => $old->connection_id, 'meter_id' => Meter::create(['meter_number' => 'R39-NEW2', 'status' => 'INSTALLED'])->id,
        'installed_at' => '2026-11-05', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);

    expect(fn () => app(ReadingService::class)->record($new, Carbon::parse('2026-10-01'), now(), '3', $this->admin))
        ->toThrow(ValidationException::class, 'October 2026 is already billed');
});
