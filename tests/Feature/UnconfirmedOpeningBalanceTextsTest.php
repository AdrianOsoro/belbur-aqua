<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\TodayChecklist;
use App\Services\CutoverService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

// 24 Dec 2026: nine imported customers' opening balances were never confirmed on the go-live checklist, so the app
// had none; three in credit in the Sheet would have been texted that they owe.
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.driver' => 'africastalking', 'sms.africastalking.api_key' => 'test-key', 'sms.africastalking.username' => 'belbur',
        'sms.test_mode' => false, 'sms.bill_review' => false, 'billing.business.mpesa_paybill' => '522533', 'billing.business.mpesa_account' => '8104670',
        'billing.business.phone' => '0720000000']);
    Http::fake(['*' => Http::response(['SMSMessageData' => ['Recipients' => [['status' => 'Success', 'statusCode' => 101, 'messageId' => 'ATXid_1', 'cost' => 'KES 0.8000', 'number' => '+254712345678']]]])]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $tariff = TariffSchedule::create(['name' => 'Standard', 'effective_from' => '2026-01-01', 'standing_fee' => 200, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $this->make = function (string $number, ?string $legacy): Customer {
        $customer = Customer::create(['customer_number' => $number, 'legacy_customer_id' => $legacy, 'name' => 'Customer '.$number, 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => 'CON-'.$number, 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);
        $this->installation = MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => 'M-'.$number, 'status' => 'INSTALLED'])->id,
            'installed_at' => '2026-01-01', 'initial_reading' => '0.0000', 'created_by' => $this->admin->id]);

        return $customer;
    };
    // Imported from the Sheet (a CustomerID), in credit there, never confirmed on the checklist.
    $this->imported = ($this->make)('10101', '1787935661297');
    $this->texts = fn (string $kind) => SmsMessage::query()->where('customer_id', $this->imported->id)->where('kind', $kind)->get();
});

it('still sends the receipt, without a balance it does not know', function () {
    app(PaymentService::class)->recordAndAllocate($this->imported, null, '500.00', 'MPESA', now(), $this->admin, 'UGA11AA1A1');

    $receipt = ($this->texts)('payment_received')->sole();
    expect($receipt->status)->toBe(SmsMessage::SENT)
        ->and($receipt->body)->toContain('we received your payment of KES 500.00')->toContain('Your account balance is being updated. Thank you.')
        ->not->toContain('credit')->not->toContain('owe');

    // Confirmed at the Sheet's KES 931 credit: the next receipt says what is left.
    app(CutoverService::class)->confirmOpeningBalance($this->imported, '-931.00', now(), $this->admin, 'Live workbook checklist');
    app(PaymentService::class)->recordAndAllocate($this->imported, null, '100.00', 'MPESA', now(), $this->admin, 'UGA11AA1A2');
    expect(($this->texts)('payment_received')->sortBy('id')->last()->body)->toContain('You have KES 1,531.00 credit');
});

it('keeps a bill text on Bill texts until the balance is confirmed, then sends it', function () {
    app(ReadingService::class)->record($this->installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin); // 1,200.00

    $text = ($this->texts)('bill_issued')->sole();
    expect($text->status)->toBe(SmsMessage::HELD)->and($text->error)->toBe(Messenger::BILL_TEXT_WAITS_FOR_BALANCE);
    // Approving it on Bill texts sends it back while the balance is still unconfirmed.
    $messenger = app(Messenger::class);
    $this->actingAs($this->admin);
    expect($messenger->release([$text], oneByOne: true))->toBe(0)->and($messenger->backForReview)->toBe(1)
        ->and($text->fresh()->status)->toBe(SmsMessage::HELD);

    app(CutoverService::class)->confirmOpeningBalance($this->imported, '-931.00', now(), $this->admin, 'Live workbook checklist');
    expect($messenger->release([$text->fresh()], oneByOne: true))->toBe(1);
    $sent = $text->fresh();
    expect($sent->status)->toBe(SmsMessage::SENT)
        // Rebuilt with the confirmed balance: the credit covers part of the bill.
        ->and($sent->body)->toContain('Less credit KES 931.00')->toContain('TOTAL DUE KES 269.00');
});

it('skips reminders and warnings meanwhile, so they come again once it is confirmed', function () {
    app(ReadingService::class)->record($this->installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin);
    $bill = Bill::query()->sole();

    app(CustomerNotifications::class)->overdueReminder($bill, '1200.00');

    $reminder = ($this->texts)('overdue_reminder')->sole();
    expect($reminder->status)->toBe(SmsMessage::SKIPPED)
        ->and($reminder->error)->toBe(Messenger::OPENING_BALANCE_UNCONFIRMED)
        ->and($reminder->skip_reason)->toBe('opening_balance_unconfirmed');

    // Confirmed (owing): the morning run's reminder goes, the same row queued again.
    app(CutoverService::class)->confirmOpeningBalance($this->imported, '300.00', now(), $this->admin, 'Live workbook checklist');
    app(CustomerNotifications::class)->overdueReminder($bill, '1200.00');
    expect(($this->texts)('overdue_reminder')->sole()->status)->toBe(SmsMessage::SENT);
});

it('changes nothing for a customer added in the app, or one whose balance is confirmed', function () {
    $importedMeter = $this->installation;
    $added = ($this->make)('10102', null);
    app(PaymentService::class)->recordAndAllocate($added, null, '500.00', 'MPESA', now(), $this->admin, 'UGA11AA1A3');
    expect(SmsMessage::query()->where('customer_id', $added->id)->where('kind', 'payment_received')->sole()->body)->toContain('You have KES 500.00 credit');

    app(CutoverService::class)->confirmOpeningBalance($this->imported, '300.00', now(), $this->admin, 'Live workbook checklist');
    app(ReadingService::class)->record($importedMeter, Carbon::parse('2026-10-01'), Carbon::parse('2026-10-25'), '10', $this->admin);
    expect(($this->texts)('bill_issued')->sole())->status->toBe(SmsMessage::SENT)->body->toContain('TOTAL DUE KES 1,500.00');
});

it('warns on the dashboard until every imported balance is confirmed', function () {
    $item = fn () => collect(app(TodayChecklist::class)->items())->firstWhere('key', 'opening-balances');

    expect($item())->not->toBeNull()
        ->and($item()['text'])->toBe('1 imported customer\'s opening balance is not confirmed, so its balance is wrong. Bills, reminders and receipts do not quote a balance to them until it is.')
        ->and($item()['url'])->toBe(route('admin.customers.cutover'))
        ->and($item()['rows'][0]['label'])->toBe('Customer 10101');

    app(CutoverService::class)->confirmOpeningBalance($this->imported, '0.00', now(), $this->admin, 'Live workbook checklist');
    expect($item())->toBeNull();
});
