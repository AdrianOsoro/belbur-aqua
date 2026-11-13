<?php

use App\Models\Bill;
use App\Models\Connection;
use App\Models\Customer;
use App\Models\Meter;
use App\Models\MeterInstallation;
use App\Models\SmsMessage;
use App\Models\TariffSchedule;
use App\Models\User;
use App\Services\BillingPeriodService;
use App\Services\ConnectionChangeService;
use App\Services\ConnectionStatusService;
use App\Services\EstimationService;
use App\Services\MeterReadingCorrectionService;
use App\Services\PaymentService;
use App\Services\ReadingService;
use App\Sms\Messenger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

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
