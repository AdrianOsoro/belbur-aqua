<?php

use App\Models\AccountAdjustment;
use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\MpesaTransaction;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Queries\BillingRun;
use App\Queries\CashUp;
use App\Queries\TodayChecklist;
use App\Services\AccountService;
use App\Services\CashDepositService;
use App\Services\ConnectionStatusService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Services\ReconnectionService;
use App\Sms\CustomerNotifications;
use App\Sms\MessageTemplate;
use App\Sms\Messenger;
use App\Support\BusinessDate;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

// Fixes from the third round of the pre-launch deep test.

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
        $customer = Customer::create(['customer_number' => "R3-{$n}", 'name' => "Customer {$n}", 'status' => 'ACTIVE', 'phone' => '0712345678']);
        $connection = Connection::create(['connection_number' => "R3-CON-{$n}", 'customer_id' => $customer->id, 'status' => 'ACTIVE', 'connected_at' => '2026-01-01']);

        return MeterInstallation::create(['connection_id' => $connection->id, 'meter_id' => Meter::create(['meter_number' => "R3-M-{$n}", 'status' => 'INSTALLED'])->id,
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

it('takes an actual reading after two estimates in a row, lowering the earlier one first', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-07-01', '10', '2026-08-02');
    ($this->billOn)($installation, '2026-08-01', '20', '2026-09-02'); // 10 m³ a month
    $estimation = app(EstimationService::class);
    $estimation->estimate($installation->connection, Carbon::parse('2026-09-01'), $this->admin); // 30
    $estimation->estimate($installation->connection, Carbon::parse('2026-10-01'), $this->admin); // 40

    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $bill = app(ReadingService::class)->record($installation, Carbon::parse('2026-10-01'), Carbon::parse('2026-11-20'), '25', $agent);

    expect(Bill::query()->whereDate('billing_period', '2026-09-01')->value('current_reading'))->toBe('25.0000')
        ->and($bill->fresh()->consumption)->toBe('0.0000');
});

it('refuses a disconnection backdated over a month already billed', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-10-01', '5', '2026-11-03');

    expect(fn () => app(ConnectionStatusService::class)->disconnect($installation->connection, Carbon::parse('2026-10-01'), 'Arrears', $this->admin))
        ->toThrow(ValidationException::class);
});

it('does not list a month that a later multi-month bill already covers', function () {
    $installation = ($this->installation)();
    ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-10-01', '15', '2026-11-02'); // September and October

    expect(collect(app(BillingRun::class)->missingReadings(Carbon::parse('2026-09-01'), includeDisconnected: true)->items())->pluck('id'))
        ->not->toContain($installation->connection_id);
});

it('dates a written-off customer\'s debt by what is really still owed', function () {
    $installation = ($this->installation)();
    $customer = $installation->connection->customer;
    ($this->billOn)($installation, '2026-08-01', '20', '2026-09-01'); // 2,000 due 16 Sep
    AccountAdjustment::create(['customer_id' => $customer->id, 'type' => 'CREDIT_ADJUSTMENT', 'amount' => '2000.00', 'adjustment_date' => '2026-10-01', 'reason' => 'Written off', 'created_by' => $this->admin->id]);
    ($this->billOn)($installation, '2026-09-01', '35', '2026-10-01'); // 1,500 due 16 Oct

    $row = app(AccountService::class)->overdueChargesQuery(BusinessDate::today()->toDateString(), false, [$customer->id])->first();
    expect((string) $row->overdue)->toBe('1500.00')->and(substr((string) $row->since, 0, 10))->toBe('2026-10-16');
});

it('dates a retried warning when it really goes out, and does not warn again within a month', function () {
    $customer = ($this->installation)()->connection->customer;
    $old = SmsMessage::query()->create(['customer_id' => $customer->id, 'kind' => 'disconnection_warning', 'subject' => 'customer:'.$customer->id.':2026-10-16',
        'phone' => '254712345678', 'body' => 'old', 'status' => SmsMessage::FAILED]);
    $old->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();
    $notify = app(CustomerNotifications::class);

    $notify->disconnectionWarning($customer, '1500.00', '16 Oct 2026');
    expect($old->fresh()->created_at->gt(now()->subMinute()))->toBeTrue();

    $old->update(['status' => SmsMessage::SENT]);
    $this->travel(2)->days();
    // (A later debt that was itself already due for disconnection when the first warning went out: covered by it.)
    $notify->disconnectionWarning($customer, '1248.00', '20 Oct 2026');
    expect(SmsMessage::query()->where('kind', 'disconnection_warning')->count())->toBe(1);
});

it('sends one held corrected text for the latest bill a correction changes', function () {
    config(['sms.bill_review' => false]);
    $installation = ($this->installation)();
    $august = ($this->billOn)($installation, '2026-08-01', '5', '2026-09-02');
    ($this->billOn)($installation, '2026-09-01', '10', '2026-10-02');
    config(['sms.bill_review' => true]);

    app(MeterReadingCorrectionService::class)->correct($august->meterReading, '4', $this->admin, 'Misread dial');
    app(MeterReadingCorrectionService::class)->correct($august->meterReading->fresh(), '3', $this->admin, 'Misread again');

    $corrected = SmsMessage::query()->where('subject', 'like', 'bill:%:corrected:%')->get();
    expect($corrected)->toHaveCount(1)
        ->and($corrected[0]->status)->toBe(SmsMessage::HELD)
        ->and($corrected[0]->body)->toContain('September 2026')->toContain('KES 700.00');
});

it('keeps "send all" from sending an edited bill text the account has moved on from, but sends it on its own', function () {
    config(['sms.bill_review' => true]);
    $installation = ($this->installation)();
    $bill = ($this->billOn)($installation, '2026-10-01', '5', '2026-11-19');
    $text = SmsMessage::query()->where('subject', 'bill:'.$bill->id)->sole();
    $text->update(['body' => 'Edited: KES 500.00', 'edited_at' => now()]);
    $this->travel(1)->minutes();
    app(PaymentService::class)->recordAndAllocate($installation->connection->customer, null, '500.00', 'CASH', now(), $this->admin);

    $messenger = app(Messenger::class);
    // Left on Bill texts to check, not dropped (round 8): its advice to send it on its own can be followed.
    expect($messenger->release([$text->fresh()]))->toBe(0)->and($text->fresh()->status)->toBe(SmsMessage::HELD)
        ->and($messenger->backForReview)->toBe(1);

    $text->fresh()->update(['status' => SmsMessage::HELD, 'error' => null]);
    expect($messenger->release([$text->fresh()], oneByOne: true))->toBe(1);
});

it('opts out a phone that texts S.T.O.P', function () {
    $customer = ($this->installation)()->connection->customer;
    $this->post('/sms/inbound/'.str_repeat('t', 40), ['from' => '+254712345678', 'text' => 'S.T.O.P'])->assertOk();

    expect((bool) $customer->fresh()->sms_opt_out)->toBeTrue();
});

it('books water in the month journal by the day bills were issued', function () {
    ($this->billOn)(($this->installation)(), '2026-09-01', '3', '2026-10-02');

    $journal = collect(app(CashUp::class)->monthJournal(Carbon::parse('2026-10-01')))->where('kind', 'Water billed');
    expect($journal->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all())->toBe(['2026-10-02'])
        ->and(collect(app(CashUp::class)->monthJournal(Carbon::parse('2026-09-01')))->where('kind', 'Water billed'))->toBeEmpty();
});

it('checks a back-dated deposit against the cash on hand on every later day', function () {
    $customer = ($this->installation)()->connection->customer;
    app(PaymentService::class)->recordAndAllocate($customer, null, '1000.00', 'CASH', now()->subDays(3), $this->admin);
    app(CashDepositService::class)->record(now()->subDay(), '1000.00', 'SLIP-1', $this->admin);

    expect(fn () => app(CashDepositService::class)->record(now()->subDays(2), '1000.00', 'SLIP-2', $this->admin))
        ->toThrow(ValidationException::class);
});

it('starts a new reconnection request after one was cancelled', function () {
    $installation = ($this->installation)();
    $installation->connection->update(['status' => 'DISCONNECTED']);
    $service = app(ReconnectionService::class);
    $first = $service->request($installation->connection, $this->admin);
    $service->cancel($first, $this->admin, 'Customer moved away');

    $second = $service->request($installation->connection, $this->admin);

    expect($second->id)->not->toBe($first->id)->and($second->status)->toBe('PENDING')->and($second->fee_amount)->toBe('1000.00');
});

it('asks for a check before saving a large first reading on a new meter', function () {
    $installation = ($this->installation)();
    $agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    $this->actingAs($agent);

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $installation->connection_id)
        ->set('nextAfterSave', false)->set('currentReading', '400')->call('recordReading')
        ->assertHasErrors('confirmHighUse');
    expect(Bill::query()->count())->toBe(0);
});

it('lists statement payments matched but not recorded on Today', function () {
    MpesaTransaction::query()->create(['source' => 'STATEMENT', 'trans_id' => 'TKR2000008', 'amount' => '3000', 'paid_at' => now(), 'status' => MpesaTransaction::MATCHED]);

    expect(collect(app(TodayChecklist::class)->items())->pluck('key'))->toContain('mpesa-matched');
});

it('does not write "KES KES" when a message says KES {balance}', function () {
    $customer = ($this->installation)()->connection->customer;

    expect(MessageTemplate::render('Your balance is KES {balance}.', $customer, '2728.97'))->toBe('Your balance is KES 2,729.');
});

it('asks again when the number changes after "I have checked the reading"', function () {
    $installation = ($this->installation)();
    $this->actingAs(User::factory()->create(['role' => 'METER_AGENT', 'active' => true]));

    Livewire::test('meter-readings.record-reading')->call('selectConnection', $installation->connection_id)
        ->set('nextAfterSave', false)->set('currentReading', '400')->call('recordReading')->assertHasErrors('confirmHighUse')
        ->set('confirmHighUse', true)->set('currentReading', '4000')->call('recordReading')->assertHasErrors('confirmHighUse')
        ->tap(fn () => expect(Bill::query()->count())->toBe(0))
        ->set('confirmHighUse', true)->call('recordReading')->assertHasNoErrors('confirmHighUse');
    expect(Bill::query()->count())->toBe(1);
});
