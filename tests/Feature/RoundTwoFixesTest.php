<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\ConnectionStatusEvent;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\AdminOverview;
use App\Queries\BillingRun;
use App\Queries\BillTextInbox;
use App\Queries\CollectionsWorklist;
use App\Queries\TodayChecklist;
use App\Services\AccountService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentReversalService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Sms\CustomerNotifications;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

// Fixes from the second round of the pre-launch deep test.

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    config(['sms.paused' => false, 'sms.test_mode' => false, 'sms.send.payment_received' => false, 'billing.reading_cutoff_day' => 25,
        'billing.collections.disconnect_after_days' => 30, 'billing.collections.disconnect_min_arrears' => '1000.00', 'sms.inbound_token' => str_repeat('t', 40)]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'active' => true]);
    $this->actingAs($this->admin);
    $tariff = TariffSchedule::create(['name' => 'R2', 'effective_from' => '2026-01-01', 'standing_fee' => 0, 'due_days' => 15, 'created_by' => $this->admin->id]);
    $tariff->brackets()->create(['min_consumption' => 0, 'max_consumption' => null, 'rate_per_m3' => 100]);
    $n = 0;
    $this->installation = function () use (&$n): MeterInstallation {
        $n++;
        $customer = Customer::create(['customer_number' => "R2-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R2-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R2-M-{$n}", 'status' => 'INSTALLED'])->id,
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

it('does not chase a customer whose only unpaid water is a bill not yet due', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '12', '2026-09-01'); // 1,200, due 16 Sep
    // Written off by an adjustment: the bill row stays unpaid, the account owes nothing for it.
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '1200.00', 'adjustment_date' => '2026-10-01',
        'reason' => 'Written off', 'created_by' => $this->admin->id]);
    ($this->billOn)($installation, '2026-10-01', '24', '2026-11-12'); // 1,200, due 27 Nov

    expect(app(CollectionsWorklist::class)->dueForDisconnection()->get()->pluck('id')->map(fn ($id) => (int) $id))->not->toContain($customer->id)
        ->and(app(CollectionsWorklist::class)->dueForReminder()->pluck('customer_id')->filter()->map(fn ($id) => (int) $id))->not->toContain($customer->id);
});

it('keeps a past-due bill\'s due date when a correction raises it', function () {
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-09-01', '3', '2026-10-01'); // due 16 Oct, unpaid

    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '3.5', $this->admin, 'Misread dial');

    expect($bill->fresh()->due_date->toDateString())->toBe('2026-10-16');
});

it('does not send a paused receipt for a payment that was reversed, and rebuilds one that was not', function () {
    config(['sms.send.payment_received' => true, 'sms.paused' => true]);
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    $kept = app(PaymentService::class)->recordAndAllocate($customer, null, '300.00', 'CASH', now(), $this->admin);
    $reversed = app(PaymentService::class)->recordAndAllocate($customer, null, '500.00', 'CASH', now(), $this->admin);
    app(PaymentReversalService::class)->reverse($reversed, $this->admin, 'Entered twice');
    expect(SmsMessage::query()->where('kind', 'payment_received')->pluck('status')->unique()->all())->toBe([SmsMessage::PAUSED]);

    config(['sms.paused' => false]);
    $messenger = app(Messenger::class);
    $messenger->resumePaused();

    $receipt = fn ($payment) => SmsMessage::query()->where('subject', 'payment:'.$payment->id)->sole();
    expect($receipt($reversed)->status)->toBe(SmsMessage::SKIPPED)
        ->and($receipt($reversed)->error)->toContain('reversed')
        ->and($receipt($kept)->status)->not->toBe(SmsMessage::SKIPPED)
        ->and($receipt($kept)->body)->toContain('You have KES 300.00 credit') // the balance as it is now, not with the 500
        ->and($messenger->skipped)->toBe(1);
});

it('keeps an edited bill text out of "send all that look right" once the account changes', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    $bill = ($this->billOn)($installation, '2026-10-01', '15', '2026-11-19'); // 5 m³ again: looks normal
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    Livewire::test('admin.messages.bill-texts')->call('edit', $text->id)->set('editBody', 'Your bill is KES 500.00')->call('saveEdit');
    expect(app(BillTextInbox::class)->normalIds())->toContain($text->id);

    $this->travel(1)->minutes();
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '200.00', 'adjustment_date' => '2026-11-20',
        'reason' => 'Leak allowance', 'created_by' => $this->admin->id]);

    expect(app(BillTextInbox::class)->normalIds())->not->toContain($text->id);
});

it('tries a disconnection warning again when the last one only reached the log, and does not count it as warned', function () {
    $customer = ($this->installation)()->connection->customer;
    SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':2026-10-16',
        'phone' => '254712345678', 'body' => 'old', 'status' => SmsMessage::LOGGED]);

    app(CustomerNotifications::class)->disconnectionWarning($customer, '1500.00', '16 Oct 2026');

    // Sent again (here to the log gateway once more), with today's wording.
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->sole()->body)->toContain('KES 1,500.00');
});

it('neither lists nor bills a month the connection was disconnected from start to end', function () {
    $installation = ($this->installation)();
    $connection = $installation->connection;
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-01');
    ConnectionStatusEvent::create(['connection_id' => $connection->id, 'event_type' => 'DISCONNECTION', 'effective_date' => '2026-09-20', 'reason' => 'Arrears', 'created_by' => $this->admin->id]);
    ConnectionStatusEvent::create(['connection_id' => $connection->id, 'event_type' => 'RECONNECTION', 'effective_date' => '2026-11-10', 'created_by' => $this->admin->id]);

    expect(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-10-01'), includeDisconnected: true)->items())->pluck('id'))->not->toContain($connection->id)
        ->and(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-09-01'))->items())->pluck('id'))->toContain($connection->id);
    expect(fn () => ($this->billOn)($installation, '2026-10-01', '6', '2026-11-12'))->toThrow(ValidationException::class);
});

it('estimates a bill covering missed months with that many months of use', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-07-01', '5', '2026-08-02');
    ($this->billOn)($installation, '2026-08-01', '10', '2026-09-02'); // 5 m³ a month; September was never read

    $bill = app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin);

    expect($bill->months_covered)->toBe(2)->and($bill->consumption)->toBe('10.0000')
        ->and($bill->meterReading->estimate_basis)->toContain('for the 2 months this bill covers');
});

it('answers at most six texts a day from one phone', function () {
    ($this->installation)();
    foreach (range(1, 8) as $i) {
        $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'BAL'])->assertOk();
        $this->travel(11)->minutes();
    }

    expect(SmsMessage::query()->where('kind', 'self_service')->count())->toBe(6);
});

it('limits edited wording by the SMS parts it costs, not only its length', function () {
    $rule = ['body' => ['required', 'string', 'max:'.Messenger::MAX_LENGTH, Messenger::partsRule()]];

    expect(Validator::make(['body' => str_repeat('Maji ', 60).'🙂'], $rule)->fails())->toBeTrue()
        ->and(Validator::make(['body' => str_repeat('Maji ', 60)], $rule)->fails())->toBeFalse();
});

it('asks to close a month only after its reading round, not on the 3rd of the next', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-02');

    $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Africa/Nairobi'));
    expect(collect(app(TodayChecklist::class)->items())->pluck('key'))->not->toContain('close');
    $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Africa/Nairobi'));
    expect(collect(app(TodayChecklist::class)->items())->pluck('key'))->toContain('close');
});

it('names every month waiting to be closed, as Billing run does, and opens the oldest', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '5', '2026-10-02');
    ($this->billOn)($installation, '2026-10-01', '9', '2026-11-02');

    $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Africa/Nairobi'));
    $close = collect(app(TodayChecklist::class)->items())->firstWhere('key', 'close');

    expect($close['text'])->toBe('2 months are billed but not closed: September and October. Close each so its bills cannot change.')
        ->and($close['url'])->toBe(route('admin.billing.run', ['month' => '2026-09']));
});

it('lets the agent\'s actual reading replace an estimate for the same month', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    $estimate = app(EstimationService::class)->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin);
    expect($estimate->consumption)->toBe('5.0000');

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-20'), '17', $agent);

    expect($bill->id)->toBe($estimate->id)->and($bill->fresh()->consumption)->toBe('7.0000')
        ->and($bill->meterReading->fresh()->is_estimated)->toBeFalse()
        ->and(Bill::query()->whereDate('billing_period', '2026-10-01')->count())->toBe(1);
});

it('cancels a reconnection request from the reconnections screen', function () {
    $installation = ($this->installation)();
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $request = app(ReconnectionService::class)->request($installation->connection, $this->admin);

    Livewire::test('admin.service-management.reconnections')->call('selectConnection', $installation->connection_id)
        ->call('cancelRequest')->assertHasErrors('notes')
        ->set('notes', 'Customer moved away')->call('cancelRequest')->assertHasNoErrors();

    expect($request->fresh()->status)->toBe('CANCELLED');
});

it('asks before recording a deposit larger than the cash on hand, and can take one back', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '5000.00', 'CASH', now(), $this->admin);

    Livewire::test('admin.reports.cash-up')->set('depositAmount', '50000')->set('depositReference', 'SLIP-1')->call('bank')->assertHasErrors('depositAmount');
    expect(DB::table('cash_deposits')->count())->toBe(0);

    $page = Livewire::test('admin.reports.cash-up')->set('depositAmount', '50000')->set('depositReference', 'SLIP-1')->set('moreThanOnHand', true)->call('bank')->assertHasNoErrors();
    $page->set('removingDepositId', (int) DB::table('cash_deposits')->value('id'))->set('removeReason', 'Typed 50,000 for 5,000')->call('removeDeposit')->assertHasNoErrors();
    expect(DB::table('cash_deposits')->count())->toBe(0);
});

it('texts the corrected figures when a bill whose text went out is corrected', function () {
    // Pinned: CI's .env.example sets a Paybill, which adds "Pay via ..." to the text.
    config(['sms.bill_review' => false, 'billing.business.mpesa_paybill' => '', 'billing.business.phone' => '']);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    expect(SmsMessage::query()->where('subject', 'bill:'.$bill->id)->value('status'))->not->toBe(SmsMessage::HELD);

    app(MeterReadingCorrectionService::class)->correct($bill->meterReading, '4', $this->admin, 'Misread dial');

    $corrected = SmsMessage::query()->where('subject', 'like', 'bill:'.$bill->id.':corrected:%')->sole();
    expect($corrected->body)->toBe('Belbur Aqua: your October 2026 water bill was CORRECTED to 4.00 m3, KES 400.00. TOTAL DUE now: KES 400.00.');
});

it('counts collections by when money came in and went back, so an old month does not change', function () {
    $customer = ($this->installation)()->connection->customer;
    $this->travelTo(Carbon::parse('2026-10-10 09:00:00', 'Africa/Nairobi'));
    $payment = app(PaymentService::class)->recordAndAllocate($customer, null, '700.00', 'CASH', now(), $this->admin);
    $this->travelTo(Carbon::parse('2026-11-05 09:00:00', 'Africa/Nairobi'));
    app(PaymentReversalService::class)->reverse($payment, $this->admin, 'Bounced');

    expect(app(AdminOverview::class)->data()['collected'])->toBe('-700.00');
});

it('dates a bill on the statement by the day it was issued', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-09-01', '3', '2026-10-02');

    $line = collect(app(AccountService::class)->paginatedLedger($installation->connection->customer)->items())->firstWhere('type', 'BILL');
    expect(substr((string) $line['date'], 0, 10))->toBe('2026-10-02');
});
